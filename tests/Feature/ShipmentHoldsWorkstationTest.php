<?php

use App\Contracts\DirectCarrierAdapter;
use App\Contracts\PackageDraftWorkflow;
use App\Contracts\PackageLabelWorkflow;
use App\DataTransferObjects\PackageDrafts\BatchPackageDraftInput;
use App\DataTransferObjects\PackageDrafts\Measurements;
use App\DataTransferObjects\PackageDrafts\PackageDraftInput;
use App\DataTransferObjects\Shipping\CancelResponse;
use App\DataTransferObjects\Shipping\PackagingRequirement;
use App\DataTransferObjects\Shipping\RateResponse;
use App\Enums\AuditAction;
use App\Enums\Deliverability;
use App\Enums\PackageStatus;
use App\Enums\PickBatchStatus;
use App\Enums\Role;
use App\Enums\ServiceCapability;
use App\Enums\ShipmentStatus;
use App\Exceptions\PackageDraftInvalidException;
use App\Filament\Pages\Pack;
use App\Filament\Pages\Ship;
use App\Filament\Resources\PickBatches\Pages\ViewPickBatch;
use App\Filament\Resources\PickBatches\RelationManagers\PickBatchShipmentsRelationManager;
use App\Models\AuditLog;
use App\Models\BoxSize;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\Package;
use App\Models\PickBatch;
use App\Models\PickBatchShipment;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShippingMethod;
use App\Models\User;
use App\Services\Carriers\CarrierRegistry;
use App\Services\SettingsService;
use Illuminate\Support\Collection;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    app(CarrierRegistry::class)->reset();
});

afterEach(function (): void {
    app(CarrierRegistry::class)->reset();
    app(SettingsService::class)->clearCache();
});

function workstationUser(Role $role): User
{
    $user = User::factory()->create(['role' => $role]);
    actingAs($user);

    return $user;
}

function turnOnWorkstationValidationGate(): void
{
    app(SettingsService::class)->set('address_validation_gate_enabled', true, 'boolean');
}

function workstationDraftInput(): PackageDraftInput
{
    return new PackageDraftInput(measurements: new Measurements('2.5', '6', '8', '10'), boxSizeId: null, items: []);
}

/**
 * A USPS adapter that quotes one rate, or fails the test if it is asked when
 * `$mayRate` is false.
 */
function registerWorkstationUspsAdapter(bool $mayRate = true): void
{
    $adapter = Mockery::mock(DirectCarrierAdapter::class);
    $adapter->shouldReceive('packagingRequirementFor')->andReturn(PackagingRequirement::shipperPackaging());
    $adapter->shouldReceive('getCarrierName')->andReturn('USPS');
    $adapter->shouldReceive('isConfigured')->andReturnTrue();
    $adapter->shouldReceive('prepareRateRequest')->andReturnNull();
    $adapter->shouldReceive('serviceCapability')->andReturn(ServiceCapability::Supported);
    $adapter->shouldReceive('offerCapability')->andReturn(ServiceCapability::Supported);
    $adapter->shouldReceive('offerDeclaredValueCap')->andReturnNull();

    if ($mayRate) {
        $adapter->shouldReceive('getRates')->andReturnUsing(fn (): Collection => collect([
            (new RateResponse('USPS', 'USPS_GROUND_ADVANTAGE', 'Ground Advantage', 8.50))->withCatalogIdentity(
                Carrier::where('name', 'USPS')->value('id'),
                CarrierService::where('service_code', 'USPS_GROUND_ADVANTAGE')->value('id'),
            ),
        ]));
    } else {
        $adapter->shouldNotReceive('getRates');
    }

    app(CarrierRegistry::class)->registerInstance('USPS', $adapter);
}

/**
 * @param  array<string, mixed>  $shipmentAttributes
 */
function workstationPackage(array $shipmentAttributes = []): Package
{
    $usps = Carrier::factory()->usps()->create();
    $method = ShippingMethod::factory()->create();
    $method->carrierServices()->attach(CarrierService::factory()->uspsGroundAdvantage()->create(['carrier_id' => $usps->id])->id);

    $shipment = Shipment::factory()->for($method)->create($shipmentAttributes);

    return Package::factory()->for($shipment)->create(['status' => PackageStatus::Unshipped]);
}

