<?php

namespace App\Filament\Resources\ShipmentResource\Pages;

use App\DataTransferObjects\ShipmentContents\ContentsMakeup;
use App\DataTransferObjects\ShipmentContents\ContentsSummary;
use App\Enums\Deliverability;
use App\Enums\ShipmentStatus;
use App\Filament\Concerns\KeepsStatusTabInStepWithStatusFilter;
use App\Filament\Resources\ShipmentResource;
use App\Services\SettingsService;
use App\Services\ShipmentContentsSummary;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Tables\Table;
use Filament\View\PanelsRenderHook;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Session;
use Livewire\Attributes\Url;

class ListShipments extends ListRecords
{
    use KeepsStatusTabInStepWithStatusFilter {
        handleTableFilterUpdates as private handleStatusFilterUpdates;
    }

    public const DELIVERABILITY_TAB_CONFIRMED = 'confirmed';

    public const DELIVERABILITY_TAB_NEEDS_REVIEW = 'needs_review';

    public const DELIVERABILITY_TAB_NOT_CHECKED = 'not_checked';

    protected static string $resource = ShipmentResource::class;

    #[Url(as: 'status_tab')]
    public ?string $activeStatusTab = 'open';

    #[Url(as: 'deliverability_tab')]
    public ?string $activeDeliverabilityTab = 'all';

    /**
     * The filters that narrow the list by what its orders hold. The Contents
     * summary leaves them out, so it describes the list they would narrow.
     */
    private const CONTENTS_FILTERS = ['product', 'units', 'line_items', 'contents'];

    /**
     * Whether the Contents summary panel is open; collapsed, the default, it runs
     * no query.
     */
    #[Session]
    public bool $contentsSummaryOpen = false;

    public function mount(): void
    {
        parent::mount();

        if ($this->hasStatusFilter()) {
            $this->activeStatusTab = 'all';
        }

        if ($this->hasDeliverabilityFilter()) {
            $this->activeDeliverabilityTab = 'all';
        }
    }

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
                View::make('filament.components.shipment-contents-summary')
                    ->visible(fn (): bool => $this->offersContentsSummary()),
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

    /**
     * Whether the list offers the Contents summary and its Contents filter: only
     * while it shows open Shipments, and only with batch shipping on, since the
     * summary is there to find orders that can be Batch Shipped together.
     */
    #[Unexposed]
    public function offersContentsSummary(): bool
    {
        return $this->showsOnlyOpenShipments()
            && (bool) app(SettingsService::class)->get('batch_shipping_enabled', true);
    }

    /**
     * The most common make-ups among the listed open Shipments, following every
     * filter but the contents filters (`shipments-product-filters/02`). Null while
     * the panel is collapsed or the list does not offer it.
     */
    #[Unexposed]
    public function contentsSummary(): ?ContentsSummary
    {
        if (! $this->contentsSummaryOpen || ! $this->offersContentsSummary()) {
            return null;
        }

        $filters = $this->tableFilters;

        try {
            foreach (self::CONTENTS_FILTERS as $filter) {
                unset($this->tableFilters[$filter]);
            }

            $shipments = $this->getFilteredTableQuery();
        } finally {
            $this->tableFilters = $filters;
        }

        return $shipments === null
            ? null
            : app(ShipmentContentsSummary::class)->summarize($shipments, $this->namesClientsInContents());
    }

    /**
     * Whether a make-up names each product's client: in multi-client mode, while
     * the Client filter leaves more than one client's orders in the list.
     */
    #[Unexposed]
    public function namesClientsInContents(): bool
    {
        return (bool) app(SettingsService::class)->get('multi_client_enabled', false)
            && blank($this->tableFilters['client']['value'] ?? null);
    }

    public function toggleContentsSummary(): void
    {
        $this->contentsSummaryOpen = ! $this->contentsSummaryOpen;
    }

    /**
     * Narrows the list to orders of exactly the clicked make-up. The other contents
     * filters are cleared, since the summary counted orders without them.
     */
    public function filterByContents(string $key): void
    {
        if (! $this->offersContentsSummary() || ContentsMakeup::parse($key) === []) {
            return;
        }

        $this->tableFilters['product'] = ['products' => [], 'mode' => 'any'];
        $this->tableFilters['units'] = ['min_units' => null, 'max_units' => null];
        $this->tableFilters['line_items'] = ['value' => null];
        $this->tableFilters['contents'] = ['makeup' => $key];

        $this->handleTableFilterUpdates();
    }

    /**
     * The Contents filter has no field in the filters form, so removing its chip
     * clears its state directly: Filament's own removal resets form fields only.
     */
    #[Exposed]
    public function removeTableFilter(string $filterName, ?string $field = null, bool $isRemovingAllFilters = false): void
    {
        if ($filterName !== 'contents') {
            parent::removeTableFilter($filterName, $field, $isRemovingAllFilters);

            return;
        }

        $this->tableFilters['contents'] = ['makeup' => null];

        if (! $isRemovingAllFilters) {
            $this->handleTableFilterUpdates();
        }
    }

    /**
     * Resetting the filters form leaves the Contents filter, which has no field in
     * it, so it is cleared here as well.
     */
    #[Exposed]
    public function resetTableFiltersForm(): void
    {
        $this->tableFilters['contents'] = ['makeup' => null];

        parent::resetTableFiltersForm();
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
        $this->clearDeliverabilityFilterForTab();
        $this->resetPage();
    }

    protected function handleTableFilterUpdates(): void
    {
        $this->handleStatusFilterUpdates();

        if ($this->hasDeliverabilityFilter()) {
            $this->activeDeliverabilityTab = 'all';
        }
    }

    protected function hasDeliverabilityFilter(): bool
    {
        return filled($this->tableFilters['deliverability']['value'] ?? null);
    }

    protected function clearDeliverabilityFilterForTab(): void
    {
        if ($this->activeDeliverabilityTab !== 'all' && $this->hasDeliverabilityFilter()) {
            $this->tableFilters['deliverability']['value'] = null;
            $this->handleTableFilterUpdates();
        }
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
                    self::DELIVERABILITY_TAB_CONFIRMED => 'Confirmed',
                    self::DELIVERABILITY_TAB_NEEDS_REVIEW => 'Needs review',
                    self::DELIVERABILITY_TAB_NOT_CHECKED => 'Not checked',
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
        if ($this->hasDeliverabilityFilter()) {
            return $query;
        }

        return match ($this->activeDeliverabilityTab) {
            self::DELIVERABILITY_TAB_CONFIRMED => $query->whereIn('deliverability', Deliverability::confirmed()),
            self::DELIVERABILITY_TAB_NEEDS_REVIEW => $query->whereIn('deliverability', Deliverability::needsReview()),
            self::DELIVERABILITY_TAB_NOT_CHECKED => $query->where('deliverability', Deliverability::NotChecked),
            default => $query,
        };
    }
}
