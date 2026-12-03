<?php

namespace App\Filament\Resources\ShipmentResource\Pages;

use App\Enums\Deliverability;
use App\Enums\ShipmentStatus;
use App\Filament\Concerns\KeepsStatusTabInStepWithStatusFilter;
use App\Filament\Resources\ShipmentResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Filament\View\PanelsRenderHook;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;

class ListShipments extends ListRecords
{
    use KeepsStatusTabInStepWithStatusFilter;

    protected static string $resource = ShipmentResource::class;

    #[Url(as: 'status_tab')]
    public ?string $activeStatusTab = 'open';

    #[Url(as: 'deliverability_tab')]
    public ?string $activeDeliverabilityTab = 'all';

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                View::make('filament.components.list-record-tab-groups')
                    ->viewData([
                        'groups' => $this->getTabGroups(),
                    ]),
                RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE),
                EmbeddedTable::make(),
                RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER),
            ]);
    }

    public function table(Table $table): Table
    {
        return parent::table($table)
            ->modifyQueryUsing(fn (Builder $query): Builder => $this->modifyQueryWithStatusTab($query))
            ->modifyQueryUsing(fn (Builder $query): Builder => $this->modifyQueryWithDeliverabilityTab($query));
    }

    /**
     * Whether the list shows only open Shipments, by the Open tab or the Status
     * filter. The contents filters are offered only then: elsewhere nothing narrows
     * the list before they check each Shipment's items, so they would scan the whole
     * order history (`shipments-product-filters/01`).
     */
    public function showsOnlyOpenShipments(): bool
    {
        if ($this->hasStatusFilter()) {
            return $this->tableFilters['status']['value'] === ShipmentStatus::Open->value;
        }

        return $this->activeStatusTab === ShipmentStatus::Open->value;
    }

    public function updatedActiveStatusTab(): void
    {
        $this->clearStatusFilterForStatusTab();
        $this->resetPage();
        $this->rebuildTableFiltersForm();
    }

    public function updatedTableFilters(): void
    {
        parent::updatedTableFilters();

        $this->rebuildTableFiltersForm();
    }

    /**
     * The filters form is built and cached when a request starts, before an update
     * changes the tab or the Status filter, so it would render the filters that
     * applied before the change until the next request. Which filters it offers
     * depends on `showsOnlyOpenShipments()`, so it is rebuilt after either changes.
     */
    private function rebuildTableFiltersForm(): void
    {
        $this->cacheSchema('tableFiltersForm', $this->getTableFiltersForm(...));
    }

    public function updatedActiveDeliverabilityTab(): void
    {
        $this->resetPage();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function getTabGroups(): array
    {
        return [
            [
                'label' => 'Shipment Status',
                'alignment' => 'start',
                'property' => 'activeStatusTab',
                'tabs' => [
                    'all' => 'All',
                    ShipmentStatus::Open->value => 'Open',
                    ShipmentStatus::Shipped->value => 'Shipped',
                    ShipmentStatus::Cancelled->value => 'Cancelled',
                ],
            ],
            [
                'label' => 'Deliverability',
                'alignment' => 'end',
                'property' => 'activeDeliverabilityTab',
                'tabs' => [
                    'all' => 'All',
                    ...collect(Deliverability::cases())
                        ->mapWithKeys(fn (Deliverability $deliverability): array => [$deliverability->value => $deliverability->getLabel()])
                        ->all(),
                ],
            ],
        ];
    }

    protected function modifyQueryWithStatusTab(Builder $query): Builder
    {
        if ($this->hasStatusFilter()) {
            return $query;
        }

        return match ($this->activeStatusTab) {
            ShipmentStatus::Open->value => $query->where('status', ShipmentStatus::Open),
            ShipmentStatus::Shipped->value => $query->where('status', ShipmentStatus::Shipped),
            ShipmentStatus::Cancelled->value => $query->where('status', ShipmentStatus::Cancelled),
            default => $query,
        };
    }

    protected function modifyQueryWithDeliverabilityTab(Builder $query): Builder
    {
        $deliverability = Deliverability::tryFrom((string) $this->activeDeliverabilityTab);

        return $deliverability === null
            ? $query
            : $query->where('deliverability', $deliverability);
    }
}
