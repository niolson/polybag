<?php

use App\Contracts\PackageLabelWorkflow;
use App\Contracts\PackageShippingWorkflow;
use App\DataTransferObjects\PackageLabels\LabelVoidResult;
use App\DataTransferObjects\PackageLabels\VoidedLabel;
use App\DataTransferObjects\PackageShipping\PackageShippingRequest;
use App\DataTransferObjects\PackageShipping\PackageShippingResult;
use App\DataTransferObjects\Shipping\RateResponse;
use App\Enums\AuditAction;
use App\Enums\PackageStatus;
use App\Enums\PostageSource;
use App\Enums\Role;
use App\Enums\VoidReason;
use App\Events\PackageShipped;
use App\Exceptions\PurchaseNotResolvableException;
use App\Filament\Resources\PackageResource;
use App\Filament\Resources\PackageResource\Pages\ListPackages;
use App\Filament\Resources\PackageResource\Pages\ViewPackage;
use App\Filament\Support\ResolveUnaccountedPurchaseAction;
use App\Filament\Widgets\ExceptionsWidget;
use App\Models\AuditLog;
use App\Models\CarrierService;
use App\Models\DataSource;
use App\Models\Package;
use App\Models\RateQuote;
use App\Models\ShippingOffer;
use App\Models\User;
use App\Services\Carriers\AmazonBuyShippingAdapter;
use App\Services\PackageShipping\PurchaseLock;
use App\Services\PostageSources\OfferStore;
use App\Services\PostageSources\UnresolvedPurchaseResolver;
use App\Services\ShipmentImport\PackageExportService;
use App\Services\ShopifyShippingLabelService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

/**
 * Issue `postage-source-split/16`: a person resolves a purchase nothing
 * accounts for, having checked the carrier or channel.
 */
function unshippedPackage(): Package
{
    return Package::factory()->create(['status' => PackageStatus::Unshipped]);
}

/**
 * A direct USPS purchase that never reported back.
 *
 * @param  array<string, mixed>  $attributes
 */
function strandedDirectOffer(Package $package, array $attributes = []): ShippingOffer
{
    return ShippingOffer::factory()->direct()->awaitingConfirmation()->create([
        'package_id' => $package->id,
        'price' => 8.40,
        'consumed_at' => now()->subDay(),
        ...$attributes,
    ]);
}

function resolver(): UnresolvedPurchaseResolver
{
    return app(UnresolvedPurchaseResolver::class);
}

// --- Which offers are unaccounted ---------------------------------------------

it('counts an unanswered purchase and a confirmed one never saved, and nothing settled', function (): void {
    $package = unshippedPackage();

    $awaiting = strandedDirectOffer($package);
    $confirmedUnsaved = ShippingOffer::factory()->direct()->consumed()->create(['package_id' => $package->id]);
    ShippingOffer::factory()->direct()->declined()->create(['package_id' => $package->id]);
    ShippingOffer::factory()->direct()->create(['package_id' => $package->id]);

    $recorded = Package::factory()->shipped()->create();
    ShippingOffer::factory()->direct()->consumed()->create([
        'package_id' => $recorded->id,
        'consumed_at' => $recorded->activeLabel->created_at->subMinute(),
    ]);

    expect(ShippingOffer::query()->unaccounted()->pluck('id')->sort()->values()->all())
        ->toBe(collect([$awaiting->id, $confirmedUnsaved->id])->sort()->values()->all());
});

// --- A label exists --------------------------------------------------------------

it('ships the package on the offer\'s facts and the entered tracking number', function (): void {
    $package = unshippedPackage();
    $priority = CarrierService::factory()->uspsPriority()->create();
    $offer = strandedDirectOffer($package, ['carrier_service_id' => $priority->id]);
    $manager = User::factory()->manager()->create();

    resolver()->recordLabel($offer, ' 9200190380793700250067 ', $manager, 'Found it in the USPS account');

    $package->refresh();
    $label = $package->activeLabel;

    expect($package->status)->toBe(PackageStatus::Shipped)
        ->and($package->tracking_number)->toBe('9200190380793700250067')
        ->and($package->carrier)->toBe('USPS')
        ->and($package->service)->toBe('Priority Mail')
        ->and((float) $package->cost)->toBe(8.40)
        ->and($package->postage_source)->toBe(PostageSource::CarrierAccount)
        ->and($package->serviceIsInferred())->toBeFalse()
        ->and($package->label_data)->toBeNull()
        ->and($package->shipped_by_user_id)->toBe($manager->id)
        ->and($label->carrier_service_id)->toBe($priority->id)
        ->and($offer->fresh()->purchase_reference)->toBe('9200190380793700250067')
        ->and(ShippingOffer::query()->unaccounted()->exists())->toBeFalse()
        ->and(app(OfferStore::class)->hasUnresolvedPurchase($package))->toBeFalse();

    $audit = AuditLog::query()->where('action', AuditAction::PurchaseResolvedByHand)->sole();

    expect($audit->user_id)->toBe($manager->id)
        ->and((int) $audit->auditable_id)->toBe($package->id)
        ->and($audit->new_values)->toBe(['outcome' => 'label_recorded', 'tracking_number' => '9200190380793700250067'])
        ->and($audit->metadata['offer'])->toBe($offer->public_id)
        ->and($audit->metadata['note'])->toBe('Found it in the USPS account');
});

it('marks the offer\'s quote selected once the label is recorded', function (): void {
    $package = unshippedPackage();
    $quote = RateQuote::factory()->create(['package_id' => $package->id, 'selected' => false]);
    $offer = strandedDirectOffer($package, ['rate_quote_id' => $quote->id]);

    resolver()->recordLabel($offer, '9200190380793700250067', User::factory()->manager()->create());

    expect($quote->fresh()->selected)->toBeTrue()
        ->and($package->fresh()->activeLabel->rate_quote_id)->toBe($quote->id);
});