describe('Package Draft workflow', function (): void {
    it('refuses to save a draft for a held Shipment, for every role', function (Role $role): void {
        workstationUser($role);
        $shipment = Shipment::factory()->held('Fraud review')->create();

        expect(fn () => app(PackageDraftWorkflow::class)->saveForShipment($shipment, workstationDraftInput()))
            ->toThrow(PackageDraftInvalidException::class, 'On hold: Fraud review');

        expect(Package::where('shipment_id', $shipment->id)->exists())->toBeFalse();
    })->with([Role::Packer, Role::Manager, Role::Admin]);

    it('refuses a draft behind the validation gate only while the gate is on', function (): void {
        $shipment = Shipment::factory()->awaitingValidation()->create();

        expect(app(PackageDraftWorkflow::class)->saveForShipment($shipment, workstationDraftInput())->packageDraftId)->toBeInt();

        turnOnWorkstationValidationGate();

        expect(fn () => app(PackageDraftWorkflow::class)->saveForShipment($shipment, workstationDraftInput()))
            ->toThrow(PackageDraftInvalidException::class, 'Awaiting address validation');
    });

    it('saves a draft for a held Shipment that is no longer open', function (): void {
        $shipment = Shipment::factory()->held()->shipped()->create();

        expect(app(PackageDraftWorkflow::class)->saveForShipment($shipment, workstationDraftInput())->packageDraftId)->toBeInt();
    });

    it('still refuses a Batch Ship draft for a held Shipment', function (): void {
        $shipment = Shipment::factory()->held('Fraud review')->create();
        ShipmentItem::factory()->for($shipment)->create();

        expect(fn () => app(PackageDraftWorkflow::class)->createBatchReadyDraft(
            $shipment,
            new BatchPackageDraftInput(BoxSize::factory()->create()),
        ))->toThrow(PackageDraftInvalidException::class, 'On hold: Fraud review');
    });
});

