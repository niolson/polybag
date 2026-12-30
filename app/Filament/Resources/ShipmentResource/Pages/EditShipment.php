<?php

namespace App\Filament\Resources\ShipmentResource\Pages;

use App\Contracts\AddressValidationPlan;
use App\Enums\AddressValidationOutcome;
use App\Enums\AuditAction;
use App\Enums\PackageStatus;
use App\Enums\ShipmentStatus;
use App\Enums\ShipmentStatusOrigin;
use App\Enums\ValidationTrigger;
use App\Filament\Resources\ShipmentResource;
use App\Models\AuditLog;
use App\Models\Package;
use App\Models\Shipment;
use App\Services\Audit\ShipmentAuditDiff;
use App\Services\PostageSources\OfferStore;
use App\Services\ShipmentHoldService;
use App\Services\Validation\ScheduledAddressValidation;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use LogicException;
use Throwable;

class EditShipment extends EditRecord
{
    protected static string $resource = ShipmentResource::class;

    /**
     * The tracked fields before this save, for the audit row
     * (`audit-log-coverage/01`).
     *
     * @var array<string, mixed>|null
     */
    private ?array $auditedBeforeSave = null;

    /**
     * The Packages a delete takes with the Shipment, noted once the guards
     * have passed: by `->after()` the cascade has removed them.
     *
     * @var list<int>
     */
    private array $packageIdsDeletedWithShipment = [];

    /** Whether this save changes the address (`shipment-holds/04`). */
    private bool $addressChangedOnSave = false;

    /** Whether **Release hold after saving** was ticked for this save. */
    private bool $releaseHoldAfterSaving = false;

    protected function getHeaderActions(): array
    {
        return [
            Actions\ViewAction::make(),
            Actions\DeleteAction::make()
                ->before(function (Actions\DeleteAction $action): void {
                    if ($this->record->packages()->where('status', PackageStatus::Shipped)->exists()) {
                        Notification::make()
                            ->title('Cannot delete shipment')
                            ->body('This shipment has shipped packages. Void the label first.')
                            ->danger()
                            ->send();

                        $action->cancel();
                    }

                    $offers = app(OfferStore::class);

                    if ($this->shipment()->packages->contains(fn (Package $package): bool => $offers->hasUnresolvedPurchase($package))) {
                        Notification::make()
                            ->title('Cannot delete shipment')
                            ->body('A label purchase for one of this shipment\'s packages has not been accounted for, so a label may exist. Settle it on the package page first.')
                            ->danger()
                            ->send();

                        $action->cancel();
                    }

                    $this->packageIdsDeletedWithShipment = array_map(intval(...), $this->shipment()->packages->modelKeys());
                })
                ->after(function (): void {
                    $shipment = $this->shipment();

                    AuditLog::record(
                        AuditAction::ModelDeleted,
                        $shipment,
                        oldValues: ['shipment_reference' => $shipment->shipment_reference],
                        metadata: [
                            'source' => 'edit',
                            'reason' => 'Deleted by hand',
                            'deleted_package_ids' => $this->packageIdsDeletedWithShipment,
                        ],
                    );
                }),
        ];
    }

