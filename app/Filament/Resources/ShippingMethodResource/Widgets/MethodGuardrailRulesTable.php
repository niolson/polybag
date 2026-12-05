<?php

namespace App\Filament\Resources\ShippingMethodResource\Widgets;

use App\Enums\ShippingRuleGroup;
use App\Filament\Resources\ShippingRules\ShippingRuleResource;
use App\Models\ShippingRule;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Guardrails & Options section of a Shipping Method's Automation Playbook.
 *
 * Lists both method-scoped and all-method Guardrails & Options rules.
 * All-method rules are badged "All methods" and link out to Shipping Rules so
 * an admin never accidentally edits a global rule from a method modal.
 */
class MethodGuardrailRulesTable extends AbstractMethodRuleTable
{
    public function table(Table $table): Table
    {
        return $table
            ->heading('1. Guardrails & Options')
            ->description('Every matching guardrail applies first (holds, price limits, blocks, and special services). Order does not matter.')
            ->query(
                ShippingRule::query()
                    ->inGroup(ShippingRuleGroup::Guardrail)
                    ->forMethod($this->shippingMethodId)
                    ->with([
                        'shippingMethods',
                        'clients',
                        'actions.targetServices.carrier',
                        'actions.targetCarriers',
                        'actions.targetSpecialServices',
                    ])
                    ->inListOrder()
            )
            ->paginated(false)
            ->columns(array_filter([
                TextColumn::make('name')
                    ->searchable(),
                TextColumn::make('scope')
                    ->label('Scope')
                    ->badge()
                    ->state(fn (ShippingRule $record): string => match (true) {
                        $record->shippingMethods->isEmpty() => 'All methods',
                        $record->shippingMethods->count() === 1 => 'This method',
                        default => "{$record->shippingMethods->count()} methods",
                    })
                    ->color(fn (ShippingRule $record): string => $record->shippingMethods->isEmpty() ? 'info' : 'gray'),
                $this->clientsColumn(),
                $this->sentenceColumn(),
                $this->enabledColumn(lockAllMethodRules: true),
                $this->warningColumn(),
            ]))
            ->headerActions([
                $this->makeInlineCreateAction(
                    ShippingRuleGroup::Guardrail,
                    'add_guardrail',
                    'Add guardrail',
                ),
            ])
            ->recordActions([
                $this->makeInlineEditAction(
                    ShippingRuleGroup::Guardrail,
                    fn (ShippingRule $record): bool => $record->shippingMethods->isNotEmpty(),
                ),
                $this->makeInlineDeleteAction(
                    fn (ShippingRule $record): bool => $record->shippingMethods->isNotEmpty(),
                ),
                Action::make('edit_global')
                    ->label('Edit on Shipping Rules')
                    ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                    ->color('gray')
                    ->url(fn (ShippingRule $record): string => ShippingRuleResource::getUrl('edit', ['record' => $record]))
                    ->visible(fn (ShippingRule $record): bool => $record->shippingMethods->isEmpty()
                        && $this->canUpdateRule($record)),
                $this->makeReadOnlyViewAction(),
            ])
            ->emptyStateHeading('No Guardrails & Options')
            ->emptyStateDescription('No guardrails currently apply to this shipping method.');
    }
}