it('ships a sale the source confirmed, keeping its reference as the label\'s', function (): void {
    $package = unshippedPackage();
    $offer = ShippingOffer::factory()->direct()->consumed()->create([
        'package_id' => $package->id,
        'purchase_reference' => '9200190380793700250067',
    ]);

    resolver()->recordLabel($offer, '9200190380793700250067', User::factory()->manager()->create());

    expect($package->fresh()->status)->toBe(PackageStatus::Shipped)
        ->and($package->activeLabel()->value('source_label_reference'))->toBe('9200190380793700250067');
});

it('dates the label the day it was bought', function (): void {
    $package = unshippedPackage();
    $offer = strandedDirectOffer($package, ['consumed_at' => now()->subDays(3)->setTime(15, 0)]);

    resolver()->recordLabel($offer, 'TRACK-1', User::factory()->manager()->create());

    expect($package->fresh()->ship_date->toDateString())->toBe(now()->subDays(3)->toDateString());
});

it('refuses to record a label without a tracking number, or one bought through a connection that is gone', function (): void {
    $package = unshippedPackage();
    $manager = User::factory()->manager()->create();

    expect(fn (): Package => resolver()->recordLabel(strandedDirectOffer($package), '  ', $manager))
        ->toThrow(PurchaseNotResolvableException::class, 'Enter the tracking number');

    // The factory's default is a channel offer with no connection left.
    $orphaned = ShippingOffer::factory()->awaitingConfirmation()->create(['package_id' => $package->id]);

    expect(fn (): Package => resolver()->recordLabel($orphaned, 'TRACK-1', $manager))
        ->toThrow(PurchaseNotResolvableException::class, 'no longer exists');

    expect($package->fresh()->status)->toBe(PackageStatus::Unshipped)
        ->and(ShippingOffer::query()->unaccounted()->count())->toBe(2);
});

it('refuses to record a second label on a package that already has one', function (): void {
    $package = Package::factory()->shipped()->create();
    $offer = strandedDirectOffer($package);

    expect(fn (): Package => resolver()->recordLabel($offer, 'TRACK-2', User::factory()->manager()->create()))
        ->toThrow(PurchaseNotResolvableException::class, 'already has an active label');

    expect($offer->fresh()->isAwaitingPurchaseConfirmation())->toBeTrue();
});

// --- Nothing was bought ----------------------------------------------------------

it('settles an unanswered purchase as nothing bought, freeing the package', function (): void {
    $package = unshippedPackage();
    $offer = strandedDirectOffer($package);
    $manager = User::factory()->manager()->create(['name' => 'Pat Doe']);

    resolver()->recordNothingBought($offer, $manager, 'Nothing in the USPS account');

    $offer->refresh();

    expect($offer->purchase_failed_at)->not->toBeNull()
        ->and($offer->purchase_failure_reason)->toBe('Resolved by hand by Pat Doe: no label was bought')
        ->and(app(OfferStore::class)->hasUnresolvedPurchase($package))->toBeFalse()
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);

    expect(AuditLog::query()->where('action', AuditAction::PurchaseResolvedByHand)->sole()->new_values)
        ->toBe(['outcome' => 'nothing_bought']);
});

it('refuses to call a confirmed sale nothing bought, and a purchase resolved twice', function (): void {
    $package = unshippedPackage();
    $manager = User::factory()->manager()->create();
    $confirmed = ShippingOffer::factory()->direct()->consumed()->create(['package_id' => $package->id]);

    expect(fn () => resolver()->recordNothingBought($confirmed, $manager))
        ->toThrow(PurchaseNotResolvableException::class, 'confirmed it sold this label');

    $offer = strandedDirectOffer($package);
    resolver()->recordNothingBought($offer, $manager);

    expect(fn () => resolver()->recordNothingBought($offer, $manager))
        ->toThrow(PurchaseNotResolvableException::class, 'already been resolved');
});

// --- Package page ----------------------------------------------------------------

function askAgain(): TestAction
{
    return TestAction::make('askAgain')->schemaComponent(ResolveUnaccountedPurchaseAction::CALLOUT_KEY, 'infolist');
}

function recordWhatWasFound(): TestAction
{
    return TestAction::make('recordWhatWasFound')->schemaComponent(ResolveUnaccountedPurchaseAction::CALLOUT_KEY, 'infolist');
}

it('explains an unfinished purchase on the package page, and offers a manager both steps', function (): void {
    $package = unshippedPackage();

    $this->actingAs(User::factory()->manager()->create());

    Livewire::test(ViewPackage::class, ['record' => $package->id])
        ->assertDontSee('Unfinished Label Purchase');

    strandedDirectOffer($package, ['service_name' => 'USPS Ground Advantage', 'price' => 8.40]);

    Livewire::test(ViewPackage::class, ['record' => $package->id])
        ->assertSee('Unfinished Label Purchase')
        ->assertSee('PolyBag tried to buy a USPS Ground Advantage label for $8.40')
        ->assertSee('Ask USPS again first')
        ->assertActionVisible(askAgain())
        ->assertActionVisible(recordWhatWasFound());
});

it('tells a shipper a manager has to settle it, and offers them neither step', function (): void {
    $package = unshippedPackage();
    strandedDirectOffer($package);

    $this->actingAs(User::factory()->create(['role' => Role::Packer]));

    Livewire::test(ViewPackage::class, ['record' => $package->id])
        ->assertSee('A manager needs to settle this')
        ->assertActionHidden(askAgain())
        ->assertActionHidden(recordWhatWasFound());
});

it('says a confirmed sale was bought and never saved', function (): void {
    $package = unshippedPackage();
    ShippingOffer::factory()->direct()->consumed()->create(['package_id' => $package->id]);

    $this->actingAs(User::factory()->manager()->create());

    Livewire::test(ViewPackage::class, ['record' => $package->id])
        ->assertSee('but PolyBag failed to save it');
});

