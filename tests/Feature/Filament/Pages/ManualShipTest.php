<?php

use App\Contracts\AddressValidationInterface;
use App\Contracts\DirectCarrierAdapter;
use App\Contracts\PackageShippingWorkflow;
use App\DataTransferObjects\AddressValidationResult;
use App\DataTransferObjects\PackageShipping\PackageShippingResult;
use App\DataTransferObjects\Shipping\PackagingRequirement;
use App\DataTransferObjects\Shipping\RateResponse;
use App\Enums\AddressValidator;
use App\Enums\Deliverability;
use App\Enums\ValidationTrigger;
use App\Filament\Pages\ManualShip;
use App\Models\BoxSize;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\Channel;
use App\Models\Package;
use App\Models\Setting;
use App\Models\Shipment;
use App\Models\ShippingMethod;
use App\Models\ShippingOffer;
use App\Models\ShippingRule;
use App\Models\User;
use App\Services\AddressValidationService;
use App\Services\Carriers\CarrierRegistry;
use App\Services\ClientContext;
use App\Services\PackageLabels\SessionLastLabel;
use App\Services\SettingsService;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Livewire\Livewire;
use Tests\Support\FixedValidationPlan;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->actingAs(User::factory()->admin()->create(['auto_ship_enabled' => false]));
});

it('can render the manual ship page', function (): void {
    Livewire::test(ManualShip::class)->assertSuccessful();
});

it('creates a shipment and redirects to ship page', function (): void {
    Channel::factory()->create(['name' => 'Manual']);
    $box = BoxSize::factory()->create();
    $shippingMethod = ShippingMethod::factory()->create();

    Livewire::test(ManualShip::class)
        ->fillForm([
            'shipment_reference' => 'MAN-1001',
            'first_name' => 'Taylor',
            'last_name' => 'Jones',
            'address1' => '123 Main St',
            'city' => 'Seattle',
            'country' => 'US',
            'state_or_province' => 'WA',
            'postal_code' => '98101',
            'shipping_method_id' => $shippingMethod->id,
            'box_size_id' => $box->id,
            'weight' => 2.5,
            'height' => 10,
            'width' => 8,
            'length' => 6,
        ])
        ->call('ship')
        ->assertHasNoFormErrors();

    $shipment = Shipment::where('shipment_reference', 'MAN-1001')->first();

    expect($shipment)->not->toBeNull()
        ->and($shipment->first_name)->toBe('Taylor')
        ->and($shipment->shipping_method_id)->toBe($shippingMethod->id);

    expect(Package::where('shipment_id', $shipment->id)->exists())->toBeTrue();
});

it('creates its shipment in the default client\'s currency, which its products\' values are in', function (): void {
    Channel::factory()->create(['name' => 'Manual']);
    app(ClientContext::class)->default()->update(['currency' => 'CAD']);

    Livewire::test(ManualShip::class)
        ->fillForm([
            'shipment_reference' => 'MAN-CAD',
            'first_name' => 'Taylor',
            'address1' => '123 Main St',
            'city' => 'Seattle',
            'country' => 'US',
            'state_or_province' => 'WA',
            'postal_code' => '98101',
            'shipping_method_id' => ShippingMethod::factory()->create()->id,
            'box_size_id' => BoxSize::factory()->create()->id,
            'weight' => 2.5,
            'height' => 10,
            'width' => 8,
            'length' => 6,
        ])
        ->call('ship')
        ->assertHasNoFormErrors();

    expect(Shipment::where('shipment_reference', 'MAN-CAD')->sole()->currency)->toBe('CAD');
});

it('cannot create a shipment with no shipping method', function (): void {
    Channel::factory()->create(['name' => 'Manual']);
    $box = BoxSize::factory()->create();

    Livewire::test(ManualShip::class)
        ->fillForm([
            'shipment_reference' => 'MAN-NOMETHOD',
            'first_name' => 'Taylor',
            'last_name' => 'Jones',
            'address1' => '123 Main St',
            'city' => 'Seattle',
            'country' => 'US',
            'state_or_province' => 'WA',
            'postal_code' => '98101',
            'shipping_method_id' => null,
            'box_size_id' => $box->id,
            'weight' => 2.5,
            'height' => 10,
            'width' => 8,
            'length' => 6,
        ])
        ->call('ship')
        ->assertHasFormErrors(['shipping_method_id' => 'required']);

    expect(Shipment::count())->toBe(0);
});

