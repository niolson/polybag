<?php

use App\DataTransferObjects\BatchValidationResult;
use App\Enums\Deliverability;
use App\Enums\Role;
use App\Enums\ShipmentStatus;
use App\Filament\Pages\UnmappedShippingReferences;
use App\Filament\Resources\ShipmentResource\Pages\EditShipment;
use App\Filament\Resources\ShipmentResource\Pages\ListShipments;
use App\Filament\Resources\ShipmentResource\Pages\ViewShipment;
use App\Filament\Resources\ShipmentResource\RelationManagers\ShipmentItemsRelationManager;
use App\Jobs\GenerateLabelJob;
use App\Models\BoxSize;
use App\Models\LabelBatch;
use App\Models\Location;
use App\Models\Package;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\User;
use App\Services\BatchLabelService;
use App\Services\SettingsService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Admin]));
});

it('displays status column in shipment table', function (): void {
    $shipped = Shipment::factory()->shipped()->create();
    $notShipped = Shipment::factory()->create(['status' => ShipmentStatus::Open]);

    Livewire::test(ListShipments::class)
        ->set('activeStatusTab', 'all')
        ->assertCanSeeTableRecords([$shipped, $notShipped]);
});

it('shows every shipment on the All tab', function (): void {
    $shipped = Shipment::factory()->shipped()->create();
    $open = Shipment::factory()->create(['status' => ShipmentStatus::Open]);

    Livewire::test(ListShipments::class)
        ->set('activeStatusTab', 'all')
        ->assertCanSeeTableRecords([$open, $shipped]);
});

it('moves to the All tab when the status filter is used, so the two never stack', function (): void {
    $shipped = Shipment::factory()->shipped()->create();
    $open = Shipment::factory()->create(['status' => ShipmentStatus::Open]);

    Livewire::test(ListShipments::class)
        ->filterTable('status', ShipmentStatus::Shipped->value)
        ->assertSet('activeStatusTab', 'all')
        ->assertCanSeeTableRecords([$shipped])
        ->assertCanNotSeeTableRecords([$open]);
});

it('clears the status filter when a status tab is chosen', function (): void {
    $shipped = Shipment::factory()->shipped()->create();
    $open = Shipment::factory()->create(['status' => ShipmentStatus::Open]);

    Livewire::test(ListShipments::class)
        ->filterTable('status', ShipmentStatus::Open->value)
        ->set('activeStatusTab', ShipmentStatus::Shipped->value)
        ->assertSet('tableFilters.status.value', null)
        ->assertCanSeeTableRecords([$shipped])
        ->assertCanNotSeeTableRecords([$open]);
});

it('lets a status filter in the URL win over the status tab', function (): void {
    $shipped = Shipment::factory()->shipped()->create();
    $open = Shipment::factory()->create(['status' => ShipmentStatus::Open]);

    Livewire::withQueryParams(['filters' => ['status' => ['value' => ShipmentStatus::Shipped->value]]])
        ->test(ListShipments::class)
        ->assertSet('activeStatusTab', 'all')
        ->assertCanSeeTableRecords([$shipped])
        ->assertCanNotSeeTableRecords([$open]);
});

it('filters shipments by status', function (): void {
    $shipped = Shipment::factory()->shipped()->create();
    $notShipped = Shipment::factory()->create(['status' => ShipmentStatus::Open]);

    Livewire::test(ListShipments::class)
        ->filterTable('status', ShipmentStatus::Shipped->value)
        ->assertCanSeeTableRecords([$shipped])
        ->assertCanNotSeeTableRecords([$notShipped]);

    Livewire::test(ListShipments::class)
        ->filterTable('status', ShipmentStatus::Open->value)
        ->assertCanSeeTableRecords([$notShipped])
        ->assertCanNotSeeTableRecords([$shipped]);
});