it('keeps a confirmed label from the package page, prefilled with the tracking number the carrier reported', function (): void {
    $package = unshippedPackage();
    $offer = ShippingOffer::factory()->direct()->consumed()->create([
        'package_id' => $package->id,
        'purchase_reference' => '9200190380793700250067',
    ]);

    $this->actingAs(User::factory()->manager()->create());

    Livewire::test(ViewPackage::class, ['record' => $package->id])
        ->mountAction(recordWhatWasFound())
        ->assertSchemaStateSet(['tracking_number' => '9200190380793700250067', 'outcome' => 'void_label'])
        ->fillForm(['outcome' => 'label_exists'])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('Label Kept')
        ->assertDontSee('Unfinished Label Purchase');

    expect($package->fresh()->tracking_number)->toBe('9200190380793700250067')
        ->and($offer->fresh()->purchase_reference)->toBe('9200190380793700250067');
});

it('records that there is no label, freeing the package', function (): void {
    $package = unshippedPackage();
    strandedDirectOffer($package);

    $this->actingAs(User::factory()->manager()->create());

    Livewire::test(ViewPackage::class, ['record' => $package->id])
        ->callAction(recordWhatWasFound(), data: ['outcome' => 'nothing_bought'])
        ->assertNotified('Recorded: No Label');

    expect(ShippingOffer::query()->unaccounted()->count())->toBe(0);
});

it('does not offer no label for a sale the source confirmed', function (): void {
    $package = unshippedPackage();
    ShippingOffer::factory()->direct()->consumed()->create(['package_id' => $package->id]);

    $this->actingAs(User::factory()->manager()->create());

    Livewire::test(ViewPackage::class, ['record' => $package->id])
        ->callAction(recordWhatWasFound(), data: ['outcome' => 'nothing_bought'])
        ->assertHasActionErrors(['outcome']);

    expect(ShippingOffer::query()->unaccounted()->count())->toBe(1);
});

it('shows a refusal rather than recording it', function (): void {
    $package = unshippedPackage();
    // A channel offer whose connection is gone.
    ShippingOffer::factory()->awaitingConfirmation()->create(['package_id' => $package->id]);

    $this->actingAs(User::factory()->manager()->create());

    Livewire::test(ViewPackage::class, ['record' => $package->id])
        ->callAction(recordWhatWasFound(), data: ['outcome' => 'label_exists', 'tracking_number' => '1Z999'])
        ->assertNotified('Not Recorded');

    expect(ShippingOffer::query()->unaccounted()->count())->toBe(1)
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);
});

it('leaves out an unanswered FedEx purchase, which the next attempt settles, but not a confirmed one', function (): void {
    $usps = strandedDirectOffer(unshippedPackage());
    $fedexPackage = unshippedPackage();
    strandedDirectOffer($fedexPackage, ['carrier' => 'FedEx', 'service_name' => 'FedEx Ground®']);
    $fedexConfirmed = ShippingOffer::factory()->direct()->consumed()->create(['carrier' => 'FedEx', 'service_name' => 'FedEx Ground®']);

    $this->actingAs(User::factory()->manager()->create());

    Livewire::test(ViewPackage::class, ['record' => $fedexPackage->id])
        ->assertDontSee('Unfinished Label Purchase');

    // FedEx cannot be asked, so a confirmed FedEx sale offers only the second step.
    Livewire::test(ViewPackage::class, ['record' => $fedexConfirmed->package_id])
        ->assertActionHidden(askAgain())
        ->assertActionVisible(recordWhatWasFound())
        ->assertSee('No other label can be bought until it is voided or kept.');

    expect(resolver()->needingAPerson()->pluck('id')->all())->toEqualCanonicalizing([$usps->id, $fedexConfirmed->id]);
});

it('asks the carrier again from the package page, passing this workstation\'s label format, and says what came back', function (): void {
    $usps = strandedDirectOffer(unshippedPackage());
    $manager = User::factory()->manager()->create();
    $this->actingAs($manager);

    $workflow = Mockery::mock(PackageShippingWorkflow::class);
    $workflow->shouldReceive('checkEarlierPurchases')
        ->once()
        ->withArgs(fn (Package $package, string $format, ?int $dpi, ?int $userId): bool => $package->is($usps->package)
            && $format === 'zpl' && $dpi === 300 && $userId === $manager->id)
        ->andReturn(PackageShippingResult::offerUnavailable('Unfinished Label Purchase', 'USPS did not answer.'));
    app()->instance(PackageShippingWorkflow::class, $workflow);

    Livewire::test(ViewPackage::class, ['record' => $usps->package_id])
        ->callAction(askAgain(), data: ['label_format' => 'zpl', 'label_dpi' => '300'])
        ->assertNotified('Still No Answer From USPS');
});

it('stops offering ask again once the source said it will never send the label, and says why', function (): void {
    $package = unshippedPackage();
    ShippingOffer::factory()->direct()->consumed()->create([
        'package_id' => $package->id,
        'purchase_context' => [OfferStore::UNRECOVERABLE_REASON => 'USPS will not send a label again after its mailing date of Sep 29, 2026.'],
    ]);

    $this->actingAs(User::factory()->manager()->create());

    Livewire::test(ViewPackage::class, ['record' => $package->id])
        ->assertSee('USPS will not send a label again after its mailing date of Sep 29, 2026.')
        ->assertSee('until it is voided or kept')
        ->assertActionHidden(askAgain())
        ->assertActionVisible(recordWhatWasFound());
});

