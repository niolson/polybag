<?php

use App\Enums\Role;
use App\Filament\Resources\AuditLogResource\Pages\ListAuditLogs;
use App\Filament\Resources\LabelBatchResource\Pages\ListLabelBatches;
use App\Filament\Resources\PackageResource\Pages\ListPackages;
use App\Filament\Resources\PickBatches\Pages\ListPickBatches;
use App\Filament\Resources\ProductResource\Pages\ListProducts;
use App\Filament\Resources\ShipmentResource\Pages\ListShipments;
use App\Models\Product;
use App\Models\User;
use App\Services\SettingsService;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Section;
use Filament\Tables\Enums\FiltersLayout;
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
        'Fulfillment' => ['ship_by_due', 'needs_shipping_method', 'pack_slip', 'deliverability', 'hold_status', 'held_address_confirmed'],
        'Order' => ['location', 'channel', 'no_channel', 'shipping_method', 'created_at'],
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

it('groups the Products filters, weight and customs last', function (): void {
    expect(filterSections(ListProducts::class))->toBe([
        'Product' => ['active', 'hazmat_class', 'contains_alcohol', 'is_media'],
        'Weight and customs' => ['has_weight', 'missing_weight', 'missing_customs_data', 'incomplete_customs_data'],
    ]);
});

it('keeps Missing Weight inside the other filters', function (): void {
    $weightless = Product::factory()->create(['active' => true, 'weight' => null]);
    $inactiveZero = Product::factory()->create(['active' => false, 'weight' => 0]);
    $weighed = Product::factory()->create(['active' => true, 'weight' => 2]);

    Livewire::test(ListProducts::class)
        ->filterTable('active', true)
        ->filterTable('missing_weight')
        ->assertCanSeeTableRecords([$weightless])
        ->assertCanNotSeeTableRecords([$inactiveZero, $weighed]);
});

it('opens the smaller list pages\' filters in the pop-over, four columns wide', function (string $page): void {
    app(SettingsService::class)->set('picking_enabled', true, 'boolean');

    $table = Livewire::test($page)->instance();

    if (! $table instanceof ListRecords) {
        throw new LogicException("{$page} is not a list page.");
    }

    expect($table->getTable()->getFiltersLayout())->toBe(FiltersLayout::Dropdown)
        ->and($table->getTable()->getFiltersFormColumns())->toBe(4);
})->with([ListPickBatches::class, ListLabelBatches::class, ListAuditLogs::class]);
