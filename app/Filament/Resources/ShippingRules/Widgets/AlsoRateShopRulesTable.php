<?php

namespace App\Filament\Resources\ShippingRules\Widgets;

use App\Filament\Resources\ShippingRules\ShippingRuleResource;
use App\Filament\Resources\ShippingRules\Tables\ShippingRulesTable;
use App\Models\ShippingRule;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/**
 * Additive Also rate-shop Service Routing rules, rendered cleanly separated
 * below the drag-to-reorder Prefer & Require list on the Service Routing tab
 * (shipping-rules-redesign PRD decision 2).
 */
class AlsoRateShopRulesTable extends TableWidget
{
    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return auth()->user()?->can('viewAny', ShippingRule::class) ?? false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Also rate-shop (additive)')
            ->description("Every matching Also rate-shop rule stacks to widen the method's rate-shopping pool and Prefer fallback pool. Order does not matter.")
            ->query(
                ShippingRule::query()
                    ->alsoRateShop()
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
            ->columns(ShippingRulesTable::columns(withEnabledToggle: true))
            ->recordActions([
                ViewAction::make()
                    ->url(fn (ShippingRule $record): string => ShippingRuleResource::getUrl('view', ['record' => $record]))
                    ->visible(fn (ShippingRule $record): bool => auth()->user()?->can('view', $record) ?? false),
                EditAction::make()
                    ->url(fn (ShippingRule $record): string => ShippingRuleResource::getUrl('edit', ['record' => $record]))
                    ->visible(fn (ShippingRule $record): bool => auth()->user()?->can('update', $record) ?? false),
                DeleteAction::make()
                    ->visible(fn (ShippingRule $record): bool => auth()->user()?->can('delete', $record) ?? false),
            ])
            ->emptyStateHeading('No Also rate-shop rules')
            ->emptyStateDescription('Add a Service Routing rule with the Also rate-shop action to include extra services in rate shopping for matching packages.');
    }
}
