<?php

namespace App\Filament\Resources\ShippingRules\Tables;

use App\Models\ShippingRule;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Guardrails & Options and Service Routing rules list
 * (shipping-rules-redesign PRD decision 2 & 4).
 *
 * Guardrails & Options apply cumulatively regardless of order (non-reorderable).
 * On the Service Routing tab, Prefer and Require rules share one drag-to-reorder
 * priority list, and Also rate-shop rules render cleanly separated below as a
 * non-reorderable additive section.
 */
class ShippingRulesTable
{
    public const UNREADABLE_CONDITIONS = "Can't be checked — delete or rebuild";

    public const GUARDRAILS_TAB = 'guardrails';

    public const ROUTING_TAB = 'routing';

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with([
                    'shippingMethods',
                    'clients',
                    'actions.targetServices.carrier',
                    'actions.targetCarriers',
                    'actions.targetSpecialServices',
                ])
                ->scopes(['inListOrder']))
            ->reorderable('priority', fn (HasTable $livewire): bool => ($livewire->activeTab ?? null) === self::ROUTING_TAB)
            ->heading(fn (HasTable $livewire): ?string => ($livewire->activeTab ?? null) === self::ROUTING_TAB
                ? 'Prefer & Require (priority order)'
                : null)
            ->description(fn (HasTable $livewire): string => ($livewire->activeTab ?? null) === self::ROUTING_TAB
                ? 'Matching Prefer and Require rules run top to bottom in priority order. Drag to reorder.'
                : 'Every matching Guardrails & Options rule applies. Order does not matter.')
            ->columns(self::columns(withEnabledToggle: true))
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    /**
     * The rule columns, shared with a method's "Rules that apply here" list,
     * which leaves the scope out of each sentence.
     *
     * @return array<int, Column>
     */
    public static function columns(bool $withEnabledToggle, bool $withScope = true): array
    {
        $unreadable = fn (ShippingRule $record): bool => $record->hasUnreadableConditions() || $record->hasUnreadableActions();

        return array_filter([
            TextColumn::make('name')
                ->searchable(),
            TextColumn::make('sentence')
                ->label('Rule')
                ->state(fn (ShippingRule $record): string => $record->sentence($withScope))
                ->description(fn (ShippingRule $record): ?string => $unreadable($record) ? self::UNREADABLE_CONDITIONS : null)
                ->color(fn (ShippingRule $record): ?string => $unreadable($record) ? 'danger' : null)
                ->wrap(),
            // An editable column never asks the policy, so it asks here.
            $withEnabledToggle
                ? ToggleColumn::make('enabled')
                    ->disabled(fn (ShippingRule $record): bool => ! (auth()->user()?->can('update', $record) ?? false))
                : null,
        ]);
    }
}
