<?php

use App\Contracts\PackageDraftWorkflow;
use App\DataTransferObjects\PackageDrafts\Measurements;
use App\DataTransferObjects\PackageDrafts\PackageDraftInput;
use App\Enums\BoxSizeType;
use App\Enums\CarrierPackaging;
use App\Enums\Role;
use App\Filament\Pages\ManualShip;
use App\Filament\Pages\Pack;
use App\Filament\Pages\PrintBoxSizeBarcodes;
use App\Filament\Resources\BoxSizeResource\Pages\CreateBoxSize;
use App\Filament\Resources\BoxSizeResource\Pages\EditBoxSize;
use App\Filament\Resources\BoxSizeResource\Pages\ListBoxSizes;
use App\Filament\Resources\ShipmentResource\Pages\ListShipments;
use App\Models\BoxSize;
use App\Models\Shipment;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Admin]));
});

it('shows live DIM math on the Box Size form for own packaging, including fractional rounding and USPS threshold', function (): void {
    $component = Livewire::test(CreateBoxSize::class)
        ->assertDontSee('DIM weight for UPS')
        ->fillForm([
            'label' => '10x8x6 Box',
            'type' => BoxSizeType::BOX->value,
            'length' => 10,
            'width' => 8,
            'height' => 6,
        ])
        ->assertSee('10 × 8 × 6')
        ->assertSee('= 480 in³ (0.28 ft³)')
        ->assertSee('4 lb DIM weight')
        ->assertSee('at or under 1 ft³ (1,728 in³)');

    // Fractional dimensions call out ceiling rounding.
    $component
        ->fillForm(['length' => 10.25])
        ->assertSee('10.25 × 8 × 6 in')
        ->assertSee('rounds up to')
        ->assertSee('11 × 8 × 6')
        ->assertSee('= 528 in³ (0.31 ft³)');

    // Over 1 cubic foot triggers USPS DIM note.
    $component
        ->fillForm([
            'length' => 14,
            'width' => 12,
            'height' => 12,
        ])
        ->assertSee('= 2,016 in³ (1.17 ft³)')
        ->assertSee('15 lb DIM weight')
        ->assertSee('over 1 ft³ (1,728 in³) — USPS dimensional weight applies');
});

it('shows flat-rate exemption on USPS Flat Rate and FedEx 10kg/25kg boxes, but keeps DIM math on weight-rated carrier packaging', function (): void {
    $uspsFlatRate = BoxSize::factory()->carrierPackaging(CarrierPackaging::UspsMediumFlatRateBox)->create([
        'label' => 'USPS Medium Flat Rate Box',
        'length' => 11.25,
        'width' => 8.75,
        'height' => 6,
    ]);

    Livewire::test(EditBoxSize::class, ['record' => $uspsFlatRate->id])
        ->assertSee('Flat-rate packaging — not billed by dimensional weight')
        ->assertDontSee('reference DIM weight');

    $fedex10kg = BoxSize::factory()->carrierPackaging(CarrierPackaging::Fedex10kgBox)->create([
        'label' => 'FedEx 10kg Box',
        'length' => 15.81,
        'width' => 12.94,
        'height' => 10.19,
    ]);

    Livewire::test(EditBoxSize::class, ['record' => $fedex10kg->id])
        ->assertSee('Fixed-rate packaging — not billed by dimensional weight')
        ->assertSee('10 kg (22 lb)')
        ->assertDontSee('reference DIM weight');

    $fedexMedium = BoxSize::factory()->carrierPackaging(CarrierPackaging::FedexMediumBox)->create([
        'label' => 'FedEx Medium Box (deep)',
        'length' => 11.25,
        'width' => 8.75,
        'height' => 4.38,
    ]);

    Livewire::test(EditBoxSize::class, ['record' => $fedexMedium->id])
        ->assertSee('11.25 × 8.75 × 4.38 in')
        ->assertSee('12 × 9 × 5')
        ->assertSee('4 lb reference DIM weight')
        ->assertSee('FedEx One Rate');
});

it('shows the DIM (÷139) column in the Box Sizes table with Flat rate for flat-rate packaging', function (): void {
    $own = BoxSize::factory()->create([
        'label' => '10x8x6 Box',
        'length' => 10,
        'width' => 8,
        'height' => 6,
        'carrier_packaging' => null,
    ]);
    $fedexBox = BoxSize::factory()->carrierPackaging(CarrierPackaging::FedexMediumBox)->create([
        'label' => 'FedEx Medium Box',
        'length' => 11.25,
        'width' => 8.75,
        'height' => 4.38,
    ]);
    $uspsFlat = BoxSize::factory()->carrierPackaging(CarrierPackaging::UspsMediumFlatRateBox)->create([
        'label' => 'USPS Medium Flat Rate Box',
        'length' => 11.25,
        'width' => 8.75,
        'height' => 6,
    ]);
    $fedex25kg = BoxSize::factory()->carrierPackaging(CarrierPackaging::Fedex25kgBox)->create([
        'label' => 'FedEx 25kg Box',
        'length' => 21.56,
        'width' => 16.56,
        'height' => 13.19,
    ]);

    Livewire::test(ListBoxSizes::class)
        ->assertTableColumnExists('dim_weight')
        ->assertTableColumnStateSet('dim_weight', '4 lb', $own)
        ->assertTableColumnStateSet('dim_weight', '4 lb', $fedexBox)
        ->assertTableColumnStateSet('dim_weight', 'Flat rate', $uspsFlat)
        ->assertTableColumnStateSet('dim_weight', 'Flat rate', $fedex25kg);
});

