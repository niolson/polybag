<?php

namespace App\Services;

use App\Enums\AuditAction;
use App\Enums\ShipmentStatus;
use App\Listeners\InvalidateDashboardCache;
use App\Models\AuditLog;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

/**
 * Places, updates and releases a Shipment's one hold (`shipment-holds/01`).
 *
 * A Shipment is held or not: one hold, one reason, whoever placed it. Only an
 * open Shipment is held or released here; closing keeps the hold fields so
 * reopening restores the hold. An automatic hold (no user) never replaces an
 * existing hold, and only a person releases one. Each change is one
 * conditional update, so racing calls cannot both apply, and is audited only
 * when it changed a row. `hold()` and `release()` decide what to do from the
 * stored state; callers acting on what a person saw use the narrower methods.
 */
class ShipmentHoldService
{
    public const MAX_REASON_LENGTH = 255;

    /**
     * Put the Shipment on hold, or, for a person, replace the reason of the
     * hold it is already on (**Update Hold**). Returns whether anything changed.
     *
     * A caller acting on what a person saw should call {@see placeHold()} or
     * {@see updateHoldReason()} instead, so a change made meanwhile by someone
     * else is not overwritten.
     *
     * @throws InvalidArgumentException when the reason is blank
     */
    public function hold(Shipment $shipment, string $reason, ?User $by = null): bool
    {
        if ($this->placeHold($shipment, $reason, $by)) {
            return true;
        }

        // An automatic hold never overwrites the hold already in place.
        return $by !== null && $this->updateHoldReason($shipment, $reason, $by);
    }

    /**
     * Put an open Shipment that is not held on hold. Never touches a hold
     * already in place. Returns whether it placed one.
     *
     * @throws InvalidArgumentException when the reason is blank
     */
    public function placeHold(Shipment $shipment, string $reason, ?User $by = null): bool
    {
        $reason = self::normalizeReason($reason);

        $placed = $this->openShipment($shipment)
            ->where('on_hold', false)
            ->update(['on_hold' => true, 'hold_reason' => $reason]);

        if ($placed !== 1) {
            return false;
        }

        $this->sync($shipment, ['on_hold' => true, 'hold_reason' => $reason]);

        $this->audit(AuditAction::ShipmentHeld, $shipment, $by,
            old: ['on_hold' => false, 'hold_reason' => null],
            new: ['on_hold' => true, 'hold_reason' => $reason],
        );

        return true;
    }

    /**
     * A person replaces the reason of the hold an open Shipment is on. Never
     * places a hold. Returns whether the reason changed.
     *
     * @throws InvalidArgumentException when the reason is blank
     */
    public function updateHoldReason(Shipment $shipment, string $reason, User $by): bool
    {
        $reason = self::normalizeReason($reason);
        $current = $this->current($shipment);

        if ($current === null
            || $current->status !== ShipmentStatus::Open
            || ! $current->isOnHold()
            || $current->hold_reason === $reason) {
            return false;
        }

        $updated = $this->heldWithReason($shipment, $current->hold_reason)
            ->update(['hold_reason' => $reason]);

        if ($updated !== 1) {
            return false;
        }

        $this->sync($shipment, ['on_hold' => true, 'hold_reason' => $reason]);

        $this->audit(AuditAction::ShipmentHeld, $shipment, $by,
            old: ['on_hold' => true, 'hold_reason' => $current->hold_reason],
            new: ['on_hold' => true, 'hold_reason' => $reason],
        );

        return true;
    }

    /**
     * Release the Shipment's hold, or, when it is not held but waits on address
     * validation behind the gate, let it past the gate. Returns whether
     * anything changed.
     *
     * A caller acting on what a person saw should call {@see releaseHold()} or
     * {@see releaseValidationGate()} instead: releasing a hold someone else
     * already released must not let the Shipment past the gate as well.
     */
    public function release(Shipment $shipment, ?User $by = null, ?string $note = null): bool
    {
        return $this->releaseHold($shipment, $by, $note)
            || $this->releaseValidationGate($shipment, $by, $note);
    }

