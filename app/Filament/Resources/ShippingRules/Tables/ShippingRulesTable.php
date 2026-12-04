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
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Guardrails & Options rules list (Service Routing tab arrives in slice 02).
 *
 * Every matching Guardrail rule applies regardless of order, so there is no
 * drag-to-reorder here. Admin edit / Manager read-only policy checks stay
 * intact.
 */
class ShippingRulesTable
{
    public const UNREADABLE_CONDITIONS = "Can't be checked — delete or rebuild";

    public const GUARDRAILS_TAB = 'guardrails';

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
            ->description('Every matching Guardrails & Options rule applies. Order does not matter.')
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
