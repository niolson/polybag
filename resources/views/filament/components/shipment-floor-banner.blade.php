{{--
    What stops or warns the packer about this Shipment, on Scan & Pack and Ship
    (`shipment-holds/03`). Included, not a component: the release action is the
    page's own (`ReleasesShipmentHold`).

    Held or behind the validation gate: nothing is packed or shipped until a
    Manager releases it, here or on the Shipment. An address that needs review
    on an order that is free to go only warns.
--}}
@php
    /** @var \App\Models\Shipment $shipment */
    $floorBlock = $shipment->activeFloorBlockReason();
    $deliverability = $shipment->deliverability;
    $needsReview = in_array($deliverability, \App\Enums\Deliverability::needsReview(), true);
    $canRelease = auth()->user()?->can('hold', $shipment) ?? false;
    $editAddressUrl = \App\Filament\Resources\ShipmentResource::canEdit($shipment)
        ? \App\Filament\Resources\ShipmentResource::getUrl('edit', ['record' => $shipment])
        : null;
@endphp

@if($floorBlock !== null)
    <div class="rounded-lg border border-danger-300 bg-danger-50 p-4 dark:border-danger-700 dark:bg-danger-950" data-testid="shipment-floor-block" role="alert">
        <div class="flex items-start gap-3">
            <x-filament::icon icon="heroicon-o-pause-circle" class="h-6 w-6 flex-shrink-0 text-danger-600 dark:text-danger-400" />
            <div class="flex-1 space-y-2 text-sm text-danger-800 dark:text-danger-200">
                <div class="flex flex-wrap items-center gap-2">
                    <p class="text-base font-semibold">{{ $shipment->isOnHold() ? 'On hold' : 'Awaiting address validation' }}</p>
                    <x-filament::badge :color="$deliverability->getColor()" :icon="$deliverability->getIcon()">
                        {{ $deliverability->getLabel() }}
                    </x-filament::badge>
                </div>
                <p>
                    @if($shipment->isOnHold())
                        {{ $shipment->hold_reason ?: 'No reason was given.' }}
                    @else
                        Address validation has not answered for this address yet.
                    @endif
                </p>
                @if($shipment->validation_message && ! ($shipment->isOnHold() && $shipment->hold_reason === $shipment->validation_message))
                    <p class="text-danger-700 dark:text-danger-300">{{ $shipment->validation_message }}</p>
                @endif

                @if($canRelease)
                    <p>Nothing can be packed or shipped until it is released. Release it to carry on, or fix the address first.</p>
                    <div class="flex flex-wrap items-center gap-2">
                        {{ $this->releaseHoldAction }}
                        @if($editAddressUrl)
                            <x-filament::button tag="a" :href="$editAddressUrl" color="gray" size="sm" icon="heroicon-o-pencil-square">
                                Edit Address
                            </x-filament::button>
                        @endif
                    </div>
                @else
                    <p class="font-medium">Do not pack or ship this order. Ask a manager to review and release it.</p>
                @endif
            </div>
        </div>
    </div>
@elseif($needsReview)
    @php($isUndeliverable = $deliverability === \App\Enums\Deliverability::No)
    <div @class([
            'rounded-lg border p-4',
            'border-danger-300 bg-danger-50 dark:border-danger-700 dark:bg-danger-950' => $isUndeliverable,
            'border-warning-300 bg-warning-50 dark:border-warning-700 dark:bg-warning-950' => ! $isUndeliverable,
        ])
        data-testid="shipment-address-warning"
        data-severity="{{ $isUndeliverable ? 'danger' : 'warning' }}"
    >
        <div class="flex items-start gap-3">
            <x-filament::icon
                icon="heroicon-o-exclamation-triangle"
                @class([
                    'h-6 w-6 flex-shrink-0',
                    'text-danger-600 dark:text-danger-400' => $isUndeliverable,
                    'text-warning-600 dark:text-warning-400' => ! $isUndeliverable,
                ])
            />
            <div @class([
                'flex-1 space-y-2 text-sm',
                'text-danger-800 dark:text-danger-200' => $isUndeliverable,
                'text-warning-800 dark:text-warning-200' => ! $isUndeliverable,
            ])>
                <div class="flex flex-wrap items-center gap-2">
                    <p class="font-semibold">Check the address before sealing the box</p>
                    <x-filament::badge :color="$deliverability->getColor()" :icon="$deliverability->getIcon()">
                        {{ $deliverability->getLabel() }}
                    </x-filament::badge>
                </div>
                @if($shipment->validation_message)
                    <p>{{ $shipment->validation_message }}</p>
                @endif
                @if($editAddressUrl)
                    <x-filament::button tag="a" :href="$editAddressUrl" color="gray" size="sm" icon="heroicon-o-pencil-square">
                        Edit Address
                    </x-filament::button>
                @endif
            </div>
        </div>
    </div>
@endif