it('says so when asking again finds the source will never send the label', function (): void {
    $usps = strandedDirectOffer(unshippedPackage());
    $this->actingAs(User::factory()->manager()->create());

    $workflow = Mockery::mock(PackageShippingWorkflow::class);
    $workflow->shouldReceive('checkEarlierPurchases')->once()->andReturnUsing(function () use ($usps): PackageShippingResult {
        app(OfferStore::class)->recordUnrecoverableLabel($usps, 'USPS will not send a label again after its mailing date of Sep 29, 2026.');

        return PackageShippingResult::offerUnavailable(PackageShippingResult::UNFINISHED_PURCHASE, 'Refused.');
    });
    app()->instance(PackageShippingWorkflow::class, $workflow);

    Livewire::test(ViewPackage::class, ['record' => $usps->package_id])
        ->callAction(askAgain())
        ->assertNotified('USPS Cannot Send This Label Again');
});

it('tells the operator when asking again settled the purchase', function (): void {
    $usps = strandedDirectOffer(unshippedPackage());
    $this->actingAs(User::factory()->manager()->create());

    $workflow = Mockery::mock(PackageShippingWorkflow::class);
    $workflow->shouldReceive('checkEarlierPurchases')->once()->andReturnNull();
    app()->instance(PackageShippingWorkflow::class, $workflow);

    Livewire::test(ViewPackage::class, ['record' => $usps->package_id])
        ->callAction(askAgain())
        ->assertNotified('Nothing Was Bought');
});

// --- Finding them ------------------------------------------------------------------

it('filters the Packages list to packages with an unfinished purchase', function (): void {
    $blocked = unshippedPackage();
    strandedDirectOffer($blocked);
    $settled = unshippedPackage();
    ShippingOffer::factory()->direct()->declined()->create(['package_id' => $settled->id]);

    $this->actingAs(User::factory()->manager()->create());

    Livewire::test(ListPackages::class)
        ->filterTable('unresolved_purchase', true)
        ->assertCanSeeTableRecords([$blocked])
        ->assertCanNotSeeTableRecords([$settled]);
});

it('counts packages with an unfinished purchase on the Exceptions widget, linking to that filter', function (): void {
    Cache::flush();
    $package = unshippedPackage();
    strandedDirectOffer($package);
    strandedDirectOffer($package);

    Livewire::actingAs(User::factory()->manager()->create())
        ->test(ExceptionsWidget::class)
        ->assertSee('Unfinished Label Purchases')
        ->assertSeeHtml(e(PackageResource::unresolvedPurchasesUrl()));

    expect(resolver()->needingAPerson()->distinct()->count('package_id'))->toBe(1);
});

it('asks what to do with a confirmed sale, and what was found for one nobody heard back about', function (): void {
    $package = unshippedPackage();
    $confirmed = ShippingOffer::factory()->direct()->consumed()->create([
        'package_id' => $package->id,
        'service_name' => 'USPS Ground Advantage Machinable Single-piece',
        'price' => 8.40,
    ]);
    $awaiting = strandedDirectOffer($package);

    expect(array_keys(ResolveUnaccountedPurchaseAction::outcomes($confirmed)))->toBe(['void_label', 'label_exists', 'already_voided'])
        ->and(array_keys(ResolveUnaccountedPurchaseAction::outcomes($awaiting)))->toBe(['void_label', 'label_exists', 'already_voided', 'nothing_bought'])
        ->and(ResolveUnaccountedPurchaseAction::describe($confirmed))
        ->toStartWith('USPS Ground Advantage Machinable Single-piece, $8.40')
        ->and(ResolveUnaccountedPurchaseAction::describe($awaiting))->toStartWith('USPS Priority Mail, $8.40');
});

// --- Void it, or already voided ---------------------------------------------------

it('records a confirmed label and voids it through the source in one step', function (): void {
    $package = unshippedPackage();
    $offer = ShippingOffer::factory()->direct()->consumed()->create([
        'package_id' => $package->id,
        'purchase_reference' => '9200190380793700250067',
    ]);
    $manager = User::factory()->manager()->create();

    $labels = Mockery::mock(PackageLabelWorkflow::class);
    $labels->shouldReceive('voidLabel')
        ->once()
        ->withArgs(fn (Package $voided, User $user): bool => $voided->is($package)
            && $voided->status === PackageStatus::Shipped
            && $voided->tracking_number === '9200190380793700250067'
            && $user->is($manager))
        ->andReturn(LabelVoidResult::success('Label voided successfully.'));
    app()->instance(PackageLabelWorkflow::class, $labels);

    $result = resolver()->recordLabelAndVoid($offer, '9200190380793700250067', $manager);

    expect($result->success)->toBeTrue()
        ->and(ShippingOffer::query()->unaccounted()->count())->toBe(0)
        ->and(AuditLog::where('action', AuditAction::PurchaseResolvedByHand)->latest('id')->first()->new_values['outcome'])
        ->toBe('label_recorded_to_void');
});

it('records a label already voided at the source without asking it, freeing the package', function (): void {
    $package = unshippedPackage();
    $offer = ShippingOffer::factory()->direct()->consumed()->create([
        'package_id' => $package->id,
        'purchase_reference' => '9200190380793700250067',
    ]);

    $this->actingAs(User::factory()->manager()->create());

    Livewire::test(ViewPackage::class, ['record' => $package->id])
        ->callAction(recordWhatWasFound(), data: ['outcome' => 'already_voided'])
        ->assertHasNoActionErrors()
        ->assertNotified('Label Voided');

    expect($package->fresh()->status)->toBe(PackageStatus::Unshipped)
        ->and($package->labels()->sole()->tracking_number)->toBe('9200190380793700250067')
        ->and($package->labels()->sole()->voided_at)->not->toBeNull()
        ->and(ShippingOffer::query()->unaccounted()->count())->toBe(0)
        ->and($offer->fresh()->purchase_reference)->toBe('9200190380793700250067');
});