it('uses the account auto-ship setting and redirects attended-only options to the ship page', function (): void {
    auth()->user()->update(['auto_ship_enabled' => true]);

    Channel::factory()->create(['name' => 'Manual']);
    $box = BoxSize::factory()->create();

    $workflow = Mockery::mock(PackageShippingWorkflow::class);
    $workflow->shouldReceive('autoShip')
        ->once()
        ->andReturn(PackageShippingResult::attendedSelectionRequired(
            'Attended Shipping Required',
            'Choose an available attended-only postage option.',
        ));
    app()->instance(PackageShippingWorkflow::class, $workflow);

    $component = Livewire::test(ManualShip::class)
        ->set('autoShipEnabled', false)
        ->fillForm([
            'shipment_reference' => 'MAN-AUTO-1',
            'first_name' => 'Sam',
            'last_name' => 'Lee',
            'address1' => '123 Main St',
            'city' => 'Seattle',
            'country' => 'US',
            'state_or_province' => 'WA',
            'postal_code' => '98101',
            'shipping_method_id' => ShippingMethod::factory()->create()->id,
            'box_size_id' => $box->id,
            'weight' => 2.5,
            'height' => 10,
            'width' => 8,
            'length' => 6,
        ])
        ->call('ship')
        ->assertNotified('Attended Shipping Required');

    $shipment = Shipment::where('shipment_reference', 'MAN-AUTO-1')->firstOrFail();
    $package = Package::where('shipment_id', $shipment->id)->firstOrFail();

    $component->assertRedirect('/ship/'.$package->id);

    expect(session('ship_return_url'))->toBe('/manual-ship');
});

it('auto ships under the shipping rules, and sends a Don\'t buy automatically decline to the Ship page with the rule as the reason', function (): void {
    auth()->user()->update(['auto_ship_enabled' => true]);
    app(CarrierRegistry::class)->reset();

    Channel::factory()->create(['name' => 'Manual']);
    $box = BoxSize::factory()->create();
    $carrier = Carrier::factory()->create(['name' => 'MockCarrier', 'active' => true]);
    $service = CarrierService::factory()->create(['carrier_id' => $carrier->id, 'name' => 'Ground', 'service_code' => 'GROUND', 'active' => true]);
    $method = ShippingMethod::factory()->create();
    $method->carrierServices()->attach($service->id);
    ShippingRule::factory()->holdForPerson()->forMethods($method)->create(['name' => 'Manual review']);

    $adapter = Mockery::mock(DirectCarrierAdapter::class);
    $adapter->shouldReceive('packagingRequirementFor')->andReturn(PackagingRequirement::shipperPackaging());
    $adapter->shouldReceive('isConfigured')->andReturnTrue();
    $adapter->shouldReceive('prepareRateRequest')->andReturnNull();
    $adapter->shouldReceive('getRates')->andReturn(collect([
        new RateResponse('MockCarrier', 'GROUND', 'Ground', 7.50, carrierServiceId: $service->id, carrierId: $carrier->id),
    ]));
    $adapter->shouldReceive('createShipment')->never();
    app(CarrierRegistry::class)->registerInstance('MockCarrier', $adapter);

    $component = Livewire::test(ManualShip::class)
        ->fillForm([
            'shipment_reference' => 'MAN-RULE-1',
            'first_name' => 'Sam',
            'last_name' => 'Lee',
            'address1' => '123 Main St',
            'city' => 'Seattle',
            'country' => 'US',
            'state_or_province' => 'WA',
            'postal_code' => '98101',
            'shipping_method_id' => $method->id,
            'box_size_id' => $box->id,
            'weight' => 2.5,
            'height' => 10,
            'width' => 8,
            'length' => 6,
        ])
        ->call('ship')
        ->assertNotified('Held for a Person');

    $package = Package::whereRelation('shipment', 'shipment_reference', 'MAN-RULE-1')->firstOrFail();

    $component->assertRedirect('/ship/'.$package->id);

    app(CarrierRegistry::class)->reset();
});

