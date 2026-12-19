<?php

use App\Console\Commands\ValidateShipmentsCommand;
use App\Contracts\AddressValidationPlan;
use App\Contracts\DataSourceInterface;
use App\Enums\AddressAutoHoldPolicy;
use App\Enums\AuditAction;
use App\Enums\Deliverability;
use App\Enums\Role;
use App\Enums\ValidationTrigger;
use App\Filament\Pages\Settings;
use App\Filament\Resources\ShipmentResource\Pages\EditShipment;
use App\Jobs\ValidateImportedShipmentsJob;
use App\Models\AuditLog;
use App\Models\DataSource;
use App\Models\Shipment;
use App\Models\User;
use App\Services\SettingsService;
use App\Services\ShipmentHoldService;
use App\Services\ShipmentImport\ShipmentImportService;
use App\Services\Validation\ScheduledAddressValidation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\FixedValidationPlan;
use Tests\Support\ScriptedAddressValidator;

/**
 * `shipment-holds/04`: the validation gate, the once-per-address automatic
 * hold, the import's own validation, and Release hold after saving.
 */
beforeEach(function (): void {
    $this->dataSource = DataSource::factory()->create();
    $this->validator = new ScriptedAddressValidator(Deliverability::No, 'Address not found');
    app()->instance(AddressValidationPlan::class, new FixedValidationPlan([$this->validator]));
});

/**
 * @param  list<array<string, mixed>>  $rows
 */
function gateImportSource(array $rows): DataSourceInterface
{
    return new class(collect($rows)) implements DataSourceInterface
    {
        public function __construct(private Collection $rows) {}

        public function fetchShipments(): Collection
        {
            return $this->rows;
        }

        public function fetchShipmentItems(string $sourceRecordId): Collection
        {
            return collect();
        }

        public function validateConfiguration(): void {}

        public function getFieldMapping(): array
        {
            return [];
        }

        public function markExported(string $sourceRecordId): bool
        {
            return false;
        }
    };
}

/**
 * @return array<string, mixed>
 */
function gateImportRow(string $reference, string $address1 = '123 Main St'): array
{
    return [
        'shipment_reference' => $reference,
        'first_name' => 'Pat',
        'last_name' => 'Example',
        'address1' => $address1,
        'city' => 'Seattle',
        'state_or_province' => 'WA',
        'postal_code' => '98101',
        'country' => 'US',
    ];
}

function runGateImport(DataSource $dataSource, array $rows): void
{
    ShipmentImportService::forSource(gateImportSource($rows), $dataSource)->import();
}

function enableValidationGate(): void
{
    app(SettingsService::class)->set('address_validation_gate_enabled', true);
}

function setAutoHoldPolicy(AddressAutoHoldPolicy $policy): void
{
    app(SettingsService::class)->set('address_validation_auto_hold', $policy->value);
}

// Settings

it('defaults to the gate off and holding addresses that are not deliverable', function (): void {
    $settings = app(SettingsService::class);

    expect($settings->addressValidationGateEnabled())->toBeFalse()
        ->and($settings->addressAutoHoldPolicy())->toBe(AddressAutoHoldPolicy::NotDeliverable);
});

it('saves the gate and auto-hold settings from the Settings page', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Admin]));

    Livewire::test(Settings::class)
        ->fillForm([
            'address_validation_gate_enabled' => true,
            'address_validation_auto_hold' => AddressAutoHoldPolicy::NeedsReview->value,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $settings = app(SettingsService::class);
    $settings->clearCache();

    expect($settings->addressValidationGateEnabled())->toBeTrue()
        ->and($settings->addressAutoHoldPolicy())->toBe(AddressAutoHoldPolicy::NeedsReview);
});

// Imports mark new addresses and validate them at once