it('filters shipments by status and deliverability tab groups together', function (): void {
    $matchingShipment = Shipment::factory()->create([
        'status' => ShipmentStatus::Open,
        'deliverability' => Deliverability::Yes,
    ]);
    $wrongStatusShipment = Shipment::factory()->create([
        'status' => ShipmentStatus::Shipped,
        'deliverability' => Deliverability::Yes,
    ]);
    $wrongDeliverabilityShipment = Shipment::factory()->create([
        'status' => ShipmentStatus::Open,
        'deliverability' => Deliverability::No,
    ]);

    Livewire::test(ListShipments::class)
        ->set('activeStatusTab', ShipmentStatus::Open->value)
        ->set('activeDeliverabilityTab', ListShipments::DELIVERABILITY_TAB_CONFIRMED)
        ->assertCanSeeTableRecords([$matchingShipment])
        ->assertCanNotSeeTableRecords([$wrongStatusShipment, $wrongDeliverabilityShipment]);
});

it('shows and filters shipment locations in multi-location mode', function (): void {
    config()->set('features.multi_location_enabled', true);
    app(SettingsService::class)->clearCache();
    $east = Location::factory()->create(['name' => 'East']);
    $west = Location::factory()->create(['name' => 'West']);
    $eastShipment = Shipment::factory()->create(['location_id' => $east]);
    $westShipment = Shipment::factory()->create(['location_id' => $west]);

    Livewire::test(ListShipments::class)
        ->assertTableColumnVisible('location.name')
        ->filterTable('location', $east->id)
        ->assertCanSeeTableRecords([$eastShipment])
        ->assertCanNotSeeTableRecords([$westShipment]);
});

it('batch ship carries the workstation\'s report printer answer into the batch', function (): void {
    // The bulk action's hidden `has_report_printer` is filled from
    // `localStorage.reportPrinter` by the batch-ship-local-storage view, the
    // way `label_format` is, and reaches every GenerateLabelJob — so a batch
    // started on a workstation with a report printer is not refused as if it
    // had none (shopify-shipping-carrier/07 constraint 4).
    Bus::fake();
    $this->actingAs(User::factory()->create(['role' => Role::Manager]));

    $boxSize = BoxSize::factory()->create();
    $shipment = Shipment::factory()->create();
    ShipmentItem::factory()->create(['shipment_id' => $shipment->id]);

    Livewire::test(ListShipments::class)
        ->callTableBulkAction('batch-ship', [$shipment], data: [
            'box_size_id' => $boxSize->id,
            'label_format' => 'pdf',
            'label_dpi' => null,
            'has_report_printer' => true,
        ]);

    Bus::assertBatched(fn ($batch): bool => $batch->jobs->count() === 1
        && $batch->jobs->every(fn (GenerateLabelJob $job): bool => $job->hasReportPrinter));
});

/**
 * A Batch Ship whose Shipments an overlapping run takes between validation
 * and drafting, as two Managers submitting at the same moment would.
 *
 * @param  list<Shipment>  $taken
 */
function batchShipRacedBy(array $taken): void
{
    app()->instance(BatchLabelService::class, new class($taken) extends BatchLabelService
    {
        /** @param  list<Shipment>  $taken */
        public function __construct(private array $taken) {}

        public function validateShipmentsForBatch(Collection $shipments, bool $hasReportPrinter = false): BatchValidationResult
        {
            $result = parent::validateShipmentsForBatch($shipments, $hasReportPrinter);

            foreach ($this->taken as $shipment) {
                Package::factory()->create(['shipment_id' => $shipment->id, 'status' => 'unshipped', 'weight' => 1.5]);
            }

            return $result;
        }
    });
}

it('batch ship skips a Shipment an overlapping run took, and batches the rest', function (): void {
    Bus::fake();
    $this->actingAs(User::factory()->create(['role' => Role::Manager]));
    $boxSize = BoxSize::factory()->create();
    [$taken, $other] = Shipment::factory()->count(2)->create()->all();
    ShipmentItem::factory()->create(['shipment_id' => $taken->id]);
    ShipmentItem::factory()->create(['shipment_id' => $other->id]);
    batchShipRacedBy([$taken]);

    Livewire::test(ListShipments::class)
        ->callTableBulkAction('batch-ship', [$taken, $other], data: ['box_size_id' => $boxSize->id, 'label_format' => 'pdf', 'label_dpi' => null])
        ->assertNotified('1 shipment(s) skipped')
        ->assertRedirect();

    expect(LabelBatch::sole()->items()->sole()->shipment_id)->toBe($other->id);
});