it('auto ships nothing while the label printer is reported offline', function (): void {
    auth()->user()->update(['auto_ship_enabled' => true]);

    Channel::factory()->create(['name' => 'Manual']);
    $box = BoxSize::factory()->create();

    $workflow = Mockery::mock(PackageShippingWorkflow::class);
    $workflow->shouldNotReceive('autoShip');
    app()->instance(PackageShippingWorkflow::class, $workflow);

    Livewire::test(ManualShip::class)
        ->set('labelPrinterProblem', 'Zebra ZP 450 is offline')
        ->fillForm([
            'shipment_reference' => 'MAN-OFFLINE-1',
            'first_name' => 'Sam',
            'last_name' => 'Lee',
            'address1' => '123 Main St',
            'city' => 'Seattle',
            'country' => 'US',
            'state_or_province' => 'WA',
            'postal_code' => '98101',
            'shipping_method_id' => ShippingMethod::factory()->create()->id,
            'box_size_id' => $box->id,
            'weight' => 2.5,
            'height' => 10,
            'width' => 8,
            'length' => 6,
        ])
        ->call('ship')
        ->assertNotified('Label printer is offline')
        ->assertNoRedirect();

    // Refused before anything was made, so the form can simply be submitted again.
    expect(Shipment::where('shipment_reference', 'MAN-OFFLINE-1')->exists())->toBeFalse();
});

it('sends an unanswered purchase to its ship page rather than back to the form', function (): void {
    // project-review/01: resubmitting the form would create a new package and
    // buy again. The package's own Ship page asks the carrier first.
    auth()->user()->update(['auto_ship_enabled' => true]);

    Channel::factory()->create(['name' => 'Manual']);
    $box = BoxSize::factory()->create();

    $workflow = Mockery::mock(PackageShippingWorkflow::class);
    $workflow->shouldReceive('autoShip')
        ->once()
        ->andReturnUsing(function (Package $package): PackageShippingResult {
            ShippingOffer::factory()->awaitingConfirmation()->create(['package_id' => $package->id]);

            return PackageShippingResult::failed('Carrier Timeout', 'The MockCarrier API is not responding.');
        });
    app()->instance(PackageShippingWorkflow::class, $workflow);

    $component = Livewire::test(ManualShip::class)
        ->fillForm([
            'shipment_reference' => 'MAN-AUTO-2',
            'first_name' => 'Sam',
            'last_name' => 'Lee',
            'address1' => '123 Main St',
            'city' => 'Seattle',
            'country' => 'US',
            'state_or_province' => 'WA',
            'postal_code' => '98101',
            'shipping_method_id' => ShippingMethod::factory()->create()->id,
            'box_size_id' => $box->id,
            'weight' => 2.5,
            'height' => 10,
            'width' => 8,
            'length' => 6,
        ])
        ->call('ship')
        ->assertNotified('Carrier Timeout');

    $shipment = Shipment::where('shipment_reference', 'MAN-AUTO-2')->firstOrFail();
    $package = Package::where('shipment_id', $shipment->id)->firstOrFail();

    $component->assertRedirect('/ship/'.$package->id);

    expect(session('ship_return_url'))->toBe('/manual-ship');
});

it('rejects shipping when no name or company is provided', function (): void {
    Channel::factory()->create(['name' => 'Manual']);
    $box = BoxSize::factory()->create();

    Livewire::test(ManualShip::class)
        ->fillForm([
            'first_name' => '',
            'last_name' => '',
            'company' => '',
            'address1' => '123 Main St',
            'city' => 'Seattle',
            'country' => 'US',
            'state_or_province' => 'WA',
            'postal_code' => '98101',
            'shipping_method_id' => ShippingMethod::factory()->create()->id,
            'box_size_id' => $box->id,
            'weight' => 2.5,
            'height' => 10,
            'width' => 8,
            'length' => 6,
        ])
        ->call('ship')
        ->assertNotified('Missing Info')
        ->assertHasErrors(['data.first_name', 'data.company']);

    expect(Shipment::count())->toBe(0);
});

it('redirects to pack page without overriding the account auto-ship policy when scan_to_add_enabled is on', function (): void {
    Setting::create(['key' => 'scan_to_add_enabled', 'value' => '1', 'type' => 'boolean', 'group' => 'general']);
    app(SettingsService::class)->clearCache();

    Channel::factory()->create(['name' => 'Manual']);
    $box = BoxSize::factory()->create();

    $component = Livewire::test(ManualShip::class)
        ->fillForm([
            'shipment_reference' => 'MAN-2001',
            'first_name' => 'Alex',
            'last_name' => 'Smith',
            'address1' => '456 Pine Ave',
            'city' => 'Portland',
            'country' => 'US',
            'state_or_province' => 'OR',
            'postal_code' => '97201',
            'shipping_method_id' => ShippingMethod::factory()->create()->id,
            'box_size_id' => $box->id,
            'weight' => 1.5,
            'height' => 8,
            'width' => 6,
            'length' => 4,
        ])
        ->call('ship')
        ->assertHasNoFormErrors();

    $shipment = Shipment::where('shipment_reference', 'MAN-2001')->first();
    expect($shipment)->not->toBeNull();

    $package = Package::where('shipment_id', $shipment->id)->first();
    expect($package)->not->toBeNull()
        ->and((float) $package->weight)->toBe(1.5);

    expect(session()->has('pack_auto_ship_override'))->toBeFalse();

    $component->assertRedirect('/pack/'.$shipment->id);
});

