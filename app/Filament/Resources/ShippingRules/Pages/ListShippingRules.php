<?php

namespace App\Filament\Resources\ShippingRules\Pages;

use App\Enums\ShippingRuleGroup;
use App\Filament\Resources\ShippingRules\ShippingRuleResource;
use App\Filament\Resources\ShippingRules\Tables\ShippingRulesTable;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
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
     * Guardrails & Options tab (Service Routing tab arrives in slice 02).
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return [
            ShippingRulesTable::GUARDRAILS_TAB => Tab::make('Guardrails & Options')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('group', ShippingRuleGroup::Guardrail->value)),
        ];
    }
}