it('includes reference DIM weight on Manual Ship, Batch Ship, and barcode sheet while omitting it on flat-rate boxes', function (): void {
    $own = BoxSize::factory()->create([
        'label' => 'Medium Box',
        'length' => 10,
        'width' => 8,
        'height' => 6,
        'carrier_packaging' => null,
    ]);
    $flatRate = BoxSize::factory()->carrierPackaging(CarrierPackaging::UspsSmallFlatRateBox)->create([
        'label' => 'USPS Small Flat Rate Box',
        'length' => 8.69,
        'width' => 5.44,
        'height' => 1.75,
    ]);

    $manualShip = new ManualShip;
    expect($manualShip->getBoxSizeOptions())
        ->toMatchArray([
            $own->id => 'Medium Box (10" × 8" × 6" · 4 lb DIM)',
            $flatRate->id => 'USPS Small Flat Rate Box (8.69" × 5.44" × 1.75")',
        ])
        ->and($manualShip->flatRateBoxSizeIds())->toBe([$flatRate->id]);

    Livewire::test(ManualShip::class)
        ->assertSee('data-testid="manual-ship-dim-hint"', false);

    $shipment = Shipment::factory()->create();
    Livewire::test(ListShipments::class)
        ->selectTableRecords([$shipment->id])
        ->mountAction(TestAction::make('batch-ship')->table()->bulk())
        ->assertSchemaComponentExists(
            'box_size_id',
            'mountedActionSchema0',
            fn (Select $field): bool => $field->getOptions() === [
                $flatRate->id => 'USPS Small Flat Rate Box (8.69" × 5.44" × 1.75")',
                $own->id => 'Medium Box (10" × 8" × 6" · 4 lb DIM)',
            ],
        );

    Livewire::test(PrintBoxSizeBarcodes::class)
        ->assertSee('10" × 8" × 6" · 4 lb DIM')
        ->assertSee('8.69" × 5.44" × 1.75"')
        ->assertDontSee('8.69" × 5.44" × 1.75" ·');
});

it('renders a passive DIM hint on Pack only when a non-flat-rate box or custom dimensions exceed rounded actual weight', function (): void {
    $workflow = app(PackageDraftWorkflow::class);

    $ownBox = BoxSize::factory()->create([
        'label' => 'Medium Box',
        'length' => 10,
        'width' => 8,
        'height' => 6,
        'carrier_packaging' => null,
    ]);
    $flatRateBox = BoxSize::factory()->carrierPackaging(CarrierPackaging::UspsMediumFlatRateBox)->create([
        'label' => 'USPS Medium Flat Rate Box',
        'length' => 11.25,
        'width' => 8.75,
        'height' => 6,
    ]);

    // Light package in 4 lb DIM own box -> shows passive hint.
    $lightShipment = Shipment::factory()->create();
    $workflow->saveForShipment($lightShipment, new PackageDraftInput(
        measurements: new Measurements(2.55, 6, 8, 10),
        boxSizeId: $ownBox->id,
        items: [],
    ));

    $lightPack = Livewire::test(Pack::class, ['shipment_id' => $lightShipment->id]);
    $lightPackPage = $lightPack->instance();
    assert($lightPackPage instanceof Pack);
    expect($lightPackPage->dimensionalWeightHint())->toBe('DIM 4 lb (÷139, not USPS)');
    $lightPack->assertSee('DIM 4 lb (÷139, not USPS)');

    // Heavier package (ceil(3.5) = 4 lb == 4 lb DIM) -> no hint.
    $heavyShipment = Shipment::factory()->create();
    $workflow->saveForShipment($heavyShipment, new PackageDraftInput(
        measurements: new Measurements(3.5, 6, 8, 10),
        boxSizeId: $ownBox->id,
        items: [],
    ));

    $heavyPack = Livewire::test(Pack::class, ['shipment_id' => $heavyShipment->id]);
    $heavyPackPage = $heavyPack->instance();
    assert($heavyPackPage instanceof Pack);
    expect($heavyPackPage->dimensionalWeightHint())->toBeNull();

    // Flat-rate box -> no hint even with light weight.
    $flatRateShipment = Shipment::factory()->create();
    $workflow->saveForShipment($flatRateShipment, new PackageDraftInput(
        measurements: new Measurements(1.0, 6, 8.75, 11.25),
        boxSizeId: $flatRateBox->id,
        items: [],
    ));

    $flatRatePack = Livewire::test(Pack::class, ['shipment_id' => $flatRateShipment->id]);
    $flatRatePackPage = $flatRatePack->instance();
    assert($flatRatePackPage instanceof Pack);
    expect($flatRatePackPage->dimensionalWeightHint())->toBeNull();

    // Custom dimensions (no saved box) -> shows passive hint.
    $customShipment = Shipment::factory()->create();
    $workflow->saveForShipment($customShipment, new PackageDraftInput(
        measurements: new Measurements(1.0, 6, 8, 10),
        boxSizeId: null,
        items: [],
    ));

    $customPack = Livewire::test(Pack::class, ['shipment_id' => $customShipment->id]);
    $customPackPage = $customPack->instance();
    assert($customPackPage instanceof Pack);
    expect($customPackPage->dimensionalWeightHint())->toBe('DIM 4 lb (÷139, not USPS)');
    $customPack->assertSee('DIM 4 lb (÷139, not USPS)');
});