it('marks a new address as awaiting validation with the gate off, and still lets it reach the floor', function (): void {
    Queue::fake();

    runGateImport($this->dataSource, [gateImportRow('ORD-1')]);

    $shipment = Shipment::where('shipment_reference', 'ORD-1')->sole();

    expect($shipment->awaiting_validation)->toBeTrue()
        ->and(Shipment::readyForFloor()->whereKey($shipment->id)->exists())->toBeTrue();

    enableValidationGate();

    expect(Shipment::readyForFloor()->whereKey($shipment->id)->exists())->toBeFalse();
});

it('queues validation for an import in small chunks', function (): void {
    Queue::fake();

    runGateImport($this->dataSource, array_map(fn (int $n): array => gateImportRow("ORD-{$n}"), range(1, 12)));

    Queue::assertPushed(ValidateImportedShipmentsJob::class, 2);
    Queue::assertPushed(ValidateImportedShipmentsJob::class, fn (ValidateImportedShipmentsJob $job): bool => count($job->shipmentIds) === ValidateImportedShipmentsJob::CHUNK_SIZE);
    Queue::assertPushed(ValidateImportedShipmentsJob::class, fn (ValidateImportedShipmentsJob $job): bool => count($job->shipmentIds) === 2);
});

it('never marks an address no validator may check', function (): void {
    Queue::fake();
    app()->instance(AddressValidationPlan::class, new FixedValidationPlan([]));

    runGateImport($this->dataSource, [gateImportRow('ORD-1')]);

    expect(Shipment::where('shipment_reference', 'ORD-1')->sole()->awaiting_validation)->toBeFalse();
    Queue::assertNothingPushed();
});

it('marks a re-imported changed address, but not an unchanged one or one that used its attempts', function (): void {
    Queue::fake();
    runGateImport($this->dataSource, [gateImportRow('ORD-1'), gateImportRow('ORD-2'), gateImportRow('ORD-3')]);
    Shipment::query()->update(['awaiting_validation' => false]);
    Shipment::where('shipment_reference', 'ORD-3')->update(['validation_attempts' => ValidateShipmentsCommand::MAX_SCHEDULED_ATTEMPTS]);

    runGateImport($this->dataSource, [
        gateImportRow('ORD-1', '500 Pine St'),
        gateImportRow('ORD-2'),
        gateImportRow('ORD-3', '500 Pine St'),
    ]);

    $awaiting = Shipment::pluck('awaiting_validation', 'shipment_reference');

    expect($awaiting['ORD-1'])->toBeTrue()
        ->and($awaiting['ORD-2'])->toBeFalse()
        ->and($awaiting['ORD-3'])->toBeFalse();
});

it('holds an imported address validation rejects, at once', function (): void {
    runGateImport($this->dataSource, [gateImportRow('ORD-1')]);

    $shipment = Shipment::where('shipment_reference', 'ORD-1')->sole();

    expect($shipment->awaiting_validation)->toBeFalse()
        ->and($shipment->on_hold)->toBeTrue()
        ->and($shipment->hold_reason)->toBe('Address: Address not found')
        ->and($shipment->validation_attempts)->toBe(1)
        ->and($this->validator->calls)->toBe(1);
});

it('marks and validates a Database source\'s integer record IDs', function (): void {
    runGateImport($this->dataSource, [[...gateImportRow('ORD-1'), 'source_record_id' => 1001]]);

    $shipment = Shipment::where('shipment_reference', 'ORD-1')->sole();

    expect($shipment->source_record_id)->toBe('1001')
        ->and($shipment->on_hold)->toBeTrue()
        ->and($this->validator->calls)->toBe(1);
});

