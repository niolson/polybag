<?php

namespace App\Filament\Resources\ShippingRules\Pages;

use App\Enums\ShippingRuleAction;
use App\Filament\Resources\ShippingRules\ShippingRuleResource;
use App\Filament\Resources\ShippingRules\Tables\ShippingRulesTable;
use App\Models\ShippingRule;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Components\Attributes\Exposed;
use Illuminate\Database\Eloquent\Builder;

class ListShippingRules extends ListRecords
{
    protected static string $resource = ShippingRuleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }

    /**
     * Every rule, and the Try first rules on their own, where their order is
     * set (`shipping-rules/09` decision 4).
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return [
            'all' => Tab::make('All rules'),
            ShippingRulesTable::TRY_FIRST_TAB => Tab::make('Try first order')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('action', ShippingRuleAction::TryFirst)),
        ];
    }

    /**
     * Only Try first rules are ordered: any other key sent is dropped, so no
     * other rule's hidden priority changes.
     *
     * @param  array<int|string, int|string>  $order
     */
    #[Exposed]
    public function reorderTable(array $order, int|string|null $draggedRecordKey = null): void
    {
        $tryFirst = ShippingRule::query()
            ->where('action', ShippingRuleAction::TryFirst)
            ->whereKey(array_values($order))
            ->pluck('id')
            ->map(fn (int $id): string => (string) $id)
            ->all();

        parent::reorderTable(
            array_values(array_filter($order, fn (int|string $key): bool => in_array((string) $key, $tryFirst, true))),
            $draggedRecordKey,
        );
    }
}