describe('Scan & Pack', function (): void {
    it('opens a held Shipment with the hold callout and tells a Packer to ask a manager', function (): void {
        workstationUser(Role::Packer);
        $shipment = Shipment::factory()->held('Fraud review')->create(['deliverability' => Deliverability::Partial]);

        Livewire::test(Pack::class, ['shipment_id' => $shipment->id])
            ->assertSet('shipment.id', $shipment->id)
            ->assertNoRedirect()
            ->assertSeeHtml('data-testid="shipment-floor-block"')
            ->assertSee('Fraud review')
            ->assertSee('Partly verified')
            ->assertSee('Ask a manager to review and release it')
            ->assertActionHidden('releaseHold')
            ->assertDontSeeHtml('data-testid="shipment-address-warning"');
    });

    it('starts the page blocked, so the browser refuses scans, box, Save Draft and Ship', function (): void {
        workstationUser(Role::Packer);
        $held = Shipment::factory()->held()->create();
        $free = Shipment::factory()->create();

        expect(Livewire::test(Pack::class, ['shipment_id' => $held->id])->html())
            ->toContain('blocked: true')
            ->toContain('x-bind:inert="blocked"');

        $freeHtml = Livewire::test(Pack::class, ['shipment_id' => $free->id])->html();
        expect($freeHtml)->toContain('blocked: false');
        expect($freeHtml)->not->toContain('data-testid="shipment-floor-block"');
    });

    it('refuses Ship, the SHIP scan included, on a held Shipment and saves nothing', function (): void {
        workstationUser(Role::Manager);
        $shipment = Shipment::factory()->held('Fraud review')->create();

        Livewire::test(Pack::class, ['shipment_id' => $shipment->id])
            ->call('ship', [], null, '2.5', '6', '8', '10', false)
            ->assertNotified('Shipment On Hold')
            ->assertDispatched('shipping-error')
            ->assertNoRedirect();

        expect(Package::where('shipment_id', $shipment->id)->exists())->toBeFalse();
    });

    it('refuses Ship on a Shipment held after the page was opened', function (): void {
        workstationUser(Role::Packer);
        $shipment = Shipment::factory()->create();
        $page = Livewire::test(Pack::class, ['shipment_id' => $shipment->id]);

        $shipment->forceFill(['on_hold' => true, 'hold_reason' => 'Customer called'])->save();

        $page->call('ship', [], null, '2.5', '6', '8', '10', false)
            ->assertNotified('Shipment On Hold')
            ->assertDispatched('pack-floor-block-updated', blocked: true, title: 'Shipment On Hold');

        expect(Package::where('shipment_id', $shipment->id)->exists())->toBeFalse();
    });

    it('does not save packing progress for a Shipment held after the page was opened', function (): void {
        workstationUser(Role::Packer);
        $shipment = Shipment::factory()->create();
        $page = Livewire::test(Pack::class, ['shipment_id' => $shipment->id]);

        $shipment->forceFill(['on_hold' => true, 'hold_reason' => 'Customer called'])->save();

        $page->call('saveDraft', [], null, '2.5', '6', '8', '10')
            ->assertNotified('Progress Not Saved')
            ->assertReturned(null);

        expect(Package::where('shipment_id', $shipment->id)->exists())->toBeFalse();
    });

    it('lets a Manager release the hold inline and carry on packing', function (): void {
        $manager = workstationUser(Role::Manager);
        $shipment = Shipment::factory()->held('Fraud review')->create();

        Livewire::test(Pack::class, ['shipment_id' => $shipment->id])
            ->assertActionVisible('releaseHold')
            ->assertActionHasLabel('releaseHold', 'Release Hold')
            ->assertSee('Edit Address')
            ->callAction('releaseHold', ['note' => 'Customer confirmed'])
            ->assertNotified('Released')
            ->assertDispatched('pack-floor-block-updated', blocked: false, title: null, message: null)
            ->assertActionHidden('releaseHold')
            ->assertDontSeeHtml('data-testid="shipment-floor-block"');

        expect($shipment->fresh()->isOnHold())->toBeFalse();

        $audit = AuditLog::where('action', AuditAction::ShipmentHoldReleased)->sole();
        expect($audit->user_id)->toBe($manager->id)
            ->and($audit->metadata['note'])->toBe('Customer confirmed');

        expect(app(PackageDraftWorkflow::class)->saveForShipment($shipment->fresh(), workstationDraftInput())->packageDraftId)->toBeInt();
    });

    it('releases a held, gated Shipment in two steps: the hold, then the validation gate', function (): void {
        workstationUser(Role::Admin);
        turnOnWorkstationValidationGate();
        $shipment = Shipment::factory()->held('Fraud review')->awaitingValidation()->create();

        $page = Livewire::test(Pack::class, ['shipment_id' => $shipment->id])
            ->assertActionHasLabel('releaseHold', 'Release Hold')
            ->callAction('releaseHold')
            ->assertDispatched('pack-floor-block-updated', blocked: true, title: 'Awaiting Address Validation')
            ->assertSee('Awaiting address validation')
            ->assertActionVisible('releaseHold')
            ->assertActionHasLabel('releaseHold', 'Release Validation Gate');

        $afterHoldRelease = $shipment->fresh();
        expect($afterHoldRelease->isOnHold())->toBeFalse()
            ->and($afterHoldRelease->awaiting_validation)->toBeTrue();

        $page->callAction('releaseHold')
            ->assertDispatched('pack-floor-block-updated', blocked: false, title: null, message: null)
            ->assertActionHidden('releaseHold');

        expect($shipment->fresh()->awaiting_validation)->toBeFalse()
            ->and(AuditLog::where('action', AuditAction::ShipmentHoldReleased)->count())->toBe(2);
    });

    it('unlocks Pack if someone else already released the hold while the modal was open', function (): void {
        workstationUser(Role::Manager);
        $shipment = Shipment::factory()->held('Fraud review')->create();

        $page = Livewire::test(Pack::class, ['shipment_id' => $shipment->id])
            ->mountAction('releaseHold');

        $shipment->forceFill(['on_hold' => false, 'hold_reason' => null])->save();

        $page->callMountedAction()
            ->assertNotified('Nothing to release')
            ->assertDispatched('pack-floor-block-updated', blocked: false, title: null, message: null)
            ->assertDontSeeHtml('data-testid="shipment-floor-block"');
    });

    it('notifies without unlocking Pack if the Shipment was cancelled while the release modal was open', function (): void {
        workstationUser(Role::Manager);
        $shipment = Shipment::factory()->held('Fraud review')->create();

        $page = Livewire::test(Pack::class, ['shipment_id' => $shipment->id])
            ->mountAction('releaseHold');

        $shipment->forceFill(['status' => ShipmentStatus::Cancelled])->save();

        $page->callMountedAction()
            ->assertNotified('Nothing to release')
            ->assertNotDispatched('pack-floor-block-updated');
    });

    it('does not offer a Packer the release actions', function (): void {
        workstationUser(Role::Packer);
        turnOnWorkstationValidationGate();
        $shipment = Shipment::factory()->awaitingValidation()->create();

        Livewire::test(Pack::class, ['shipment_id' => $shipment->id])
            ->assertSee('Awaiting address validation')
            ->assertActionHidden('releaseHold')
            ->assertDontSee('Edit Address');
    });

    it('warns without blocking when an unheld address needs review', function (Deliverability $deliverability, string $severity): void {
        workstationUser(Role::Manager);
        $shipment = Shipment::factory()->create([
            'deliverability' => $deliverability,
            'validation_message' => 'Primary address confirmed, secondary number missing',
        ]);

        $html = Livewire::test(Pack::class, ['shipment_id' => $shipment->id])->html();
        expect($html)
            ->toContain('data-testid="shipment-address-warning"')
            ->toContain("data-severity=\"{$severity}\"")
            ->toContain('Primary address confirmed, secondary number missing')
            ->toContain('Edit Address')
            ->toContain('blocked: false');
        expect($html)->not->toContain('data-testid="shipment-floor-block"');
    })->with([
        'partly verified' => [Deliverability::Partial, 'warning'],
        "couldn't verify" => [Deliverability::Unverified, 'warning'],
        'not deliverable' => [Deliverability::No, 'danger'],
    ]);

    it('shows no address warning for a confirmed address', function (): void {
        workstationUser(Role::Packer);
        $shipment = Shipment::factory()->create(['deliverability' => Deliverability::Yes]);

        Livewire::test(Pack::class, ['shipment_id' => $shipment->id])
            ->assertDontSeeHtml('data-testid="shipment-address-warning"');
    });
});

