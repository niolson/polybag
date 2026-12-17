<?php

use App\Enums\AuditAction;
use App\Enums\Deliverability;
use App\Enums\ShipmentStatus;
use App\Filament\Widgets\ExceptionsWidget;
use App\Models\AuditLog;
use App\Models\Shipment;
use App\Models\User;
use App\Services\SettingsService;
use App\Services\ShipmentHoldService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

beforeEach(function (): void {
    $this->holds = app(ShipmentHoldService::class);
    $this->manager = User::factory()->manager()->create();
});

function holdAudits(Shipment $shipment, AuditAction $action): Collection
{
    return AuditLog::query()
        ->where('action', $action)
        ->where('auditable_id', $shipment->id)
        ->get();
}

it('places a hold on an open Shipment with its reason, and audits who placed it', function (): void {
    $shipment = Shipment::factory()->create();

    expect($this->holds->hold($shipment, '  Customer called to change the size  ', $this->manager))->toBeTrue()
        ->and($shipment->isOnHold())->toBeTrue()
        ->and($shipment->fresh()->on_hold)->toBeTrue()
        ->and($shipment->fresh()->hold_reason)->toBe('Customer called to change the size');

    $audit = holdAudits($shipment, AuditAction::ShipmentHeld)->sole();

    expect($audit->user_id)->toBe($this->manager->id)
        ->and($audit->old_values)->toBe(['on_hold' => false, 'hold_reason' => null])
        ->and($audit->new_values)->toBe(['on_hold' => true, 'hold_reason' => 'Customer called to change the size']);
});

it('requires a reason and cuts a long one to fit', function (): void {
    $shipment = Shipment::factory()->create();

    expect(fn () => $this->holds->hold($shipment, '   ', $this->manager))->toThrow(InvalidArgumentException::class);

    $this->holds->hold($shipment, str_repeat('a', 400), $this->manager);

    expect(mb_strlen($shipment->fresh()->hold_reason))->toBe(ShipmentHoldService::MAX_REASON_LENGTH);
});

it('does nothing to a closed Shipment', function (ShipmentStatus $status): void {
    $shipment = Shipment::factory()->create(['status' => $status]);

    expect($this->holds->hold($shipment, 'Wait', $this->manager))->toBeFalse()
        ->and($shipment->fresh()->on_hold)->toBeFalse()
        ->and(holdAudits($shipment, AuditAction::ShipmentHeld))->toBeEmpty();
})->with([ShipmentStatus::Shipped, ShipmentStatus::Cancelled]);

it('never lets an automatic hold replace the hold already in place', function (): void {
    $shipment = Shipment::factory()->held('Customer service: wait for call')->create();

    expect($this->holds->hold($shipment, 'Address: secondary number missing'))->toBeFalse()
        ->and($shipment->fresh()->hold_reason)->toBe('Customer service: wait for call')
        ->and(holdAudits($shipment, AuditAction::ShipmentHeld))->toBeEmpty();
});

it('lets a person update the reason of a hold, recording the previous one', function (): void {
    $shipment = Shipment::factory()->held('First reason')->create();

    expect($this->holds->hold($shipment, 'Second reason', $this->manager))->toBeTrue()
        ->and($shipment->fresh()->hold_reason)->toBe('Second reason');

    $audit = holdAudits($shipment, AuditAction::ShipmentHeld)->sole();

    expect($audit->old_values['hold_reason'])->toBe('First reason')
        ->and($audit->new_values['hold_reason'])->toBe('Second reason');

    // The same reason again changes nothing and records nothing.
    expect($this->holds->hold($shipment, 'Second reason', $this->manager))->toBeFalse()
        ->and(holdAudits($shipment, AuditAction::ShipmentHeld))->toHaveCount(1);
});

it('records an automatic hold as the System even inside a signed-in request', function (): void {
    $this->actingAs($this->manager);
    $shipment = Shipment::factory()->create();

    $this->holds->hold($shipment, 'Address: not deliverable');

    expect(holdAudits($shipment, AuditAction::ShipmentHeld)->sole()->user_id)->toBeNull();
});

it('releases a hold, leaving awaiting_validation alone, and audits the release', function (): void {
    $shipment = Shipment::factory()->held('Wait for CS')->awaitingValidation()->create([
        'deliverability' => Deliverability::Partial,
    ]);

    expect($this->holds->release($shipment, $this->manager, 'Customer confirmed'))->toBeTrue();

    $shipment->refresh();

    expect($shipment->on_hold)->toBeFalse()
        ->and($shipment->hold_reason)->toBeNull()
        ->and($shipment->awaiting_validation)->toBeTrue();

    $audit = holdAudits($shipment, AuditAction::ShipmentHoldReleased)->sole();

    expect($audit->user_id)->toBe($this->manager->id)
        ->and($audit->old_values)->toBe(['on_hold' => true, 'hold_reason' => 'Wait for CS'])
        ->and($audit->metadata)->toBe(['note' => 'Customer confirmed', 'deliverability' => 'partial']);
});

