<?php

namespace App\Filament\Resources\ShippingMethodResource\Widgets;

use App\Enums\ShippingRuleGroup;
use App\Models\ShippingRule;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Service Routing (Prefer & Require) section of a Shipping Method's Automation
 * Playbook, with inline create, edit, toggle, delete, and drag-to-reorder
 * priority for Admins.
 */
class MethodRoutingRulesTable extends AbstractMethodRuleTable
{
    public function table(Table $table): Table
    {
        return $table
            ->heading('2. Service Routing — Prefer & Require')
            ->description(fn (): string => $this->canReorderRules()
                ? 'Matching Prefer and Require rules run top to bottom in priority order. Drag to reorder, or add an Also rate-shop rule to widen rate shopping.'
                : 'Matching Prefer and Require rules run top to bottom in priority order.')
            ->query(
                ShippingRule::query()
                    ->prioritizedRouting()
                    ->whereHas('shippingMethods', fn (Builder $query) => $query->whereKey($this->shippingMethodId))
                    ->with([
                        'shippingMethods',
                        'clients',
                        'actions.targetServices.carrier',
                        'actions.targetCarriers',
                        'actions.targetSpecialServices',
                    ])
                    ->orderBy('priority')
                    ->orderBy('id')
            )
            ->reorderable('priority', fn (): bool => $this->canReorderRules())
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
            ->headerActions([
                $this->makeInlineCreateAction(
                    ShippingRuleGroup::Routing,
                    'add_routing_rule',
                    'Add routing rule',
                ),
            ])
            ->recordActions([
                $this->makeInlineEditAction(ShippingRuleGroup::Routing),
                $this->makeInlineDeleteAction(),
                $this->makeReadOnlyViewAction(),
            ])
            ->emptyStateHeading('No Prefer or Require rules')
            ->emptyStateDescription('Matching packages go straight to rate shopping unless a Prefer or Require rule applies.');
    }

    /**
     * Reorder this method's Prefer and Require rules while preserving the
     * relative order of unrelated methods' rules in the shared priority list.
     *
     * @param  array<int|string, int|string>  $order
     */
    #[Exposed]
    public function reorderTable(array $order, int|string|null $draggedRecordKey = null): void
    {
        if (! $this->canReorderRules()) {
            return;
        }

        $allowedIds = ShippingRule::query()
            ->prioritizedRouting()
            ->whereHas('shippingMethods', fn (Builder $query) => $query->whereKey($this->shippingMethodId))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $reorderedSubset = array_values(array_unique(array_filter(
            array_map(fn (int|string $id): int => (int) $id, array_values($order)),
            fn (int $id): bool => in_array($id, $allowedIds, true),
        )));

        if ($reorderedSubset === []) {
            return;
        }

        $globalIds = ShippingRule::query()
            ->prioritizedRouting()
            ->orderBy('priority')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $subsetIndex = 0;
        $mergedGlobal = [];

        foreach ($globalIds as $globalId) {
            if (in_array($globalId, $reorderedSubset, true)) {
                $mergedGlobal[] = $reorderedSubset[$subsetIndex++];
            } else {
                $mergedGlobal[] = $globalId;
            }
        }

        DB::transaction(function () use ($mergedGlobal): void {
            foreach ($mergedGlobal as $index => $ruleId) {
                ShippingRule::query()
                    ->whereKey($ruleId)
                    ->update(['priority' => $index + 1]);
            }
        });

        $this->dispatch('shipping-rules-updated');
    }
}