describe('Ship', function (): void {
    it('shows the hold and asks no carrier for rates', function (): void {
        workstationUser(Role::Manager);
        registerWorkstationUspsAdapter(mayRate: false);
        $package = workstationPackage(['on_hold' => true, 'hold_reason' => 'Fraud review']);

        Livewire::test(Ship::class, ['package_id' => $package->id])
            ->assertNoRedirect()
            ->assertSeeHtml('data-testid="shipment-floor-block"')
            ->assertSeeHtml('data-testid="rates-held"')
            ->assertSee('Fraud review')
            ->assertSet('rateOptions', [])
            ->assertActionHidden('getRatesAgain')
            ->assertActionVisible('releaseHold');
    });

    it('fetches rates once a Manager releases the hold inline', function (): void {
        workstationUser(Role::Manager);
        registerWorkstationUspsAdapter();
        $package = workstationPackage(['on_hold' => true, 'hold_reason' => 'Fraud review']);

        $page = Livewire::test(Ship::class, ['package_id' => $package->id])
            ->assertSet('rateOptions', []);

        $page->callAction('releaseHold')
            ->assertNotified('Released')
            ->assertDontSeeHtml('data-testid="rates-held"');

        expect($page->get('rateOptions'))->toHaveCount(1);
    });

    it('fetches no rates after releasing only the hold of a Shipment behind the gate', function (): void {
        workstationUser(Role::Manager);
        turnOnWorkstationValidationGate();
        registerWorkstationUspsAdapter(mayRate: false);
        $package = workstationPackage(['on_hold' => true, 'hold_reason' => 'Fraud review', 'awaiting_validation' => true]);

        Livewire::test(Ship::class, ['package_id' => $package->id])
            ->callAction('releaseHold')
            ->assertSet('rateOptions', [])
            ->assertActionHasLabel('releaseHold', 'Release Validation Gate')
            ->assertSeeHtml('data-testid="rates-held"');
    });

    it('drops its rates rather than quote again for a Shipment held after the page was opened', function (): void {
        workstationUser(Role::Packer);
        registerWorkstationUspsAdapter();
        $package = workstationPackage();

        $page = Livewire::test(Ship::class, ['package_id' => $package->id]);
        expect($page->get('rateOptions'))->toHaveCount(1);

        $package->shipment->forceFill(['on_hold' => true, 'hold_reason' => 'Customer called'])->save();

        $page->call('refreshRates')
            ->assertNotified('Shipment On Hold')
            ->assertSet('rateOptions', [])
            ->assertSet('selectedRateIndex', null)
            ->assertActionHidden('releaseHold');
    });

    it('uses the validation gate title when refreshRates refuses a gated Shipment', function (): void {
        workstationUser(Role::Packer);
        registerWorkstationUspsAdapter();
        $package = workstationPackage();

        $page = Livewire::test(Ship::class, ['package_id' => $package->id]);
        expect($page->get('rateOptions'))->toHaveCount(1);

        turnOnWorkstationValidationGate();
        $package->shipment->forceFill(['awaiting_validation' => true])->save();

        $page->call('refreshRates')
            ->assertNotified('Awaiting Address Validation')
            ->assertSet('rateOptions', [])
            ->assertSet('selectedRateIndex', null);
    });

    it('drops rates, disables Buy & Print, and clears purchaseError when Ship is clicked after a mid-session hold', function (): void {
        workstationUser(Role::Manager);
        registerWorkstationUspsAdapter();
        $package = workstationPackage();

        $page = Livewire::test(Ship::class, ['package_id' => $package->id]);
        expect($page->get('rateOptions'))->toHaveCount(1)
            ->and($page->get('selectedRateIndex'))->not->toBeNull();

        $package->shipment->forceFill(['on_hold' => true, 'hold_reason' => 'Customer called'])->save();

        $page->call('ship')
            ->assertNotified('Shipment On Hold')
            ->assertSet('rateOptions', [])
            ->assertSet('selectedRateIndex', null)
            ->assertSet('purchaseError', null)
            ->assertActionDisabled('Ship')
            ->assertSeeHtml('data-testid="rates-held"');

        $page->callAction('releaseHold')
            ->assertNotified('Released')
            ->assertSet('purchaseError', null)
            ->assertDontSeeHtml('data-testid="purchase-error"')
            ->assertDontSeeHtml('data-testid="rates-held"');

        expect($page->get('rateOptions'))->toHaveCount(1);
    });

    it('does not open the blind-purchase confirmation modal when a Shipment was held after mount', function (): void {
        workstationUser(Role::Manager);
        registerWorkstationUspsAdapter();
        $package = workstationPackage();

        $page = Livewire::test(Ship::class, ['package_id' => $package->id])
            ->set('blindPurchaseOffers', [[
                'id' => 'blind-1',
                'sourceKind' => 'shopify',
                'sourceId' => 1,
                'sourceLabel' => 'Shopify',
                'selectionLabel' => 'Shopify Shipping',
                'priceUnknown' => true,
            ]])
            ->set('selectedBlindOfferId', 'blind-1');

        $package->shipment->forceFill(['on_hold' => true, 'hold_reason' => 'Customer called'])->save();

        $page->call('ship')
            ->assertNotified('Shipment On Hold')
            ->assertNotDispatched('open-modal')
            ->assertSet('selectedBlindOfferId', null)
            ->assertSet('blindPurchaseOffers', []);
    });

    it('fetches rates on Ship when someone else already released the hold while the modal was open', function (): void {
        workstationUser(Role::Manager);
        registerWorkstationUspsAdapter();
        $package = workstationPackage(['on_hold' => true, 'hold_reason' => 'Fraud review']);

        $page = Livewire::test(Ship::class, ['package_id' => $package->id])
            ->assertSet('rateOptions', [])
            ->mountAction('releaseHold');

        $package->shipment->forceFill(['on_hold' => false, 'hold_reason' => null])->save();

        $page->callMountedAction()
            ->assertNotified('Nothing to release')
            ->assertDontSeeHtml('data-testid="rates-held"');

        expect($page->get('rateOptions'))->toHaveCount(1);
    });

    it('does not quote rates when checkEarlierPurchase finds nothing on a held Shipment', function (): void {
        workstationUser(Role::Manager);
        registerWorkstationUspsAdapter(mayRate: false);
        $package = workstationPackage(['on_hold' => true, 'hold_reason' => 'Fraud review']);

        Livewire::test(Ship::class, ['package_id' => $package->id])
            ->call('checkEarlierPurchase')
            ->assertNotified('Nothing Was Bought')
            ->assertSet('rateOptions', [])
            ->assertSeeHtml('data-testid="rates-held"');
    });

    it('warns without blocking when an unheld address needs review', function (): void {
        workstationUser(Role::Packer);
        registerWorkstationUspsAdapter();
        $package = workstationPackage(['deliverability' => Deliverability::No, 'validation_message' => 'Address not found']);

        $page = Livewire::test(Ship::class, ['package_id' => $package->id])
            ->assertSeeHtml('data-testid="shipment-address-warning"')
            ->assertSeeHtml('data-severity="danger"')
            ->assertSee('Address not found')
            ->assertDontSee('Edit Address');

        expect($page->get('rateOptions'))->toHaveCount(1);
    });
});