    /**
     * Release the hold an open Shipment is on, leaving `awaiting_validation`
     * as it is. Never lets it past the validation gate. Returns whether it
     * released a hold.
     */
    public function releaseHold(Shipment $shipment, ?User $by = null, ?string $note = null): bool
    {
        $current = $this->current($shipment);

        if ($current === null || $current->status !== ShipmentStatus::Open || ! $current->isOnHold()) {
            return false;
        }

        $released = $this->heldWithReason($shipment, $current->hold_reason)
            ->update(['on_hold' => false, 'hold_reason' => null]);

        if ($released !== 1) {
            return false;
        }

        $this->sync($shipment, ['on_hold' => false, 'hold_reason' => null]);

        $this->audit(AuditAction::ShipmentHoldReleased, $shipment, $by,
            old: ['on_hold' => true, 'hold_reason' => $current->hold_reason],
            new: ['on_hold' => false, 'hold_reason' => null],
            metadata: [
                'note' => self::normalizeNote($note),
                'deliverability' => $current->deliverability->value,
            ],
        );

        return true;
    }

    /**
     * Let an open Shipment that is not held past the address validation gate.
     * Accepting the address this way means a validation answer that arrives
     * later places no hold (`shipment-holds/04`). Returns whether it did.
     */
    public function releaseValidationGate(Shipment $shipment, ?User $by = null, ?string $note = null): bool
    {
        $current = $this->current($shipment);

        if ($current === null
            || $current->status !== ShipmentStatus::Open
            || $current->isOnHold()
            || ! $current->waitsForValidation()) {
            return false;
        }

        $cleared = $this->openShipment($shipment)
            ->where('on_hold', false)
            ->where('awaiting_validation', true)
            ->update(['awaiting_validation' => false]);

        if ($cleared !== 1) {
            return false;
        }

        $this->sync($shipment, ['awaiting_validation' => false]);

        $this->audit(AuditAction::ShipmentHoldReleased, $shipment, $by,
            old: ['awaiting_validation' => true],
            new: ['awaiting_validation' => false],
            metadata: [
                'cleared_validation_gate' => true,
                'note' => self::normalizeNote($note),
                'deliverability' => $current->deliverability->value,
            ],
        );

        return true;
    }

    /**
     * A reason fit to store: trimmed, never blank, and cut to the column.
     *
     * @throws InvalidArgumentException when the reason is blank
     */
    public static function normalizeReason(string $reason): string
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException('A hold needs a reason.');
        }

        return mb_strlen($reason) > self::MAX_REASON_LENGTH
            ? rtrim(mb_substr($reason, 0, self::MAX_REASON_LENGTH - 1)).'…'
            : $reason;
    }

    /**
     * @return Builder<Shipment>
     */
    private function openShipment(Shipment $shipment): Builder
    {
        return Shipment::query()
            ->whereKey($shipment->getKey())
            ->where('status', ShipmentStatus::Open);
    }

    /**
     * The open Shipment, still held for the reason last read: a hold changed
     * or released meanwhile matches nothing.
     *
     * @return Builder<Shipment>
     */
    private function heldWithReason(Shipment $shipment, ?string $reason): Builder
    {
        return $this->openShipment($shipment)
            ->where('on_hold', true)
            ->where(fn (Builder $query): Builder => $reason === null
                ? $query->whereNull('hold_reason')
                : $query->where('hold_reason', $reason));
    }

    private static function normalizeNote(?string $note): ?string
    {
        return filled($note) ? trim($note) : null;
    }

    /**
     * The Shipment's hold state as stored now, not as the caller last read it.
     */
    private function current(Shipment $shipment): ?Shipment
    {
        return Shipment::query()
            ->whereKey($shipment->getKey())
            ->first(['id', 'status', 'on_hold', 'hold_reason', 'awaiting_validation', 'deliverability']);
    }

    /**
     * Bring the caller's model in line with what was written.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function sync(Shipment $shipment, array $attributes): void
    {
        $shipment->forceFill($attributes);
        $shipment->syncOriginalAttributes(array_keys($attributes));
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  array<string, mixed>  $metadata
     */
    private function audit(AuditAction $action, Shipment $shipment, ?User $by, array $old, array $new, array $metadata = []): void
    {
        AuditLog::record(
            $action,
            $shipment,
            $old,
            $new,
            array_filter($metadata, fn (mixed $value): bool => $value !== null),
            userId: $by?->id,
            system: $by === null,
        );

        // The Dashboard's On Hold card should not show a count from before.
        InvalidateDashboardCache::invalidateExceptions();
    }
}