it('warns about the address only when validation did not confirm it', function (Deliverability $deliverability, bool $warns): void {
    Channel::factory()->create(['name' => 'Manual']);
    $box = BoxSize::factory()->create();
    $shippingMethod = ShippingMethod::factory()->create();

    app()->instance(AddressValidationService::class, new AddressValidationService(new FixedValidationPlan([
        new class($deliverability) implements AddressValidationInterface
        {
            public function __construct(private readonly Deliverability $deliverability) {}

            public function supports(string $country): bool
            {
                return true;
            }

            public function validator(): AddressValidator
            {
                return AddressValidator::Usps;
            }

            public function validate(Shipment $shipment): AddressValidationResult
            {
                $shipment->forceFill([
                    'deliverability' => $this->deliverability,
                    'validation_message' => 'Stub validation result',
                ])->save();

                return AddressValidationResult::settled();
            }
        },
    ])));

    Livewire::test(ManualShip::class)
        ->fillForm([
            'shipment_reference' => 'MAN-2001',
            'first_name' => 'Taylor',
            'last_name' => 'Jones',
            'address1' => '123 Main St',
            'city' => 'Seattle',
            'country' => 'US',
            'state_or_province' => 'WA',
            'postal_code' => '98101',
            'shipping_method_id' => $shippingMethod->id,
            'box_size_id' => $box->id,
            'weight' => 2.5,
            'height' => 10,
            'width' => 8,
            'length' => 6,
        ])
        ->call('ship');

    // The notices name the validator that settled the address.
    expect(sentNotifications()->map(fn (Notification $notification): array => [$notification->getTitle(), $notification->getBody()])->all())
        ->toBe([$warns
            ? ['Address Warning', 'USPS: Stub validation result']
            : ['Address '.mb_strtolower($deliverability->getLabel()), 'Checked by USPS.']]);

    expect(Shipment::where('shipment_reference', 'MAN-2001')->sole()->validationAnswers()->sole()->trigger)
        ->toBe(ValidationTrigger::Manual);
})->with([
    'deliverable' => [Deliverability::Yes, false],
    'verified' => [Deliverability::Verified, false],
    'partly verified' => [Deliverability::Partial, true],
    "couldn't verify" => [Deliverability::Unverified, true],
    'not deliverable' => [Deliverability::No, true],
]);

it('writes the scale reading into Weight only when the reading changes', function (): void {
    // The scale stream runs in Alpine, out of a Livewire test's reach, so this
    // checks the rule the page ships: every changed reading is written, zero and
    // negative included, and a typed weight survives a steady reading.
    Livewire::test(ManualShip::class)
        ->assertSee('if (formatted !== this.lastScaleWeight) {', escape: false);
});

it('shows the scale status under Weight as Pack does', function (): void {
    Livewire::test(ManualShip::class)
        ->assertSeeHtml('data-testid="scale-status"')
        ->assertSee('No scale connected')
        ->assertSee('Connecting to scale...')
        ->assertSee('Negative weight — zero the scale')
        ->assertSee('Scale in motion...')
        ->assertSee('Too light for the scale to read.');
});

it('puts Weight before Box Size, with the scale status on a full-width row under both', function (): void {
    // A status in Weight's own helper text wrapped in its half-width column and
    // changed the section's height as the scale moved.
    Livewire::test(ManualShip::class)
        ->assertSeeHtmlInOrder([
            'form.weight',
            'form.box_size_id',
            'data-testid="scale-status"',
            'form.height',
        ]);
});

/**
 * @return array<string, mixed>
 */
