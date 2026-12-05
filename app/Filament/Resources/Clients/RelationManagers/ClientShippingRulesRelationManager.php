<?php

namespace App\Filament\Resources\Clients\RelationManagers;

use App\Enums\ShippingRuleGroup;
use App\Filament\Resources\ShippingRules\ShippingRuleResource;
use App\Filament\Resources\ShippingRules\Tables\ShippingRulesTable;
use App\Models\Client;
use App\Models\ShippingRule;
use App\Services\SettingsService;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Read-only list of shipping rules scoped to this client (multi-client mode
 * only), with an Admin-only shortcut to create a rule pre-filled with this
 * client (`shipping-rules-redesign/04`).
 */
class ClientShippingRulesRelationManager extends RelationManager
{
    protected static string $relationship = 'shippingRules';

    protected static ?string $title = 'Shipping Rules';

    public function isReadOnly(): bool
    {
        return true;
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return (bool) app(SettingsService::class)->get('multi_client_enabled', false)
            && (auth()->user()?->can('viewAny', ShippingRule::class) ?? false);
    }

    public function table(Table $table): Table
    {
        $unreadable = fn (ShippingRule $record): bool => $record->hasUnreadableConditions() || $record->hasUnreadableActions();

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
            ->description('Rules scoped to this client. Global rules applying to all clients are managed on the Shipping Rules page.')
            ->recordUrl(fn (ShippingRule $record): string => self::urlFor($record))
            ->paginated(false)
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('group')
                    ->label('Type')
                    ->badge()
                    ->formatStateUsing(fn (ShippingRuleGroup $state): string => $state->getLabel())
                    ->color(fn (ShippingRuleGroup $state): string => $state === ShippingRuleGroup::Routing ? 'info' : 'gray'),
                TextColumn::make('sentence')
                    ->label('Rule')
                    ->state(fn (ShippingRule $record): string => $record->sentence(withScope: false))
                    ->description(fn (ShippingRule $record): ?string => $unreadable($record) ? ShippingRulesTable::UNREADABLE_CONDITIONS : null)
                    ->color(fn (ShippingRule $record): ?string => $unreadable($record) ? 'danger' : null)
                    ->wrap(),
                TextColumn::make('methods')
                    ->label('Methods')
                    ->state(fn (ShippingRule $record): string => $record->shippingMethods->isEmpty()
                        ? 'All methods'
                        : $record->shippingMethods->sortBy('name')->pluck('name')->join(', '))
                    ->badge()
                    ->color(fn (ShippingRule $record): string => $record->shippingMethods->isEmpty() ? 'gray' : 'primary'),
                IconColumn::make('enabled')
                    ->boolean(),
            ])
            ->headerActions([
                Action::make('add_rule_for_client')
                    ->label(fn (): string => "Add rule for {$this->client()->name}")
                    ->icon(Heroicon::OutlinedPlus)
                    ->url(fn (): string => ShippingRuleResource::getUrl('create', ['client' => $this->client()->getKey()]))
                    ->visible(fn (): bool => auth()->user()?->can('create', ShippingRule::class) ?? false),
            ])
            ->recordActions([
                Action::make('edit')
                    ->label('Edit')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->url(fn (ShippingRule $record): string => ShippingRuleResource::getUrl('edit', ['record' => $record]))
                    ->visible(fn (ShippingRule $record): bool => auth()->user()?->can('update', $record) ?? false),
                Action::make('view')
                    ->label('View')
                    ->icon(Heroicon::OutlinedEye)
                    ->color('gray')
                    ->url(fn (ShippingRule $record): string => ShippingRuleResource::getUrl('view', ['record' => $record]))
                    ->visible(fn (ShippingRule $record): bool => ! (auth()->user()?->can('update', $record) ?? false)
                        && (auth()->user()?->can('view', $record) ?? false)),
            ])
            ->emptyStateHeading('No rules scoped to this client')
            ->emptyStateDescription('No shipping rules specifically target this client.');
    }

    private static function urlFor(ShippingRule $rule): string
    {
        return ShippingRuleResource::getUrl(
            auth()->user()?->can('update', $rule) ? 'edit' : 'view',
            ['record' => $rule],
        );
    }

    private function client(): Client
    {
        /** @var Client */
        return $this->getOwnerRecord();
    }
}