it('recognizes an integer record ID it already imported', function (): void {
    $this->dataSource->update(['settings' => [...($this->dataSource->settings ?? []), 'on_existing' => 'update']]);

    runGateImport($this->dataSource, [[...gateImportRow('ORD-1'), 'source_record_id' => 1001]]);
    runGateImport($this->dataSource, [[...gateImportRow('ORD-1'), 'source_record_id' => 1001]]);

    $shipment = Shipment::where('shipment_reference', 'ORD-1')->sole();

    expect(AuditLog::where('auditable_id', $shipment->id)->where('action', AuditAction::ShipmentImported)->count())->toBe(1)
        ->and(AuditLog::where('auditable_id', $shipment->id)->where('action', AuditAction::ShipmentUpdated)->count())->toBe(1);
});

it('never marks a withheld Demo address', function (): void {
    Queue::fake();
    $this->app['env'] = 'demo';

    runGateImport($this->dataSource, [gateImportRow('ORD-1', Shipment::WITHHELD_ADDRESS_LINE)]);

    expect(Shipment::where('shipment_reference', 'ORD-1')->sole()->awaiting_validation)->toBeFalse();
    Queue::assertNothingPushed();
});

it('does not validate an imported address again on the schedule once the import answered it', function (): void {
    $this->validator->deliverability = Deliverability::Yes;
    runGateImport($this->dataSource, [gateImportRow('ORD-1')]);

    $this->artisan('shipments:validate')->assertSuccessful();

    expect($this->validator->calls)->toBe(1);
});

// The scheduled path the import job and the cron share

it('skips a Shipment another worker is validating', function (): void {
    $shipment = Shipment::factory()->awaitingValidation()->create();
    $lock = Cache::lock("address-validation:shipment:{$shipment->id}", 60);
    $lock->get();

    (new ValidateImportedShipmentsJob([$shipment->id]))->handle(app(ScheduledAddressValidation::class));

    $lock->release();

    expect($this->validator->calls)->toBe(0)
        ->and($shipment->fresh()->awaiting_validation)->toBeTrue();
});

it('skips a Shipment already answered or out of attempts', function (array $attributes): void {
    $shipment = Shipment::factory()->awaitingValidation()->create($attributes);

    (new ValidateImportedShipmentsJob([$shipment->id]))->handle(app(ScheduledAddressValidation::class));

    expect($this->validator->calls)->toBe(0);
})->with([
    'answered' => [['validation_attempted_at' => now()]],
    'out of attempts' => [['validation_attempts' => ValidateShipmentsCommand::MAX_SCHEDULED_ATTEMPTS]],
    'shipped' => [['status' => 'shipped']],
]);

it('skips a Shipment deleted before its turn', function (): void {
    $shipment = Shipment::factory()->awaitingValidation()->create();
    $shipment->delete();

    expect(app(ScheduledAddressValidation::class)->validate($shipment))->toBeNull()
        ->and($this->validator->calls)->toBe(0);
});

it('lets past the gate, with no hold, a waiting Shipment the schedule will not validate', function (): void {
    $capped = Shipment::factory()->awaitingValidation()->create(['validation_attempts' => ValidateShipmentsCommand::MAX_SCHEDULED_ATTEMPTS]);

    $this->artisan('shipments:validate')->assertSuccessful();

    $fresh = $capped->fresh();
    expect($fresh->awaiting_validation)->toBeFalse()
        ->and($fresh->on_hold)->toBeFalse();

    $noValidator = Shipment::factory()->awaitingValidation()->create();
    app()->instance(AddressValidationPlan::class, new FixedValidationPlan([]));

    $this->artisan('shipments:validate')->assertSuccessful();

    $fresh = $noValidator->fresh();
    expect($fresh->awaiting_validation)->toBeFalse()
        ->and($fresh->on_hold)->toBeFalse();
});

// The auto-hold rule