describe('Labels already bought', function (): void {
    it('reprints the active Label of a held Shipment', function (): void {
        $user = workstationUser(Role::Packer);
        $shipment = Shipment::factory()->held()->create();
        $package = Package::factory()->for($shipment)->shipped()->create([
            'shipped_by_user_id' => $user->id,
            'label_data' => base64_encode('LABEL'),
        ]);

        expect(app(PackageLabelWorkflow::class)->labelForReprint($package, $user)->success)->toBeTrue();
    });

    it('voids the active Label of a held Shipment', function (): void {
        $shipment = Shipment::factory()->held()->create();
        $package = Package::factory()->for($shipment)->shipped()->create([
            'carrier' => 'USPS',
            'tracking_number' => '9400111899223456789012',
        ]);

        $adapter = Mockery::mock(DirectCarrierAdapter::class);
        $adapter->shouldReceive('cancelShipment')->once()->andReturn(CancelResponse::success('Label voided successfully.'));
        app(CarrierRegistry::class)->registerInstance('USPS', $adapter);

        $result = app(PackageLabelWorkflow::class)->voidLabel($package, User::factory()->manager()->create());

        expect($result->success)->toBeTrue()
            ->and($package->fresh()->status)->toBe(PackageStatus::Unshipped);
    });
});

