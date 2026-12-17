<?php

namespace App\Filament\Resources\ShipmentResource\Pages;

use App\DataTransferObjects\PackSlips\PackSlipPrintJob;
use App\DataTransferObjects\PackSlips\PackSlipRun;
use App\Enums\AddressValidationOutcome;
use App\Enums\Deliverability;
use App\Enums\ShipmentStatus;
use App\Enums\ValidationTrigger;
use App\Filament\Resources\ShipmentResource;
use App\Models\Shipment;
use App\Services\GotenbergService;
use App\Services\PackSlips\PackSlipRenderer;
use App\Services\ShipmentHoldService;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Callout;
use Livewire\Attributes\On;
use LogicException;
use Throwable;

class ViewShipment extends ViewRecord
{
    protected static string $resource = ShipmentResource::class;

    protected string $view = 'filament.resources.shipment-resource.pages.view-shipment';

    /**
     * Pick up the printed time and user once QZ Tray's acknowledgment lands.
     */
    #[On('pack-slips-printed')]
    public function refreshPackSlip(): void
    {
        $this->record->refresh();
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('validateAddress')
                ->label('Validate Address')
                ->icon('heroicon-o-shield-check')
                ->color('gray')
                // Each validation is a billed call to the validator.
                ->rateLimit(5)
                ->action(function (): void {
                    $shipment = $this->shipment();
                    $outcome = $shipment->validateAddress(ValidationTrigger::Manual);
                    $shipment->refresh();

                    $deliverability = $shipment->deliverability;

                    if (in_array($outcome, [AddressValidationOutcome::Unavailable, AddressValidationOutcome::Incomplete], true)) {
                        Notification::make()
                            ->title('Address Not Checked')
                            ->body('An address validator could not be reached. Try again in a few minutes.')
                            ->warning()
                            ->send();
                    } elseif ($deliverability === Deliverability::NotChecked) {
                        Notification::make()
                            ->title('Address Not Checked')
                            ->body('No address validator covers this country, so this address was not checked.')
                            ->info()
                            ->send();
                    } else {
                        // Titled by the result, not by the act of checking: a
                        // green "validated" over an undeliverable address misleads.
                        Notification::make()
                            ->title('Address Checked: '.$deliverability->getLabel())
                            ->body($shipment->validation_message)
                            ->status(match ($deliverability->getColor()) {
                                'success' => 'success',
                                'danger' => 'danger',
                                'warning' => 'warning',
                                default => 'info',
                            })
                            ->send();
                    }
                }),
            Actions\Action::make('pack')
                // A shipped order is packed again only to send a replacement, a
                // manager's decision (`ShipmentPolicy::reship()`), so it is named
                // for that and kept out of the primary color.
                ->label(fn (): string => $this->shipment()->status === ShipmentStatus::Shipped ? 'Pack Again' : 'Pack')
                ->icon('heroicon-o-archive-box')
                ->color(fn (): string => $this->shipment()->status === ShipmentStatus::Shipped ? 'gray' : 'primary')
                ->visible(fn (): bool => match ($this->shipment()->status) {
                    ShipmentStatus::Open => true,
                    ShipmentStatus::Shipped => auth()->user()->can('reship', $this->shipment()),
                    default => false,
                })
                ->url(fn (): string => '/pack/'.$this->record->id),
            $this->holdAction(),
            $this->releaseHoldAction(),
            Actions\Action::make('printPackSlip')
                ->label(fn (): string => $this->shipment()->hasPrintedPackSlip() ? 'Reprint Pack Slip' : 'Print Pack Slip')
                ->icon('heroicon-o-printer')
                ->color('gray')
                ->visible(fn (): bool => $this->shipment()->status === ShipmentStatus::Open)
                // A slip is floor paperwork; View Pack Slip stays for a look.
                ->disabled(fn (): bool => $this->keptOffFloor())
                ->tooltip(fn (): ?string => match (true) {
                    $this->shipment()->isOnHold() => 'On hold: release the hold to print its pack slip.',
                    $this->shipment()->waitsForValidation() => 'Awaiting address validation: print once validation answers or the gate is released.',
                    default => null,
                })
                ->authorize(fn (): bool => auth()->user()->can('printPackSlip', $this->shipment()))
                // A custom heading or description opens a modal on its own, so the
                // modal itself must be gated, not only the confirmation.
                ->modal(fn (): bool => $this->slipWouldLoseToteCode())
                ->requiresConfirmation(fn (): bool => $this->slipWouldLoseToteCode())
                ->modalHeading('Print without the tote code?')
                ->modalDescription(fn (): string => 'This Shipment is in pick batch #'.$this->shipment()->activePickBatch()?->id
                    .'. A slip printed here has no tote code; print the batch\'s pack slips for one that does.')
                ->modalSubmitActionLabel('Print without tote')
                ->action(function (): void {
                    try {
                        $jobs = app(PackSlipRenderer::class)->printJobs(PackSlipRun::forShipment($this->shipment()->id), auth()->user());
                    } catch (Throwable $e) {
                        report($e);

                        Notification::make()
                            ->danger()
                            ->title('PDF Not Created')
                            ->body(GotenbergService::UNAVAILABLE)
                            ->send();

                        return;
                    }

                    $this->dispatch('print-pack-slips', jobs: array_map(
                        fn (PackSlipPrintJob $job): array => $job->toBrowserPayload(),
                        $jobs,
                    ));
                }),
            Actions\Action::make('viewPackSlip')
                ->label('View Pack Slip')
                ->icon('heroicon-o-document-text')
                ->color('gray')
                ->authorize(fn (): bool => auth()->user()->can('printPackSlip', $this->shipment()))
                ->url(fn (): string => route('shipments.pack-slip', $this->shipment()))
                ->openUrlInNewTab(),
            Actions\EditAction::make()->color('gray'),
        ];
    }

    private function holdAction(): Actions\Action
    {
        return Actions\Action::make('hold')
            ->label(fn (): string => $this->shipment()->isOnHold() ? 'Update Hold' : 'Put on Hold')
            ->icon('heroicon-o-pause-circle')
            ->color('warning')
            ->visible(fn (): bool => $this->shipment()->status === ShipmentStatus::Open)
            ->authorize(fn (): bool => auth()->user()->can('hold', $this->shipment()))
            // What the person opened, so a hold placed meanwhile by someone
            // else is not overwritten by their Put on Hold.
            ->fillForm(fn (): array => [
                'updating' => $this->shipment()->isOnHold(),
                'hold_reason' => $this->shipment()->hold_reason,
            ])
            ->schema([
                Forms\Components\Hidden::make('updating'),
                Forms\Components\TextInput::make('hold_reason')
                    ->label('Reason')
                    ->required()
                    ->maxLength(ShipmentHoldService::MAX_REASON_LENGTH),
            ])
            ->modalHeading(fn (): string => $this->shipment()->isOnHold() ? 'Update Hold' : 'Put on Hold')
            ->modalDescription(fn (): ?string => $this->shipment()->isOnHold()
                ? null
                : 'Keep this shipment off picking, pack slips, packing and Batch Ship until a manager releases it.')
            ->modalSubmitActionLabel(fn (): string => $this->shipment()->isOnHold() ? 'Update Hold' : 'Put on Hold')
            ->action(function (array $data): void {
                $updating = (bool) ($data['updating'] ?? false);
                $service = app(ShipmentHoldService::class);
                $changed = $updating
                    ? $service->updateHoldReason($this->shipment(), $data['hold_reason'], auth()->user())
                    : $service->placeHold($this->shipment(), $data['hold_reason'], auth()->user());
                $this->record->refresh();

                Notification::make()
                    ->title(match (true) {
                        ! $changed => 'Nothing changed',
                        $updating => 'Hold updated',
                        default => 'Shipment put on hold',
                    })
                    ->body($changed ? null : 'The hold was unchanged, or someone else changed it first. Check it and try again.')
                    ->status($changed ? 'success' : 'warning')
                    ->send();
            });
    }

    private function releaseHoldAction(): Actions\Action
    {
        return Actions\Action::make('releaseHold')
            ->label(fn (): string => $this->shipment()->isOnHold() ? 'Release Hold' : 'Release Validation Gate')
            ->icon('heroicon-o-play-circle')
            ->color('gray')
            ->visible(fn (): bool => $this->shipment()->status === ShipmentStatus::Open && $this->keptOffFloor())
            ->authorize(fn (): bool => auth()->user()->can('hold', $this->shipment()))
            ->modalHeading(fn (): string => $this->shipment()->isOnHold() ? 'Release Hold' : 'Release Validation Gate')
            ->modalDescription(fn (): string => $this->shipment()->isOnHold()
                ? 'On hold: '.($this->shipment()->hold_reason ?: 'no reason given').'. Releasing lets the floor pick, pack and ship it.'
                : 'Address validation has not answered for this address yet. Releasing the gate accepts the address as it is: a later validation answer will not hold it.')
            // What the person opened: releasing a hold someone else already
            // released must not also let the Shipment past the gate.
            ->fillForm(fn (): array => ['releasing_gate' => ! $this->shipment()->isOnHold()])
            ->schema([
                Forms\Components\Hidden::make('releasing_gate'),
                Callout::make('This address needs review')
                    ->warning()
                    ->visible(fn (): bool => in_array($this->shipment()->deliverability, Deliverability::needsReview(), true))
                    ->description(fn (): string => $this->shipment()->deliverability->getLabel()
                        .($this->shipment()->validation_message ? ': '.$this->shipment()->validation_message : '.')),
                Forms\Components\Textarea::make('note')
                    ->label('Note')
                    ->rows(2)
                    ->maxLength(1000),
            ])
            ->modalSubmitActionLabel(fn (): string => $this->shipment()->isOnHold() ? 'Release Hold' : 'Release Gate')
            ->action(function (array $data): void {
                $service = app(ShipmentHoldService::class);
                $changed = ($data['releasing_gate'] ?? false)
                    ? $service->releaseValidationGate($this->shipment(), auth()->user(), $data['note'] ?? null)
                    : $service->releaseHold($this->shipment(), auth()->user(), $data['note'] ?? null);
                $this->record->refresh();

                Notification::make()
                    ->title($changed ? 'Released' : 'Nothing to release')
                    ->body($changed ? null : 'Someone else changed this first. Check it and try again.')
                    ->status($changed ? 'success' : 'warning')
                    ->send();
            });
    }

    /**
     * Whether this Shipment is kept off the floor: on hold, or waiting behind
     * the address validation gate.
     */
    private function keptOffFloor(): bool
    {
        return $this->shipment()->isOnHold() || $this->shipment()->waitsForValidation();
    }

    /**
     * Whether this Shipment holds a tote in an active pick batch, so a slip printed
     * here would lack the tote code the batch's own slips carry.
     */
    private function slipWouldLoseToteCode(): bool
    {
        return $this->shipment()->activePickBatch()?->pickBatchShipments()
            ->where('shipment_id', $this->shipment()->id)
            ->whereNotNull('tote_code')
            ->exists() ?? false;
    }

    private function shipment(): Shipment
    {
        $record = $this->getRecord();

        if (! $record instanceof Shipment) {
            throw new LogicException('View Shipment was opened for a record that is not a Shipment.');
        }

        return $record;
    }
}