it('batch ship starts nothing when an overlapping run took every Shipment', function (): void {
    Bus::fake();
    $this->actingAs(User::factory()->create(['role' => Role::Manager]));
    $shipment = Shipment::factory()->create();
    ShipmentItem::factory()->create(['shipment_id' => $shipment->id]);
    batchShipRacedBy([$shipment]);

    Livewire::test(ListShipments::class)
        ->callTableBulkAction('batch-ship', [$shipment], data: ['box_size_id' => BoxSize::factory()->create()->id, 'label_format' => 'pdf', 'label_dpi' => null])
        ->assertNotified('1 shipment(s) skipped')
        ->assertNoRedirect();

    expect(LabelBatch::count())->toBe(0);
});

it('offers no bulk address validation, since every check is a billed API request', function (): void {
    Livewire::test(ListShipments::class)
        ->assertTableBulkActionDoesNotExist('validate-addresses');
});

it('shows the four grouped deliverability tabs in order', function (): void {
    Livewire::test(ListShipments::class)
        ->assertSeeInOrder(['All', 'Confirmed', 'Needs review', 'Not checked']);
});

it('groups deliverability into Confirmed, Needs review, and Not checked tabs', function (string $tab, array $expected): void {
    $shipments = collect(Deliverability::cases())->mapWithKeys(
        fn (Deliverability $deliverability): array => [
            $deliverability->value => Shipment::factory()->create(['deliverability' => $deliverability]),
        ],
    );

    $matching = collect($expected)->map(fn (Deliverability $d) => $shipments[$d->value])->all();
    $excluded = collect(Deliverability::cases())
        ->reject(fn (Deliverability $d): bool => in_array($d, $expected, true))
        ->map(fn (Deliverability $d) => $shipments[$d->value])
        ->all();

    Livewire::test(ListShipments::class)
        ->set('activeDeliverabilityTab', $tab)
        ->assertCanSeeTableRecords($matching)
        ->assertCanNotSeeTableRecords($excluded);
})->with([
    'confirmed' => [ListShipments::DELIVERABILITY_TAB_CONFIRMED, [Deliverability::Yes, Deliverability::Verified]],
    'needs review' => [ListShipments::DELIVERABILITY_TAB_NEEDS_REVIEW, [Deliverability::Partial, Deliverability::Unverified, Deliverability::No]],
    'not checked' => [ListShipments::DELIVERABILITY_TAB_NOT_CHECKED, [Deliverability::NotChecked]],
]);

it('filters by exact deliverability in the filter popover and keeps the deliverability tab in step', function (Deliverability $deliverability): void {
    $matching = Shipment::factory()->create(['deliverability' => $deliverability]);
    $other = Shipment::factory()->create([
        'deliverability' => $deliverability === Deliverability::No ? Deliverability::Yes : Deliverability::No,
    ]);

    Livewire::test(ListShipments::class)
        ->set('activeDeliverabilityTab', ListShipments::DELIVERABILITY_TAB_CONFIRMED)
        ->filterTable('deliverability', $deliverability->value)
        ->assertSet('activeDeliverabilityTab', 'all')
        ->assertCanSeeTableRecords([$matching])
        ->assertCanNotSeeTableRecords([$other]);
})->with(Deliverability::cases());