it('says the label is recorded when voiding it fails', function (): void {
    $package = unshippedPackage();
    ShippingOffer::factory()->direct()->consumed()->create(['package_id' => $package->id]);

    $labels = Mockery::mock(PackageLabelWorkflow::class);
    $labels->shouldReceive('voidLabel')->once()->andReturn(LabelVoidResult::failure('Void failed', 'USPS returned status 400.'));
    app()->instance(PackageLabelWorkflow::class, $labels);

    $this->actingAs(User::factory()->manager()->create());

    Livewire::test(ViewPackage::class, ['record' => $package->id])
        ->callAction(recordWhatWasFound(), data: ['outcome' => 'void_label'])
        ->assertNotified('Recorded, Not Voided');

    expect($package->fresh()->status)->toBe(PackageStatus::Shipped)
        ->and(ShippingOffer::query()->unaccounted()->count())->toBe(0);
});

// --- Review: lock, announcing, evidence, Amazon identifiers --------------------------

it('will not settle a purchase while the package\'s purchase lock is held', function (): void {
    $package = unshippedPackage();
    $offer = strandedDirectOffer($package);
    $lock = PurchaseLock::for($package);
    $lock->get();

    try {
        expect(fn () => resolver()->recordNothingBought($offer, User::factory()->manager()->create()))
            ->toThrow(PurchaseNotResolvableException::class, 'being bought or checked right now');
    } finally {
        $lock->release();
    }

    expect($offer->fresh()->purchase_failed_at)->toBeNull();
});

it('holds a label recorded to be voided from every export path, releasing it only if the void is refused', function (string $outcome): void {
    Event::fake([PackageShipped::class]);
    $package = unshippedPackage();
    $offer = ShippingOffer::factory()->direct()->consumed()->create(['package_id' => $package->id]);

    $labels = Mockery::mock(PackageLabelWorkflow::class);
    $labels->shouldReceive('voidLabel')->once()->andReturnUsing(function (Package $shipped) use ($outcome): LabelVoidResult {
        // While USPS is being asked: shipped, but held from the scheduled export.
        expect($shipped->fresh()->status)->toBe(PackageStatus::Shipped)
            ->and($shipped->fresh()->exported)->toBeTrue()
            ->and(app(PackageExportService::class)->previewUnexported()->pluck('id'))->not->toContain($shipped->id);

        return match ($outcome) {
            'voided' => tap(LabelVoidResult::success(), fn (): VoidedLabel => $shipped->clearShipping(VoidReason::Operator, null)),
            'voided, not recorded' => LabelVoidResult::voidedNotRecorded('The label was voided, but PolyBag could not record it.'),
            default => LabelVoidResult::failure('Void failed', 'USPS returned status 400.'),
        };
    });
    app()->instance(PackageLabelWorkflow::class, $labels);

    resolver()->recordLabelAndVoid($offer, (string) $offer->purchase_reference, User::factory()->manager()->create());

    if ($outcome === 'refused') {
        Event::assertDispatchedTimes(PackageShipped::class, 1);
        expect($package->fresh()->exported)->toBeFalse();
    } else {
        Event::assertNotDispatched(PackageShipped::class);
    }

    if ($outcome === 'voided, not recorded') {
        // Still reads as shipped, on a label that no longer exists: kept held.
        expect($package->fresh()->status)->toBe(PackageStatus::Shipped)
            ->and($package->fresh()->exported)->toBeTrue();
    }
})->with(['voided', 'voided, not recorded', 'refused']);

it('does not announce a label recorded as already voided', function (): void {
    Event::fake([PackageShipped::class]);
    $package = unshippedPackage();
    $offer = ShippingOffer::factory()->direct()->consumed()->create(['package_id' => $package->id]);

    resolver()->recordLabelAlreadyVoided($offer, (string) $offer->purchase_reference, User::factory()->manager()->create());

    expect($package->fresh()->status)->toBe(PackageStatus::Unshipped);
    Event::assertNotDispatched(PackageShipped::class);
});

it('treats a source saying the label exists as a sale, even with no reply recorded', function (): void {
    $package = unshippedPackage();
    $offer = strandedDirectOffer($package, [
        'purchase_context' => [OfferStore::UNRECOVERABLE_REASON => 'USPS will not send a label again after its mailing date of Sep 29, 2026.'],
    ]);

    expect($offer->isKnownSold())->toBeTrue()
        ->and(array_keys(ResolveUnaccountedPurchaseAction::outcomes($offer)))->toBe(['void_label', 'label_exists', 'already_voided'])
        ->and(fn () => resolver()->recordNothingBought($offer, User::factory()->manager()->create()))
        ->toThrow(PurchaseNotResolvableException::class);

    expect($offer->fresh()->isAwaitingPurchaseConfirmation())->toBeTrue();
});

it('keeps Amazon\'s shipment and carrier identifiers on a label recorded by hand, so it can be voided and tracked', function (): void {
    $package = unshippedPackage();
    $offer = ShippingOffer::factory()->consumed()->create([
        'package_id' => $package->id,
        'postage_data_source_id' => DataSource::factory()->amazon()->create()->id,
        'carrier' => 'USPS',
        'service_name' => 'USPS Ground Advantage',
        'purchase_reference' => 'amzn-shipment-123',
        'rate_metadata' => ['amazonCarrierId' => 'USPS', 'amazonServiceId' => 'std-us-swa-mfn'],
    ]);

    resolver()->recordLabel($offer, '9400111899223456789012', User::factory()->manager()->create());

    $package->refresh();

    expect(AmazonBuyShippingAdapter::shipmentIdFor($package))->toBe('amzn-shipment-123')
        ->and($package->metadata[AmazonBuyShippingAdapter::CARRIER_ID_KEY])->toBe('USPS')
        ->and($package->metadata[AmazonBuyShippingAdapter::SERVICE_ID_KEY])->toBe('std-us-swa-mfn')
        ->and($package->labels()->sole()->source_label_reference)->toBe('amzn-shipment-123');
});