function manualShipFormWithWeight(string $weight): array
{
    return [
        'shipment_reference' => 'MAN-3001',
        'first_name' => 'Taylor',
        'last_name' => 'Jones',
        'address1' => '123 Main St',
        'city' => 'Seattle',
        'country' => 'US',
        'state_or_province' => 'WA',
        'postal_code' => '98101',
        'shipping_method_id' => ShippingMethod::factory()->create()->id,
        'box_size_id' => BoxSize::factory()->create()->id,
        'weight' => $weight,
        'height' => 10,
        'width' => 8,
        'length' => 6,
    ];
}

it('ships a steady 0.00 scale reading at the minimum weight', function (): void {
    Channel::factory()->create(['name' => 'Manual']);

    Livewire::test(ManualShip::class)
        ->fillForm(manualShipFormWithWeight('0.00'))
        ->set('scaleReadsTooLight', true)
        ->call('ship')
        ->assertHasNoFormErrors();

    $package = Shipment::where('shipment_reference', 'MAN-3001')->sole()->packages()->sole();

    expect((float) $package->weight)->toBe(0.05);
});

it('refuses a zero weight that did not come from the scale', function (): void {
    Channel::factory()->create(['name' => 'Manual']);

    Livewire::test(ManualShip::class)
        ->fillForm(manualShipFormWithWeight('0.00'))
        ->call('ship')
        ->assertHasFormErrors(['weight']);

    expect(Shipment::where('shipment_reference', 'MAN-3001')->exists())->toBeFalse();
});

it('keeps a real weight even when the page last reported a too-light reading', function (): void {
    Channel::factory()->create(['name' => 'Manual']);

    Livewire::test(ManualShip::class)
        ->fillForm(manualShipFormWithWeight('1.25'))
        ->set('scaleReadsTooLight', true)
        ->call('ship')
        ->assertHasNoFormErrors();

    $package = Shipment::where('shipment_reference', 'MAN-3001')->sole()->packages()->sole();

    expect((float) $package->weight)->toBe(1.25);
});

it('remembers the form for the leave-page warning without its weight', function (): void {
    $page = Livewire::test(ManualShip::class)->set('data.weight', '3.20');

    $data = $page->get('data');
    $withoutWeight = md5((string) str(json_encode(Arr::except($data, 'weight'), JSON_UNESCAPED_UNICODE))->replace('\\', ''));
    $withWeight = md5((string) str(json_encode($data, JSON_UNESCAPED_UNICODE))->replace('\\', ''));

    expect($page->get('savedDataHash'))->toBe($withoutWeight)
        ->and($withoutWeight)->not()->toBe($withWeight);
});

it('goes back to a Custom box once a dimension no longer matches the chosen box', function (): void {
    $box = BoxSize::factory()->create(['length' => 8, 'width' => 6, 'height' => 4]);

    Livewire::test(ManualShip::class)
        ->set('data.box_size_id', (string) $box->id)
        ->assertSet('data.height', '4')
        ->set('data.length', '8.00')
        ->assertSet('data.box_size_id', (string) $box->id)
        ->set('data.height', '5.00')
        ->assertSet('data.box_size_id', null)
        ->assertSet('data.height', '5.00');
});

it('leaves every missing field to the form\'s own messages rather than browser bubbles', function (): void {
    expect(Livewire::test(ManualShip::class)->html())
        ->toMatch('/<form\b[^>]*\bid="manual-ship-form"[^>]*\bnovalidate\b/');
});

it('names the label Reprint Last Label would print, which may be one bought in Scan & Pack', function (): void {
    Livewire::test(ManualShip::class)
        ->assertSee('Reprint Last Label')
        ->assertSeeHtml('title="No label has been bought in this session."');

    $package = Package::factory()->shipped()->create();
    $package->shipment->update(['shipment_reference' => 'PACKED-ON-PACK-1']);
    app(SessionLastLabel::class)->remember($package);
    $tracking = $package->activeLabel()->value('tracking_number');

    Livewire::test(ManualShip::class)
        ->assertSee('(PACKED-ON-PACK-1)')
        ->assertSeeHtml('Reprints PACKED-ON-PACK-1, tracking '.$tracking.', the last label bought in this session.');

    // Voided since: the button says so rather than that nothing was bought.
    $package->activeLabel()->update(['voided_at' => now()]);

    Livewire::test(ManualShip::class)
        ->assertDontSee('(PACKED-ON-PACK-1)')
        ->assertSeeHtml('title="The last label bought in this session ('.$tracking.') has been voided."');
});