it('clears the exact deliverability filter when switching to a deliverability tab', function (): void {
    $confirmed = Shipment::factory()->create(['deliverability' => Deliverability::Yes]);
    $undeliverable = Shipment::factory()->create(['deliverability' => Deliverability::No]);

    Livewire::test(ListShipments::class)
        ->filterTable('deliverability', Deliverability::No->value)
        ->assertCanSeeTableRecords([$undeliverable])
        ->assertCanNotSeeTableRecords([$confirmed])
        ->set('activeDeliverabilityTab', ListShipments::DELIVERABILITY_TAB_CONFIRMED)
        ->assertSet('tableFilters.deliverability.value', null)
        ->assertCanSeeTableRecords([$confirmed])
        ->assertCanNotSeeTableRecords([$undeliverable]);
});

it('lets a deliverability filter in the URL win over the deliverability tab', function (): void {
    $confirmed = Shipment::factory()->create(['deliverability' => Deliverability::Yes]);
    $undeliverable = Shipment::factory()->create(['deliverability' => Deliverability::No]);

    Livewire::withQueryParams([
        'deliverability_tab' => ListShipments::DELIVERABILITY_TAB_CONFIRMED,
        'filters' => ['deliverability' => ['value' => Deliverability::No->value]],
    ])
        ->test(ListShipments::class)
        ->assertSet('activeDeliverabilityTab', 'all')
        ->assertCanSeeTableRecords([$undeliverable])
        ->assertCanNotSeeTableRecords([$confirmed]);
});

it('links an unmapped shipping reference to the page that maps it', function (): void {
    $shipment = Shipment::factory()->withoutShippingMethod()->create(['shipping_method_reference' => 'Standard Shipping']);

    Livewire::test(EditShipment::class, ['record' => $shipment->id])
        ->assertSeeHtml('href="'.e(UnmappedShippingReferences::getUrl()).'"')
        ->assertSee('Shipping method reference is unmapped.')
        ->assertDontSee('[Fix it]');
});

it('does not link a packer to the Map page they cannot open', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Packer]));
    $shipment = Shipment::factory()->withoutShippingMethod()->create(['shipping_method_reference' => 'Standard Shipping']);

    Livewire::test(ViewShipment::class, ['record' => $shipment->id])
        ->assertSee('Standard Shipping')
        ->assertDontSeeHtml('href="'.e(UnmappedShippingReferences::getUrl()).'"');
});

describe('the order\'s currency', function (): void {
    it('defaults a new Shipment to USD and saves an edited currency upper-cased', function (): void {
        $shipment = Shipment::factory()->create(['value' => 120.00]);

        expect($shipment->fresh()->currency)->toBe('USD');

        Livewire::test(EditShipment::class, ['record' => $shipment->id])
            ->assertFormSet(['currency' => 'USD'])
            ->fillForm(['currency' => 'cad'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($shipment->fresh()->currency)->toBe('CAD');
    });

    it('refuses a currency that is not a three-letter code', function (string $currency): void {
        $shipment = Shipment::factory()->create();

        Livewire::test(EditShipment::class, ['record' => $shipment->id])
            ->fillForm(['currency' => $currency])
            ->call('save')
            ->assertHasFormErrors(['currency']);
    })->with(['$', 'US', 'C4D']);

    it('fixes the currency once a Package has a Label', function (): void {
        $shipment = Shipment::factory()->create(['currency' => 'CAD']);
        Package::factory()->shipped()->for($shipment)->create();

        Livewire::test(EditShipment::class, ['record' => $shipment->id])
            ->assertFormFieldIsDisabled('currency')
            ->fillForm(['currency' => 'EUR'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($shipment->fresh()->currency)->toBe('CAD');
    });

    it('shows the value and its items\' values in the Shipment\'s currency', function (): void {
        $shipment = Shipment::factory()->create(['value' => 1234.50, 'currency' => 'EUR']);
        ShipmentItem::factory()->for($shipment)->create(['value' => 61.25]);

        Livewire::test(ViewShipment::class, ['record' => $shipment->id])
            ->assertSee('€1,234.50');

        Livewire::test(ShipmentItemsRelationManager::class, ['ownerRecord' => $shipment, 'pageClass' => ViewShipment::class])
            ->assertSee('€61.25');
    });
});
