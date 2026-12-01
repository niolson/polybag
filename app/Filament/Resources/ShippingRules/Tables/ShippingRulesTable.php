<?php

namespace App\Filament\Resources\ShippingRules\Tables;

use App\Filament\Resources\ShippingRules\Schemas\ShippingRuleForm;
use App\Models\ShippingRule;
use App\Services\ShippingRules\ShippingRuleConditions;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;

/**
 * Every rule in one priority order (shipping-rules PRD decision 6). Priority
 * orders Prefer rules only; every matching exclusion applies.
 */
class ShippingRulesTable
{
    public const UNREADABLE_CONDITIONS = "Can't be checked — delete or rebuild";

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['shippingMethods', 'clients', 'targetServices.carrier', 'targetCarriers']))
            ->reorderable('priority')
            ->defaultSort('priority')
            ->description('Every matching Don\'t offer and Don\'t auto-buy rule applies. Of the matching Prefer rules, only the highest in this list counts.')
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
     * The rule columns, shared with a method's "Rules that apply here" list.
     *
     * @return array<int, Column>
     */
    public static function columns(bool $withEnabledToggle): array
    {
        return array_filter([
            TextColumn::make('name')
                ->searchable(),
            TextColumn::make('shippingMethods.name')
                ->label('Methods')
                ->badge()
                ->placeholder('All methods'),
            TextColumn::make('clients.name')
                ->label('Clients')
                ->badge()
                ->placeholder('All clients')
                ->visible(fn (): bool => ShippingRuleForm::multiClientEnabled()),
            TextColumn::make('action')
                ->badge(),
            TextColumn::make('targets')
                ->label('Targets')
                ->state(fn (ShippingRule $record): string => $record->describeTargets())
                ->wrap(),
            TextColumn::make('conditions_summary')
                ->label('Conditions')
                ->state(fn (ShippingRule $record): ?string => $record->conditionList() === null
                    ? self::UNREADABLE_CONDITIONS
                    : app(ShippingRuleConditions::class)->summarize($record->conditionList()))
                ->color(fn (ShippingRule $record): ?string => $record->conditionList() === null ? 'danger' : null)
                ->placeholder('Always')
                ->wrap(),
            // An editable column never asks the policy, so it asks here.
            $withEnabledToggle
                ? ToggleColumn::make('enabled')
                    ->disabled(fn (ShippingRule $record): bool => ! (auth()->user()?->can('update', $record) ?? false))
                : null,
        ]);
    }
}
