<?php

use App\Enums\Role;
use App\Filament\Resources\PackageResource\Pages\ListPackages;
use App\Filament\Resources\ShipmentResource\Pages\ListShipments;
use App\Models\User;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Section;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Admin]));
});

/**
 * Each filters-form section's heading, with the filters it holds.
 *
 * @return array<string, list<string>>
 */
function filterSections(string $page): array
{
    $list = Livewire::test($page)->instance();

    if (! $list instanceof ListRecords) {
        throw new LogicException("{$page} is not a list page.");
    }

    return collect($list->getTableFiltersForm()->getComponents())
        ->filter(fn ($component): bool => $component instanceof Section)
        ->mapWithKeys(fn (Section $section): array => [
            $section->getHeading() => collect($section->getChildSchema()->getComponents())
                ->map(fn ($group): string => str($group->getKey())->afterLast('.')->toString())
                ->values()
                ->all(),
        ])
        ->all();
}

it('groups the Shipments filters, with Ship By and Location in reach', function (): void {
    config()->set('features.multi_location_enabled', true);

    expect(filterSections(ListShipments::class))->toBe([
        'Contents' => ['product', 'units', 'line_items'],
        'Fulfillment' => ['ship_by_due', 'needs_shipping_method', 'pack_slip'],
        'Order' => ['location', 'channel', 'shipping_method', 'created_at'],
    ]);
});

it('drops a filter from its group outside its mode', function (): void {
    config()->set('features.multi_location_enabled', false);

    expect(filterSections(ListShipments::class)['Order'])->not->toContain('location');
});

it('groups the Packages filters, problems last', function (): void {
    expect(filterSections(ListPackages::class))->toBe([
        'Shipment' => ['channel', 'shipping_method'],
        'Package' => ['draft_state', 'carrier', 'service', 'ship_date'],
        'Needs attention' => ['unresolved_purchase', 'weight_mismatch', 'address_not_confirmed', 'label_not_printed', 'not_exported'],
    ]);
});