// A Shopify purchase writes a purchase-time ShippingOffer so it flows through
// the same Exceptions count, Packages filter, and package-page callout as
// every other postage source.

function strandedShopifyOffer(Package $package, array $attributes = []): ShippingOffer
{
    $source = createShopifyDataSource();

    return ShippingOffer::factory()->priceless()->awaitingConfirmation()->create([
        'package_id' => $package->id,
        'postage_data_source_id' => $source->id,
        'consumed_at' => now()->subHour(),
        ...$attributes,
    ]);
}

it('shows an unanswered Shopify purchase in the unified callout, counts it in Exceptions, and lets a manager record that nothing was bought', function (): void {
    Cache::flush();
    $package = unshippedPackage();
    $manager = User::factory()->manager()->create();

    $this->actingAs($manager);

    Livewire::test(ViewPackage::class, ['record' => $package->id])
        ->assertDontSee('Unfinished Label Purchase');

    strandedShopifyOffer($package);

    expect(resolver()->packagesNeedingAPersonCount())->toBe(1);

    Livewire::test(ListPackages::class)
        ->filterTable('unresolved_purchase', true)
        ->assertCanSeeTableRecords([$package]);

    Livewire::test(ViewPackage::class, ['record' => $package->id])
        ->assertSee('Unfinished Label Purchase')
        ->assertSee('Check the order in the Shopify admin')
        ->assertActionHidden(askAgain())
        ->assertActionVisible(recordWhatWasFound())
        ->callAction(recordWhatWasFound(), ['note' => 'Order is unfulfilled in the admin.'])
        ->assertNotified('Recorded: No Label');

    expect(ShippingOffer::query()->unaccounted()->count())->toBe(0)
        ->and(app(OfferStore::class)->hasUnresolvedPurchase($package->fresh()))->toBeFalse()
        ->and(AuditLog::query()->where('action', AuditAction::PurchaseResolvedByHand)->latest('id')->value('user_id'))->toBe($manager->id);
});

it('offers Ask Shopify again when an in-flight Shopify purchase holds a result ID', function (): void {
    $package = unshippedPackage();
    strandedShopifyOffer($package, [
        'purchase_context' => [ShopifyShippingLabelService::PURCHASE_RESULT_ID_KEY => 'gid://shopify/ShippingLabelPurchaseResult/1'],
    ]);

    $this->actingAs(User::factory()->manager()->create());

    Livewire::test(ViewPackage::class, ['record' => $package->id])
        ->assertSee('Unfinished Label Purchase')
        ->assertActionVisible(askAgain())
        ->assertActionVisible(recordWhatWasFound());
});

it('refuses to record a Shopify blind purchase label by hand', function (): void {
    $package = unshippedPackage();
    $offer = strandedShopifyOffer($package);

    expect(fn (): Package => resolver()->recordLabel($offer, '9400111899223456789012', User::factory()->manager()->create()))
        ->toThrow(PurchaseNotResolvableException::class, 'Shopify labels cannot be recorded or voided by hand');
});

it('does not offer a shipper the way out of an unanswered Shopify purchase', function (): void {
    $package = unshippedPackage();
    strandedShopifyOffer($package);

    $this->actingAs(User::factory()->create(['role' => Role::Packer]));

    Livewire::test(ViewPackage::class, ['record' => $package->id])
        ->assertSee('Unfinished Label Purchase')
        ->assertSee('A manager needs to settle this')
        ->assertActionHidden(askAgain())
        ->assertActionHidden(recordWhatWasFound());
});

it('blocks buying a direct-carrier label while a Shopify purchase on the package is unaccounted for', function (): void {
    $source = createShopifyDataSource([], ['oauth_access_token' => 'shpat_test_token']);
    $package = unshippedPackage();
    $package->shipment->update([
        'data_source_id' => $source->id,
        'metadata' => ['shopify_fulfillment_order_id' => 'gid://shopify/FulfillmentOrder/12345'],
    ]);

    ShippingOffer::factory()->priceless()->awaitingConfirmation()->create([
        'package_id' => $package->id,
        'postage_data_source_id' => $source->id,
        'consumed_at' => now()->subMinutes(5),
    ]);

    $uspsOffer = ShippingOffer::factory()->direct()->quotedFor($package)->create([
        'package_id' => $package->id,
    ]);

    Saloon::fake([
        MockResponse::make([
            'data' => [
                'nodes' => [[
                    'id' => 'gid://shopify/FulfillmentOrder/12345',
                    'fulfillments' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => []],
                ]],
            ],
        ]),
    ]);

    $result = app(PackageShippingWorkflow::class)->ship($package, new PackageShippingRequest(
        selectedRate: new RateResponse('USPS', 'PRIORITY_MAIL', 'Priority Mail', 8.40, offerId: $uspsOffer->public_id),
    ));

    expect($result->success)->toBeFalse()
        ->and($result->title)->toBe(PackageShippingResult::UNFINISHED_PURCHASE)
        ->and($uspsOffer->refresh()->consumed_at)->toBeNull()
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);
});