describe('in-progress Pick Batches', function (): void {
    it('badges held and gated rows without touching their totes', function (): void {
        workstationUser(Role::Manager);
        turnOnWorkstationValidationGate();
        $batch = PickBatch::factory()->create(['total_shipments' => 3]);
        $held = PickBatchShipment::factory()->create(['pick_batch_id' => $batch->id, 'tote_code' => 'T-01']);
        $gated = PickBatchShipment::factory()->create(['pick_batch_id' => $batch->id, 'tote_code' => 'T-02']);
        $plain = PickBatchShipment::factory()->create(['pick_batch_id' => $batch->id, 'tote_code' => 'T-03']);

        $held->shipment->forceFill(['on_hold' => true, 'hold_reason' => 'Fraud review'])->save();
        $gated->shipment->forceFill(['awaiting_validation' => true])->save();

        Livewire::test(PickBatchShipmentsRelationManager::class, [
            'ownerRecord' => $batch,
            'pageClass' => ViewPickBatch::class,
        ])
            ->assertTableColumnStateSet('floor_block', 'On Hold', $held)
            ->assertTableColumnStateSet('floor_block', 'Awaiting validation', $gated)
            ->assertTableColumnStateSet('floor_block', null, $plain)
            ->assertTableColumnStateSet('tote_code', 'T-01', $held)
            ->assertSee('Fraud review');

        expect($batch->pickBatchShipments()->count())->toBe(3)
            ->and($held->fresh()->tote_code)->toBe('T-01');
    });

    it('does not badge a held Shipment that has since closed, on a completed batch', function (): void {
        workstationUser(Role::Manager);
        // A closing Shipment leaves an active batch; a completed one keeps it.
        $batch = PickBatch::factory()->create(['total_shipments' => 1, 'status' => PickBatchStatus::Completed]);
        $row = PickBatchShipment::factory()->create(['pick_batch_id' => $batch->id]);
        $row->shipment->forceFill(['on_hold' => true, 'hold_reason' => 'Fraud review'])->save();
        $row->shipment->forceFill(['status' => ShipmentStatus::Shipped])->save();

        Livewire::test(PickBatchShipmentsRelationManager::class, [
            'ownerRecord' => $batch,
            'pageClass' => ViewPickBatch::class,
        ])->assertTableColumnStateSet('floor_block', null, $row);
    });
});
