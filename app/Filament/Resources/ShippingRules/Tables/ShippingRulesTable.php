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
 * Every rule, each as one sentence (`shipping-rules/09` decision 3), sorted by
 * action in the order they apply, then by name. Priority orders Try first
 * rules only, so only they are reordered, on their own tab (decision 4).
 */
class ShippingRulesTable
{
    public const UNREADABLE_CONDITIONS = "Can't be checked — delete or rebuild";

    /** The list page's tab where Try first rules are put in order. */
    public const TRY_FIRST_TAB = 'try_first';

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with(['shippingMethods', 'clients', 'targetServices.carrier', 'targetCarriers'])
                ->scopes(['inListOrder']))
            ->reorderable('priority', fn (HasTable $livewire): bool => ($livewire->activeTab ?? null) === self::TRY_FIRST_TAB)
            ->description(fn (HasTable $livewire): string => ($livewire->activeTab ?? null) === self::TRY_FIRST_TAB
                ? 'Of the matching Try first rules, only the highest in this order counts. Drag them to change it.'
                : 'Every matching Never use, Don\'t buy automatically, Hold for a person and Also compare rule applies. Of the matching Try first rules, only the first in their order counts: set it on the Try first tab.')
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
        return array_filter([
            TextColumn::make('name')
                ->searchable(),
            TextColumn::make('sentence')
                ->label('Rule')
                ->state(fn (ShippingRule $record): string => $record->sentence($withScope))
                ->description(fn (ShippingRule $record): ?string => $record->conditionList() === null ? self::UNREADABLE_CONDITIONS : null)
                ->color(fn (ShippingRule $record): ?string => $record->conditionList() === null ? 'danger' : null)
                ->wrap(),
            // An editable column never asks the policy, so it asks here.
            $withEnabledToggle
                ? ToggleColumn::make('enabled')
                    ->disabled(fn (ShippingRule $record): bool => ! (auth()->user()?->can('update', $record) ?? false))
                : null,
        ]);
    }
}
