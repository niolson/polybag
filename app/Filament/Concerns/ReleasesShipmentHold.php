<?php

namespace App\Filament\Concerns;

use App\Enums\Deliverability;
use App\Models\Shipment;
use App\Services\ShipmentHoldService;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;

/**
 * The **Release Hold** / **Release Validation Gate** action, shared by View
 * Shipment, Scan & Pack and Ship (`shipment-holds/03`).
 *
 * One action, two steps: a Shipment both held and waiting on address
 * validation shows Release Hold first, then Release Validation Gate. It
 * never releases both at once, so the Manager sees the second before
 * accepting it.
 */
trait ReleasesShipmentHold
{
    /**
     * The Shipment the action releases, or null when none is open.
     */
    abstract protected function shipmentToRelease(): ?Shipment;

    /**
     * Run after the release attempt with the Shipment refreshed, whether this
     * call released it or someone else had already changed it.
     */
    protected function afterShipmentReleased(Shipment $shipment): void {}

    public function releaseHoldAction(): Action
    {
        return Action::make('releaseHold')
            ->label(fn (): string => $this->shipmentToRelease()?->isOnHold() ? 'Release Hold' : 'Release Validation Gate')
            ->icon('heroicon-o-play-circle')
            ->color('gray')
            ->visible(fn (): bool => $this->shipmentToRelease()?->activeFloorBlockReason() !== null
                || $this->releaseHoldActionIsMounted())
            ->authorize(fn (): bool => ($shipment = $this->shipmentToRelease()) !== null && auth()->user()->can('hold', $shipment))
            ->modalHeading(fn (): string => $this->shipmentToRelease()?->isOnHold() ? 'Release Hold' : 'Release Validation Gate')
            ->modalDescription(fn (): string => $this->shipmentToRelease()?->isOnHold()
                ? 'On hold: '.($this->shipmentToRelease()->hold_reason ?: 'no reason given').'. Releasing lets the floor pick, pack and ship it.'
                : 'Address validation has not answered for this address yet. Releasing the gate accepts the address as it is: a later validation answer will not hold it.')
            // What the person opened: releasing a hold someone else already
            // released must not also let the Shipment past the gate.
            ->fillForm(fn (): array => ['releasing_gate' => ! $this->shipmentToRelease()?->isOnHold()])
            ->schema([
                Forms\Components\Hidden::make('releasing_gate'),
                Callout::make('This address needs review')
                    ->warning()
                    ->visible(fn (): bool => in_array($this->shipmentToRelease()?->deliverability, Deliverability::needsReview(), true))
                    ->description(fn (): string => $this->shipmentToRelease()->deliverability->getLabel()
                        .($this->shipmentToRelease()->validation_message ? ': '.$this->shipmentToRelease()->validation_message : '.')),
                Forms\Components\Textarea::make('note')
                    ->label('Note')
                    ->rows(2)
                    ->maxLength(1000),
            ])
            ->modalSubmitActionLabel(fn (): string => $this->shipmentToRelease()?->isOnHold() ? 'Release Hold' : 'Release Gate')
            ->action(function (array $data): void {
                $shipment = $this->shipmentToRelease();

                if ($shipment === null) {
                    return;
                }

                $service = app(ShipmentHoldService::class);
                $changed = ($data['releasing_gate'] ?? false)
                    ? $service->releaseValidationGate($shipment, auth()->user(), $data['note'] ?? null)
                    : $service->releaseHold($shipment, auth()->user(), $data['note'] ?? null);
                $shipment->refresh();

                Notification::make()
                    ->title($changed ? 'Released' : 'Nothing to release')
                    ->body(match (true) {
                        ! $changed => 'Someone else changed this first. Check it and try again.',
                        $shipment->activeFloorBlockReason() !== null => 'It is still awaiting address validation: release the validation gate too, or wait for validation to answer.',
                        default => null,
                    })
                    ->status($changed ? 'success' : 'warning')
                    ->send();

                $this->afterShipmentReleased($shipment);
            });
    }

    /**
     * Keep an already-open Release modal resolvable through submit: if someone
     * else released or closed the Shipment meanwhile, the action closure still
     * runs to report the race and resync the page instead of vanishing silently.
     */
    private function releaseHoldActionIsMounted(): bool
    {
        $index = $this->getOriginallyMountedActionIndex();

        return $index !== null
            && (($this->mountedActions[$index]['name'] ?? null) === 'releaseHold');
    }
}