    /**
     * A status set here is a manager's (`order-reconciliation/02`), whoever
     * set it before. Only Managers and Admins can edit a Shipment at all.
     * Reopening also records `reopened_by_manager` so a later ship and void
     * (or partial ship) restores the manager origin until a manager closes it
     * again (`order-reconciliation/13`).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $incoming = $data['status'] ?? null;
        $incoming = $incoming instanceof ShipmentStatus ? $incoming : ShipmentStatus::tryFrom((string) $incoming);

        $shipment = $this->shipment();

        $this->releaseHoldAfterSaving = (bool) ($data['release_hold_after_saving'] ?? false);
        unset($data['release_hold_after_saving']);
        $this->addressChangedOnSave = Shipment::addressChanged($shipment->getAttributes(), $data);

        if ($incoming !== null && $incoming !== $shipment->status) {
            $data['status_origin'] = ShipmentStatusOrigin::Manager;
            $data['reopened_by_manager'] = $incoming === ShipmentStatus::Open;
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return [...$data, 'release_hold_after_saving' => true];
    }

    protected function beforeSave(): void
    {
        $this->auditedBeforeSave = ShipmentAuditDiff::snapshot($this->shipment());
    }

    protected function afterSave(): void
    {
        // First, before revalidation refreshes the Shipment.
        $this->auditEdit();

        if ($this->addressChangedOnSave) {
            $this->validateChangedAddress();
        }

        $this->addressChangedOnSave = false;
        $this->releaseHoldAfterSaving = false;
    }

    /**
     * A changed address waits on validation like an imported one, the hold is
     * released if the Manager asked, and the address is validated now, so a
     * still-bad one is held again with its new reason before anyone packs it
     * (`shipment-holds/04`). Only `releaseHold()`: a hold someone else
     * released first must not also let the new address past the gate.
     *
     * A Shipment out of scheduled attempts waits too, since it is validated
     * here and now; if that goes unanswered it stops waiting, because the
     * schedule would never answer for it.
     */
    private function validateChangedAddress(): void
    {
        $shipment = $this->shipment();

        if ($shipment->status !== ShipmentStatus::Open) {
            return;
        }

        $scheduled = app(ScheduledAddressValidation::class);
        $shipment->load('shippingMethod.postageSources');
        $scheduled->markAwaiting([$shipment], validatingNow: true);

        $user = auth()->user();
        $released = $this->releaseHoldAfterSaving
            && $user !== null
            && $user->can('hold', $shipment)
            && app(ShipmentHoldService::class)->releaseHold($shipment, $user, 'Released on saving a changed address');

        try {
            $outcome = $shipment->validateAddress(ValidationTrigger::Manual);
        } catch (Throwable $e) {
            report($e);
            $outcome = null;
        }

        $unanswered = $outcome === null
            || in_array($outcome, [AddressValidationOutcome::Unavailable, AddressValidationOutcome::Incomplete], true);

        if ($unanswered) {
            $scheduled->stopWaitingIfOutOfAttempts($shipment);
        }

        $shipment->refresh();

        // No validator to ask is not an outage: such an address is never validated.
        if ($unanswered && app(AddressValidationPlan::class)->validatorsFor($shipment) !== []) {
            Notification::make()
                ->title('Address saved, but not validated')
                ->body(implode(' ', array_filter([
                    'Address validation could not be reached.',
                    $released ? 'The hold was released.' : null,
                    $shipment->validation_attempts >= ScheduledAddressValidation::MAX_ATTEMPTS
                        ? 'Validate it from the shipment page once validation is back.'
                        : 'It will be tried again on the schedule.',
                ])))
                ->warning()
                ->send();

            return;
        }

        if ($shipment->hasActiveHold()) {
            Notification::make()
                ->title('On hold')
                ->body($shipment->hold_reason ?: 'This shipment is on hold.')
                ->warning()
                ->send();
        }
    }

    /**
     * One row for the save, compared against the saved Shipment rather than
     * the form: `Shipment::saving()` normalizes some fields, and a change it
     * undoes never happened. Address and contact fields are named, not valued.
     */
    private function auditEdit(): void
    {
        if ($this->auditedBeforeSave === null) {
            return;
        }

        $shipment = $this->shipment();
        $diff = ShipmentAuditDiff::between($this->auditedBeforeSave, ShipmentAuditDiff::snapshot($shipment));
        $this->auditedBeforeSave = null;

        if (ShipmentAuditDiff::isEmpty($diff)) {
            return;
        }

        AuditLog::record(
            AuditAction::ShipmentUpdated,
            $shipment,
            oldValues: $diff['old'],
            newValues: $diff['new'],
            metadata: array_filter([
                'source' => 'edit',
                'reason' => 'Edited by hand',
                'pii_fields_changed' => $diff['pii_fields_changed'],
            ]),
        );
    }

    private function shipment(): Shipment
    {
        $record = $this->getRecord();

        if (! $record instanceof Shipment) {
            throw new LogicException('Edit Shipment was opened for a record that is not a Shipment.');
        }

        return $record;
    }
}
