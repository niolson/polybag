<?php

namespace App\Filament\Resources\ShippingMethodResource\Widgets;

use App\Enums\ShippingRuleGroup;
use App\Models\ShippingRule;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Additive Also rate-shop subsection below Prefer & Require on a Shipping
 * Method's Automation Playbook. Never reorderable.
 */
class MethodAlsoRateShopRulesTable extends AbstractMethodRuleTable
{
    public function table(Table $table): Table
    {
        return $table
            ->heading('Also rate-shop')
            ->description("Every matching Also rate-shop rule stacks to widen this method's rate-shopping pool and Prefer fallback pool. Order does not matter.")
            ->query(
                ShippingRule::query()
                    ->alsoRateShop()
                    ->whereHas('shippingMethods', fn (Builder $query) => $query->whereKey($this->shippingMethodId))
                    ->with([
                        'shippingMethods',
                        'clients',
                        'actions.targetServices.carrier',
                        'actions.targetCarriers',
                        'actions.targetSpecialServices',
                    ])
                    ->orderBy('name')
                    ->orderBy('id')
            )
            ->reorderable(null)
            ->paginated(false)
            ->columns(array_filter([
                TextColumn::make('name')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('scope')
                    ->label('Scope')
                    ->badge()
                    ->state(fn (ShippingRule $record): string => $record->shippingMethods->count() === 1
                        ? 'This method'
                        : "{$record->shippingMethods->count()} methods")
                    ->color('gray'),
                $this->clientsColumn(),
                $this->sentenceColumn(),
                $this->enabledColumn(),
                $this->warningColumn(),
            ]))
            ->recordActions([
                $this->makeInlineEditAction(ShippingRuleGroup::Routing),
                $this->makeInlineDeleteAction(),
                $this->makeReadOnlyViewAction(),
            ])
            ->emptyStateHeading('No Also rate-shop rules')
            ->emptyStateDescription('Add a Service Routing rule with the Also rate-shop action to widen rate shopping for matching packages.');
    }
}