it('holds an answer the policy names, once', function (AddressAutoHoldPolicy $policy, Deliverability $deliverability, bool $held): void {
    setAutoHoldPolicy($policy);
    $this->validator->deliverability = $deliverability;
    $shipment = Shipment::factory()->awaitingValidation()->create();

    $shipment->validateAddress(ValidationTrigger::Manual);

    $fresh = $shipment->fresh();
    expect($fresh->awaiting_validation)->toBeFalse()
        ->and($fresh->on_hold)->toBe($held);
})->with([
    'off, not deliverable' => [AddressAutoHoldPolicy::Off, Deliverability::No, false],
    'not deliverable, not deliverable' => [AddressAutoHoldPolicy::NotDeliverable, Deliverability::No, true],
    'not deliverable, partly verified' => [AddressAutoHoldPolicy::NotDeliverable, Deliverability::Partial, false],
    'needs review, partly verified' => [AddressAutoHoldPolicy::NeedsReview, Deliverability::Partial, true],
    'needs review, deliverable' => [AddressAutoHoldPolicy::NeedsReview, Deliverability::Yes, false],
]);

it('holds an address no validator could settle when the policy is needs review', function (): void {
    setAutoHoldPolicy(AddressAutoHoldPolicy::NeedsReview);
    $this->validator->outcome = ScriptedAddressValidator::INCONCLUSIVE;
    $this->validator->message = null;
    $shipment = Shipment::factory()->awaitingValidation()->create();

    $shipment->validateAddress(ValidationTrigger::Scheduled);

    $fresh = $shipment->fresh();
    expect($fresh->deliverability)->toBe(Deliverability::Unverified)
        ->and($fresh->on_hold)->toBeTrue()
        ->and($fresh->hold_reason)->toBe("Address: Couldn't verify");
});

it('names the deliverability when the validation message is blank', function (): void {
    $this->validator->message = '   ';
    $shipment = Shipment::factory()->awaitingValidation()->create();

    $shipment->validateAddress(ValidationTrigger::Scheduled);

    expect($shipment->fresh()->hold_reason)->toBe('Address: Not deliverable');
});

it('places no hold for an address that was not waiting on validation', function (): void {
    $shipment = Shipment::factory()->create();

    $shipment->validateAddress(ValidationTrigger::Manual);

    expect($shipment->fresh()->on_hold)->toBeFalse();
});

it('places no hold when a Manager lets the Shipment past the gate while the validator is asked', function (): void {
    $this->validator->during = function (Shipment $shipment): void {
        Shipment::whereKey($shipment->id)->update(['awaiting_validation' => false]);
    };
    $shipment = Shipment::factory()->awaitingValidation()->create();

    $shipment->validateAddress(ValidationTrigger::Scheduled);

    $fresh = $shipment->fresh();
    expect($fresh->deliverability)->toBe(Deliverability::No)
        ->and($fresh->on_hold)->toBeFalse();
});

it('places no hold on a closed Shipment, but stops it waiting', function (): void {
    $shipment = Shipment::factory()->awaitingValidation()->cancelled()->create();

    $shipment->validateAddress(ValidationTrigger::Manual);

    $fresh = $shipment->fresh();
    expect($fresh->awaiting_validation)->toBeFalse()
        ->and($fresh->on_hold)->toBeFalse();
});

it('never replaces a hold already in place', function (): void {
    $shipment = Shipment::factory()->awaitingValidation()->held('Customer asked us to wait')->create();

    $shipment->validateAddress(ValidationTrigger::Scheduled);

    $fresh = $shipment->fresh();
    expect($fresh->on_hold)->toBeTrue()
        ->and($fresh->hold_reason)->toBe('Customer asked us to wait')
        ->and($fresh->awaiting_validation)->toBeFalse();
});

it('never releases a hold, even when validation confirms the address', function (): void {
    $this->validator->deliverability = Deliverability::Yes;
    $shipment = Shipment::factory()->awaitingValidation()->held('Address: Address not found')->create();

    $shipment->validateAddress(ValidationTrigger::Manual);

    expect($shipment->fresh()->on_hold)->toBeTrue();
});