it('lets a manager clear a confirmed Shopify label once Shopify confirms it was voided in the admin', function (): void {
    $source = createShopifyDataSource([], ['oauth_access_token' => 'shpat_test_token']);
    $package = unshippedPackage();
    $package->shipment->update([
        'data_source_id' => $source->id,
        'metadata' => ['shopify_fulfillment_order_id' => 'gid://shopify/FulfillmentOrder/12345'],
    ]);

    $offer = ShippingOffer::factory()->priceless()->consumed()->create([
        'package_id' => $package->id,
        'postage_data_source_id' => $source->id,
        'purchase_reference' => 'gid://shopify/ShippingLabel/1',
    ]);

    Saloon::fake([
        MockResponse::make([
            'data' => [
                'nodes' => [[
                    'id' => 'gid://shopify/FulfillmentOrder/12345',
                    'fulfillments' => [
                        'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
                        'nodes' => [[
                            'id' => 'gid://shopify/Fulfillment/9',
                            'status' => 'CANCELLED',
                            'displayStatus' => 'LABEL_VOIDED',
                            'trackingInfo' => [['number' => '9400111899223197428490', 'company' => 'USPS', 'url' => null]],
                        ]],
                    ],
                ]],
            ],
        ]),
    ]);

    resolver()->recordNothingBought($offer, User::factory()->manager()->create(), 'Voided in Shopify admin');

    expect($offer->refresh()->purchase_failed_at)->not->toBeNull()
        ->and(app(OfferStore::class)->hasUnresolvedPurchase($package->fresh()))->toBeFalse()
        ->and(ShippingOffer::query()->unaccounted()->exists())->toBeFalse();
});

it('lets a manager record a printed Shopify label from the package page without typing a tracking number', function (): void {
    $source = createShopifyDataSource([], ['oauth_access_token' => 'shpat_test_token']);
    $package = unshippedPackage();
    $package->shipment->update([
        'data_source_id' => $source->id,
        'metadata' => ['shopify_fulfillment_order_id' => 'gid://shopify/FulfillmentOrder/12345'],
    ]);

    ShippingOffer::factory()->priceless()->awaitingConfirmation()->create([
        'package_id' => $package->id,
        'postage_data_source_id' => $source->id,
        'consumed_at' => now()->subMinutes(10),
    ]);

    Saloon::fake([
        MockResponse::make([
            'data' => [
                'nodes' => [[
                    'id' => 'gid://shopify/FulfillmentOrder/12345',
                    'fulfillments' => [
                        'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
                        'nodes' => [[
                            'id' => 'gid://shopify/Fulfillment/55',
                            'status' => 'SUCCESS',
                            'displayStatus' => 'LABEL_PURCHASED',
                            'createdAt' => now()->subMinutes(9)->toIso8601ZuluString(),
                            'trackingInfo' => [['number' => '9400111899223197428490', 'company' => 'ups_shipping', 'url' => null]],
                        ]],
                    ],
                ]],
            ],
        ]),
    ]);

    $this->actingAs(User::factory()->manager()->create());

    Livewire::test(ViewPackage::class, ['record' => $package->id])
        ->callAction(recordWhatWasFound(), data: [
            'outcome' => ResolveUnaccountedPurchaseAction::LABEL_EXISTS,
            'note' => 'Printed in Shopify admin',
        ])
        ->assertHasNoActionErrors()
        ->assertNotified('Label Kept');

    $package->refresh();

    expect($package->status)->toBe(PackageStatus::Shipped)
        ->and($package->tracking_number)->toBe('9400111899223197428490')
        ->and($package->carrier)->toBe('UPS')
        ->and($package->cost)->toBeNull()
        ->and($package->label_data)->toBeNull()
        ->and($package->isShopifyShipped())->toBeTrue()
        ->and(ShippingOffer::query()->unaccounted()->exists())->toBeFalse();
});

it('requires explicit confirmation on the package page to clear a confirmed Shopify sale when the connection is inactive', function (): void {
    $source = createShopifyDataSource([], ['oauth_access_token' => 'shpat_test_token']);
    $source->update(['active' => false]);
    $package = unshippedPackage();
    $package->shipment->update([
        'data_source_id' => $source->id,
        'metadata' => ['shopify_fulfillment_order_id' => 'gid://shopify/FulfillmentOrder/12345'],
    ]);

    $offer = ShippingOffer::factory()->priceless()->consumed()->create([
        'package_id' => $package->id,
        'postage_data_source_id' => $source->id,
        'purchase_reference' => 'gid://shopify/ShippingLabel/1',
    ]);

    $this->actingAs(User::factory()->manager()->create());

    Livewire::test(ViewPackage::class, ['record' => $package->id])
        ->callAction(recordWhatWasFound(), data: [
            'outcome' => ResolveUnaccountedPurchaseAction::NOTHING_BOUGHT,
            'confirm_admin_checked' => false,
        ])
        ->assertHasActionErrors(['confirm_admin_checked']);

    expect($offer->refresh()->purchase_failed_at)->toBeNull();

    Livewire::test(ViewPackage::class, ['record' => $package->id])
        ->callAction(recordWhatWasFound(), data: [
            'outcome' => ResolveUnaccountedPurchaseAction::NOTHING_BOUGHT,
            'confirm_admin_checked' => true,
            'note' => 'Store closed, verified no active label',
        ])
        ->assertHasNoActionErrors()
        ->assertNotified('Recorded: No Label');

    expect($offer->refresh()->purchase_failed_at)->not->toBeNull();
});