it('lets a person past the validation gate when the Shipment is not held', function (): void {
    app(SettingsService::class)->set('address_validation_gate_enabled', true);
    $shipment = Shipment::factory()->awaitingValidation()->create();

    expect($shipment->waitsForValidation())->toBeTrue()
        ->and($this->holds->release($shipment, $this->manager))->toBeTrue()
        ->and($shipment->fresh()->awaiting_validation)->toBeFalse()
        ->and($shipment->fresh()->on_hold)->toBeFalse();

    $audit = holdAudits($shipment, AuditAction::ShipmentHoldReleased)->sole();

    expect($audit->metadata['cleared_validation_gate'])->toBeTrue()
        ->and($audit->metadata['deliverability'])->toBe('not_checked');
});

it('releases nothing when there is no hold and no gate in force', function (): void {
    // The gate is off, so an unanswered address keeps nothing off the floor.
    $gateOff = Shipment::factory()->awaitingValidation()->create();
    $plain = Shipment::factory()->create();
    $closed = Shipment::factory()->held()->cancelled()->create();

    expect($this->holds->release($gateOff, $this->manager))->toBeFalse()
        ->and($gateOff->fresh()->awaiting_validation)->toBeTrue()
        ->and($this->holds->release($plain, $this->manager))->toBeFalse()
        ->and($this->holds->release($closed, $this->manager))->toBeFalse()
        ->and($closed->fresh()->on_hold)->toBeTrue()
        ->and(AuditLog::query()->where('action', AuditAction::ShipmentHoldReleased)->count())->toBe(0);
});

it('keeps the hold through closing and restores it on reopening', function (): void {
    $shipment = Shipment::factory()->held('Wait for CS')->create();

    $shipment->update(['status' => ShipmentStatus::Cancelled]);
    $shipment->update(['status' => ShipmentStatus::Open]);

    expect($shipment->fresh()->on_hold)->toBeTrue()
        ->and($shipment->fresh()->hold_reason)->toBe('Wait for CS');
});

it('keeps held Shipments off the floor, and waiting ones only while the gate is on', function (): void {
    $ready = Shipment::factory()->create();
    Shipment::factory()->held()->create();
    $waiting = Shipment::factory()->awaitingValidation()->create();

    expect(Shipment::query()->readyForFloor()->pluck('id')->sort()->values()->all())->toBe([$ready->id, $waiting->id])
        ->and($waiting->waitsForValidation())->toBeFalse();

    app(SettingsService::class)->set('address_validation_gate_enabled', true);

    expect(Shipment::query()->readyForFloor()->pluck('id')->all())->toBe([$ready->id])
        ->and($waiting->waitsForValidation())->toBeTrue();
});

it('places a hold only where none is in place, and updates a reason only where one is', function (): void {
    $held = Shipment::factory()->held('Original')->create();
    $plain = Shipment::factory()->create();

    expect($this->holds->placeHold($held, 'Replacement', $this->manager))->toBeFalse()
        ->and($held->fresh()->hold_reason)->toBe('Original')
        ->and($this->holds->updateHoldReason($plain, 'Replacement', $this->manager))->toBeFalse()
        ->and($plain->fresh()->on_hold)->toBeFalse();
});

it('never lets releasing a hold also release the validation gate', function (): void {
    app(SettingsService::class)->set('address_validation_gate_enabled', true);
    $shipment = Shipment::factory()->held()->awaitingValidation()->create();
    $stale = Shipment::query()->findOrFail($shipment->id);

    // Someone else releases the hold first.
    expect($this->holds->releaseHold($shipment, $this->manager))->toBeTrue()
        ->and($this->holds->releaseHold($stale, $this->manager))->toBeFalse()
        ->and($shipment->fresh()->awaiting_validation)->toBeTrue();
});

it('releases the validation gate only on a Shipment that is not held', function (): void {
    app(SettingsService::class)->set('address_validation_gate_enabled', true);
    $shipment = Shipment::factory()->held()->awaitingValidation()->create();

    expect($this->holds->releaseValidationGate($shipment, $this->manager))->toBeFalse()
        ->and($shipment->fresh()->awaiting_validation)->toBeTrue()
        ->and($shipment->fresh()->on_hold)->toBeTrue();
});

it('clears the Dashboard exceptions count when a hold changes', function (): void {
    $shipment = Shipment::factory()->create();
    Cache::put(ExceptionsWidget::CACHE_KEY, ['stale' => true], 300);

    $this->holds->hold($shipment, 'Wait', $this->manager);

    expect(Cache::has(ExceptionsWidget::CACHE_KEY))->toBeFalse();
});