it('does not hold an address again once a person released it', function (): void {
    $shipment = Shipment::factory()->awaitingValidation()->create();
    $shipment->validateAddress(ValidationTrigger::Scheduled);
    app(ShipmentHoldService::class)->releaseHold($shipment->fresh(), User::factory()->create(['role' => Role::Manager]));

    $shipment->fresh()->validateAddress(ValidationTrigger::Manual);

    expect($shipment->fresh()->on_hold)->toBeFalse();
});

it('keeps waiting while validators are unavailable', function (): void {
    $this->validator->outcome = ScriptedAddressValidator::UNAVAILABLE;
    $shipment = Shipment::factory()->awaitingValidation()->create();

    $shipment->validateAddress(ValidationTrigger::Scheduled);

    $fresh = $shipment->fresh();
    expect($fresh->awaiting_validation)->toBeTrue()
        ->and($fresh->on_hold)->toBeFalse();
});

it('keeps waiting when a validator chain is left incomplete', function (): void {
    app()->instance(AddressValidationPlan::class, new FixedValidationPlan([
        new ScriptedAddressValidator(outcome: ScriptedAddressValidator::INCONCLUSIVE),
        new ScriptedAddressValidator(outcome: ScriptedAddressValidator::UNAVAILABLE),
    ]));
    $shipment = Shipment::factory()->awaitingValidation()->create();

    $shipment->validateAddress(ValidationTrigger::Scheduled);

    $fresh = $shipment->fresh();
    expect($fresh->awaiting_validation)->toBeTrue()
        ->and($fresh->on_hold)->toBeFalse();
});

// Release hold after saving

it('releases the hold on saving a changed address, and holds it again when the new address is still bad', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Manager]));
    $shipment = Shipment::factory()->held('Address: Address not found')->create();
    $this->validator->message = 'Secondary number missing';

    Livewire::test(EditShipment::class, ['record' => $shipment->id])
        ->assertFormSet(['release_hold_after_saving' => true])
        ->fillForm(['address1' => '1 Corrected Way'])
        ->call('save')
        ->assertHasNoFormErrors();

    $fresh = $shipment->fresh();
    expect($fresh->on_hold)->toBeTrue()
        ->and($fresh->hold_reason)->toBe('Address: Secondary number missing')
        ->and($fresh->awaiting_validation)->toBeFalse()
        ->and($this->validator->calls)->toBe(1);
});

it('keeps the hold released when the corrected address is good', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Manager]));
    $shipment = Shipment::factory()->held('Address: Address not found')->create();
    $this->validator->deliverability = Deliverability::Yes;

    Livewire::test(EditShipment::class, ['record' => $shipment->id])
        ->fillForm(['address1' => '1 Corrected Way'])
        ->call('save')
        ->assertHasNoFormErrors();

    $fresh = $shipment->fresh();
    expect($fresh->on_hold)->toBeFalse()
        ->and($fresh->deliverability)->toBe(Deliverability::Yes);
});

it('keeps the hold when Release hold after saving is unticked', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Manager]));
    $shipment = Shipment::factory()->held('Customer asked us to wait')->create();
    $this->validator->deliverability = Deliverability::Yes;

    Livewire::test(EditShipment::class, ['record' => $shipment->id])
        ->fillForm(['address1' => '1 Corrected Way', 'release_hold_after_saving' => false])
        ->call('save')
        ->assertHasNoFormErrors();

    $fresh = $shipment->fresh();
    expect($fresh->on_hold)->toBeTrue()
        ->and($fresh->hold_reason)->toBe('Customer asked us to wait');
});

it('neither releases nor validates when the save does not change the address', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Manager]));
    $shipment = Shipment::factory()->held('Customer asked us to wait')->create();

    Livewire::test(EditShipment::class, ['record' => $shipment->id])
        ->fillForm(['phone' => '(512) 555-0100', 'release_hold_after_saving' => true])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($shipment->fresh()->on_hold)->toBeTrue()
        ->and($this->validator->calls)->toBe(0);
});