it('reveals the confirmation checkbox after Shopify reports a deleted fulfillment order, then clears once confirmed', function (): void {
    $source = createShopifyDataSource([], ['oauth_access_token' => 'shpat_test_token']);
    $package = unshippedPackage();
    $package->shipment->update([
        'data_source_id' => $source->id,
        'metadata' => ['shopify_fulfillment_order_id' => 'gid://shopify/FulfillmentOrder/12345'],
    ]);

    $offer = ShippingOffer::factory()->priceless()->consumed()->create([
        'package_id' => $package->id,
        'postage_data_source_id' => $source->id,
        'purchase_reference' => 'gid://shopify/ShippingLabel/1',
        'purchase_context' => [ShopifyShippingLabelService::FULFILLMENT_ORDER_ID_KEY => 'gid://shopify/FulfillmentOrder/12345'],
    ]);

    Saloon::fake([
        MockResponse::make(['data' => ['nodes' => [null]]]),
        MockResponse::make(['data' => ['nodes' => [null]]]),
    ]);

    $this->actingAs(User::factory()->manager()->create());

    Livewire::test(ViewPackage::class, ['record' => $package->id])
        ->mountAction(recordWhatWasFound())
        ->fillForm(['outcome' => ResolveUnaccountedPurchaseAction::NOTHING_BOUGHT])
        ->assertFormFieldHidden('confirm_admin_checked')
        ->callMountedAction()
        ->assertNotified('Not Recorded')
        ->assertActionMounted(recordWhatWasFound())
        ->assertFormFieldVisible('confirm_admin_checked')
        ->assertMountedActionModalSee('Shopify no longer returns this fulfillment order')
        ->fillForm([
            'outcome' => ResolveUnaccountedPurchaseAction::NOTHING_BOUGHT,
            'confirm_admin_checked' => true,
        ])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('Recorded: No Label');

    expect($offer->refresh()->purchase_failed_at)->not->toBeNull();
});

/** A Shopify purchase that was accepted, whose result PolyBag has not read. */
function acceptedShopifyOffer(Package $package, array $attributes = []): ShippingOffer
{
    $source = createShopifyDataSource([], ['oauth_access_token' => 'shpat_test_token']);
    $package->shipment->update([
        'data_source_id' => $source->id,
        'metadata' => ['shopify_fulfillment_order_id' => 'gid://shopify/FulfillmentOrder/12345'],
    ]);

    return ShippingOffer::factory()->priceless()->awaitingConfirmation()->create([
        'package_id' => $package->id,
        'postage_data_source_id' => $source->id,
        'service_code' => 'auto',
        'consumed_at' => now()->subHour(),
        'purchase_context' => [
            ShopifyShippingLabelService::PURCHASE_RESULT_ID_KEY => 'gid://shopify/ShippingLabelPurchaseResult/1',
            ShopifyShippingLabelService::FULFILLMENT_ORDER_ID_KEY => 'gid://shopify/FulfillmentOrder/12345',
        ],
        ...$attributes,
    ]);
}

/** @param  list<array<string, mixed>>  $labels */
function shopifyPurchaseResult(string $status, array $labels = []): MockResponse
{
    return MockResponse::make(['data' => ['node' => [
        'id' => 'gid://shopify/ShippingLabelPurchaseResult/1',
        'status' => $status,
        'done' => $status !== 'PENDING_PURCHASE',
        'errors' => [],
        'shippingLabels' => $labels,
    ]]]);
}

/** @param  list<array<string, mixed>>  $fulfillments */
function shopifyFulfillmentsReply(array $fulfillments = []): MockResponse
{
    return MockResponse::make(['data' => ['nodes' => [[
        'id' => 'gid://shopify/FulfillmentOrder/12345',
        'fulfillments' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => $fulfillments],
    ]]]]);
}

it('says the label was voided when asking again about a purchase that was still in progress', function (): void {
    $package = unshippedPackage();
    $offer = acceptedShopifyOffer($package);

    Saloon::fake([
        shopifyPurchaseResult('PURCHASED', [[
            'id' => 'gid://shopify/ShippingLabel/1',
            'trackingInfo' => ['company' => 'USPS', 'number' => '9400111899223197428490', 'url' => null],
            'shippingDocuments' => [['documentType' => 'LABEL', 'format' => 'PDF', 'url' => 'https://cdn.shopify.test/1.pdf']],
        ]]),
        shopifyFulfillmentsReply([[
            'id' => 'gid://shopify/Fulfillment/9',
            'status' => 'CANCELLED',
            'displayStatus' => 'LABEL_VOIDED',
            'trackingInfo' => [['number' => '9400111899223197428490', 'company' => 'USPS', 'url' => null]],
        ]]),
    ]);

    $this->actingAs(User::factory()->manager()->create());

    Livewire::test(ViewPackage::class, ['record' => $package->id])
        ->callAction(askAgain())
        ->assertNotified('Label Was Voided');

    expect($offer->refresh()->purchase_failed_at)->not->toBeNull()
        ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);
});

it('says nothing was bought when asking again about a purchase Shopify failed', function (): void {
    $package = unshippedPackage();
    acceptedShopifyOffer($package);

    Saloon::fake([shopifyPurchaseResult('PURCHASE_FAILED')]);

    $this->actingAs(User::factory()->manager()->create());

    Livewire::test(ViewPackage::class, ['record' => $package->id])
        ->callAction(askAgain())
        ->assertNotified('Nothing Was Bought');
});

it('asks Shopify about an old purchase before calling it pending or requiring confirmation', function (): void {
    $package = unshippedPackage();
    $offer = acceptedShopifyOffer($package, ['consumed_at' => now()->subHours(25)]);

    Saloon::fake([
        shopifyPurchaseResult('PENDING_PURCHASE'),
        shopifyFulfillmentsReply(),
        shopifyPurchaseResult('PENDING_PURCHASE'),
        shopifyFulfillmentsReply(),
    ]);

    $this->actingAs(User::factory()->manager()->create());

    Livewire::test(ViewPackage::class, ['record' => $package->id])
        ->mountAction(recordWhatWasFound())
        ->fillForm(['outcome' => ResolveUnaccountedPurchaseAction::NOTHING_BOUGHT])
        ->assertFormFieldHidden('confirm_admin_checked')
        ->callMountedAction()
        ->assertNotified('Not Recorded')
        ->assertFormFieldVisible('confirm_admin_checked')
        ->assertMountedActionModalSee('still reports this purchase as pending after 24 hours')
        ->fillForm(['confirm_admin_checked' => true])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('Recorded: No Label');

    expect($offer->refresh()->purchase_failed_at)->not->toBeNull();
});