it('still holds a bad new address when someone else released the hold before the save', function (): void {
    // With the gate on, `release()` would fall through to letting the new
    // address past the gate, and the answer would place no hold.
    enableValidationGate();
    $manager = User::factory()->create(['role' => Role::Manager]);
    $this->actingAs($manager);
    $shipment = Shipment::factory()->held('Address: Address not found')->create();

    $this->validator->message = 'Secondary number missing';

    // Released by someone else after the form was read, before the hold is.
    $releasedMeanwhile = false;
    Shipment::saved(function (Shipment $saved) use ($manager, &$releasedMeanwhile): void {
        if (! $releasedMeanwhile) {
            $releasedMeanwhile = app(ShipmentHoldService::class)->releaseHold($saved->fresh(), $manager);
        }
    });

    Livewire::test(EditShipment::class, ['record' => $shipment->id])
        ->fillForm(['address1' => '1 Corrected Way'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($releasedMeanwhile)->toBeTrue();

    $fresh = $shipment->fresh();
    expect($fresh->on_hold)->toBeTrue()
        ->and($fresh->hold_reason)->toBe('Address: Secondary number missing')
        ->and($fresh->awaiting_validation)->toBeFalse();
});

it('holds a still-bad new address on a Shipment out of scheduled attempts', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Manager]));
    $shipment = Shipment::factory()->held('Address: Address not found')->create(['validation_attempts' => ValidateShipmentsCommand::MAX_SCHEDULED_ATTEMPTS]);
    $this->validator->message = 'Secondary number missing';

    Livewire::test(EditShipment::class, ['record' => $shipment->id])
        ->fillForm(['address1' => '1 Corrected Way'])
        ->call('save')
        ->assertHasNoFormErrors();

    $fresh = $shipment->fresh();
    expect($fresh->on_hold)->toBeTrue()
        ->and($fresh->hold_reason)->toBe('Address: Secondary number missing')
        ->and($fresh->awaiting_validation)->toBeFalse();
});

it('warns when validation cannot be reached after an address edit, and keeps the Shipment waiting', function (): void {
    enableValidationGate();
    $this->actingAs(User::factory()->create(['role' => Role::Manager]));
    $shipment = Shipment::factory()->held('Address: Address not found')->create();
    $this->validator->outcome = ScriptedAddressValidator::UNAVAILABLE;

    Livewire::test(EditShipment::class, ['record' => $shipment->id])
        ->fillForm(['address1' => '1 Corrected Way'])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified('Address saved, but not validated');

    $fresh = $shipment->fresh();
    expect($fresh->on_hold)->toBeFalse()
        ->and($fresh->awaiting_validation)->toBeTrue()
        ->and(Shipment::readyForFloor()->whereKey($shipment->id)->exists())->toBeFalse();
});

it('stops a Shipment out of attempts waiting when validation cannot be reached after an edit', function (): void {
    enableValidationGate();
    $this->actingAs(User::factory()->create(['role' => Role::Manager]));
    $shipment = Shipment::factory()->create(['validation_attempts' => ValidateShipmentsCommand::MAX_SCHEDULED_ATTEMPTS]);
    $this->validator->outcome = ScriptedAddressValidator::UNAVAILABLE;

    Livewire::test(EditShipment::class, ['record' => $shipment->id])
        ->fillForm(['address1' => '1 Corrected Way'])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified('Address saved, but not validated');

    expect($shipment->fresh()->awaiting_validation)->toBeFalse();
});

it('does not warn after an edit to an address no validator may check', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Manager]));
    app()->instance(AddressValidationPlan::class, new FixedValidationPlan([]));
    $shipment = Shipment::factory()->create();

    Livewire::test(EditShipment::class, ['record' => $shipment->id])
        ->fillForm(['address1' => '1 Corrected Way'])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotNotified('Address saved, but not validated');

    expect($shipment->fresh()->awaiting_validation)->toBeFalse();
});
