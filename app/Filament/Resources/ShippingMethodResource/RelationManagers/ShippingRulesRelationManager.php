<?php

namespace App\Filament\Resources\ShippingMethodResource\RelationManagers;

use App\Contracts\ShippingRuleCondition;
use App\Enums\ShippingRuleAction;
use App\Enums\ShippingRuleSource;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\ShippingMethod;
use App\Models\ShippingRule;
use App\Services\PostageSources\MethodSourceAllowance;
use App\Services\SettingsService;
use App\Services\ShippingRules\ShippingRuleConditions;
use Filament\Actions;
use Filament\Forms;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Collection;

class ShippingRulesRelationManager extends RelationManager
{
    private const UNREADABLE_CONDITIONS = "Can't be checked — delete or rebuild";

    protected static string $relationship = 'shippingRules';

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Forms\Components\TextInput::make('name')
                    ->required()
                    ->maxLength(255),
                Forms\Components\Select::make('action')
                    ->options(ShippingRuleAction::class)
                    ->required()
                    ->live()
                    ->afterStateUpdated(function (Set $set): void {
                        $set('source', null);
                        $set('carrier_id', null);
                        $set('any_service', false);
                    }),
                Forms\Components\Select::make('source')
                    ->helperText('Where a Use rule buys, or which purchases an Exclude rule matches. A Use rule picks within what this method allows.')
                    ->options(fn (Get $get): array => $this->sourceOptions(self::actionFrom($get)))
                    ->required()
                    ->live()
                    ->afterStateUpdated(function (Set $set): void {
                        $set('carrier_service_id', null);
                        $set('any_service', false);
                    }),
                Forms\Components\Select::make('carrier_id')
                    ->label('Carrier')
                    ->helperText('Matches every offer this carrier carries, including services nobody has mapped.')
                    ->options(fn (): array => Carrier::query()->orderBy('name')->get()->mapWithKeys(fn (Carrier $carrier): array => [$carrier->id => $carrier->label()])->all())
                    ->searchable()
                    ->live()
                    // A rate has one carrier, so a service of another carrier
                    // would leave the rule matching nothing.
                    ->afterStateUpdated(function (Get $get, Set $set, mixed $state): void {
                        $serviceId = $get('carrier_service_id');

                        if ($state !== null && $serviceId !== null && (int) CarrierService::whereKey($serviceId)->value('carrier_id') !== (int) $state) {
                            $set('carrier_service_id', null);
                        }
                    })
                    ->visible(fn (Get $get): bool => self::actionFrom($get) === ShippingRuleAction::ExcludeService)
                    // An Exclude rule must name something: with any source and
                    // any service, the carrier is all that is left.
                    ->required(fn (Get $get): bool => self::sourceFrom($get) === ShippingRuleSource::Any && (bool) $get('any_service')),
                Forms\Components\Toggle::make('any_service')
                    ->label(fn (Get $get): string => self::actionFrom($get) === ShippingRuleAction::UseService && self::sourceFrom($get) === ShippingRuleSource::Shopify
                        ? "Shopify's choice (auto)"
                        : 'Any service')
                    ->live()
                    ->visible(fn (Get $get): bool => $this->allowsAnyService(self::actionFrom($get), self::sourceFrom($get))),
                Forms\Components\Select::make('carrier_service_id')
                    ->label('Service')
                    ->options(fn (Get $get): array => $this->serviceOptions(self::actionFrom($get), self::sourceFrom($get), self::carrierIdFrom($get)))
                    ->searchable()
                    ->hidden(fn (Get $get): bool => (bool) $get('any_service'))
                    ->required(fn (Get $get): bool => ! $get('any_service')),
                Forms\Components\Select::make('client_id')
                    ->label('Client')
                    ->helperText('A rule for one client applies only to its shipments.')
                    ->relationship('client', 'name', fn ($query) => $query->orderBy('name'))
                    ->placeholder('All clients')
                    ->searchable()
                    ->preload()
                    ->visible(fn (): bool => self::multiClientEnabled()),
                Forms\Components\Toggle::make('enabled')
                    ->default(true),
                Builder::make('conditions')
                    ->blocks(self::conditionBlocks())
                    ->helperText(fn (?ShippingRule $record): ?string => self::hasUnreadableConditions($record)
                        ? "This rule's saved conditions can't be checked, so automation declines while it is in scope. Add its conditions again, or delete the rule."
                        : null)
                    // Saving an unreadable rule with no conditions would turn
                    // it into one that matches every shipment.
                    ->rule(fn (?ShippingRule $record): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($record): void {
                        if (self::hasUnreadableConditions($record) && blank($value)) {
                            $fail("Add this rule's conditions again before saving, or delete the rule.");
                        }
                    })
                    ->blockNumbers(false)
                    ->collapsible()
                    ->columnSpanFull(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->reorderable('priority')
            ->defaultSort('priority')
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->searchable(),
                Tables\Columns\TextColumn::make('action')
                    ->badge(),
                Tables\Columns\TextColumn::make('target')
                    ->label('Source and Service')
                    ->state(fn (ShippingRule $record): string => $record->describeTarget()),
                Tables\Columns\TextColumn::make('client.name')
                    ->label('Client')
                    ->placeholder('All clients')
                    ->visible(fn (): bool => self::multiClientEnabled()),
                // An editable column never asks the policy, and the View page's
                // read-only relation managers do not disable it either.
                Tables\Columns\ToggleColumn::make('enabled')
                    ->disabled(fn (ShippingRule $record): bool => ! (auth()->user()?->can('update', $record) ?? false)),
                Tables\Columns\TextColumn::make('conditions_summary')
                    ->label('Conditions')
                    ->getStateUsing(fn (ShippingRule $record): ?string => $record->conditionList() === null
                        ? self::UNREADABLE_CONDITIONS
                        : app(ShippingRuleConditions::class)->summarize($record->conditionList()))
                    ->color(fn (ShippingRule $record): ?string => $record->conditionList() === null ? 'danger' : null)
                    ->placeholder('Always'),
            ])
            ->headerActions([
                Actions\CreateAction::make()
                    ->mutateDataUsing(fn (array $data): array => $this->normalizeTarget($data))
                    ->slideOver(),
            ])
            ->recordActions([
                Actions\EditAction::make()
                    ->mutateRecordDataUsing(fn (array $data, ShippingRule $record): array => [
                        ...$data,
                        'conditions' => $record->conditionList() ?? [],
                    ])
                    ->mutateDataUsing(fn (array $data): array => $this->normalizeTarget($data))
                    ->slideOver(),
                Actions\DeleteAction::make(),
            ])
            ->groupedBulkActions([
                Actions\DeleteBulkAction::make(),
            ]);
    }

    /**
     * Clear what the chosen action and source cannot say, so a field hidden
     * after it was filled is never saved, and store the Builder's list of
     * conditions in the shape rules keep it.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function normalizeTarget(array $data): array
    {
        $action = self::asAction($data['action'] ?? null);
        $source = self::asSource($data['source'] ?? null);

        $data['any_service'] = $this->allowsAnyService($action, $source) && ($data['any_service'] ?? false);

        if ($data['any_service']) {
            $data['carrier_service_id'] = null;
        }

        if ($action !== ShippingRuleAction::ExcludeService) {
            $data['carrier_id'] = null;
        }

        $data['conditions'] = ShippingRule::allOf(is_array($data['conditions'] ?? null) ? $data['conditions'] : []);

        return $data;
    }

    /**
     * @return array<string, string>
     */
    private function sourceOptions(?ShippingRuleAction $action): array
    {
        if ($action === null) {
            return [];
        }

        return collect(app(MethodSourceAllowance::class)->ruleSourcesFor($this->method(), $action))
            ->mapWithKeys(fn (ShippingRuleSource $source): array => [$source->value => $source->getLabel()])
            ->all();
    }

    /**
     * A *Use* rule picks within what the method allows, so it is offered only
     * the method's services. An *Exclude* rule narrows rather than grants, so
     * it is offered the whole catalog: under *any service*, it is how a method
     * refuses a service it never listed.
     *
     * @return array<int, string>
     */
    private function serviceOptions(?ShippingRuleAction $action, ?ShippingRuleSource $source, ?int $carrierId): array
    {
        $services = $action === ShippingRuleAction::ExcludeService
            ? CarrierService::query()->with('carrier')->get()->sortBy(fn (CarrierService $service): string => "{$service->carrier->label()} {$service->name}")
            : app(MethodSourceAllowance::class)->serviceOptionsFor($this->method(), $source);

        return $services
            ->when($carrierId !== null, fn (Collection $services): Collection => $services->where('carrier_id', $carrierId))
            ->mapWithKeys(fn (CarrierService $service): array => [$service->id => "{$service->carrier->label()} — {$service->name}"])
            ->all();
    }

    private function method(): ShippingMethod
    {
        /** @var ShippingMethod */
        return $this->getOwnerRecord();
    }

    /**
     * An *Exclude* rule may leave the service open. A *Use* rule may only for
     * Amazon Buy Shipping, whose services are discovered per quote, or for
     * Shopify when this method allows its own choice (`auto`).
     */
    private function allowsAnyService(?ShippingRuleAction $action, ?ShippingRuleSource $source): bool
    {
        return $action === ShippingRuleAction::ExcludeService
            || ($action === ShippingRuleAction::UseService && app(MethodSourceAllowance::class)->allowsAnyServiceFor($this->method(), $source));
    }

    private static function hasUnreadableConditions(?ShippingRule $record): bool
    {
        return $record !== null && $record->conditionList() === null;
    }

    private static function multiClientEnabled(): bool
    {
        return (bool) app(SettingsService::class)->get('multi_client_enabled', false);
    }

    private static function actionFrom(Get $get): ?ShippingRuleAction
    {
        return self::asAction($get('action'));
    }

    /**
     * The carrier an *Exclude* rule names; a *Use* rule names none.
     */
    private static function carrierIdFrom(Get $get): ?int
    {
        $carrierId = $get('carrier_id');

        return self::actionFrom($get) === ShippingRuleAction::ExcludeService && filled($carrierId) ? (int) $carrierId : null;
    }

    private static function sourceFrom(Get $get): ?ShippingRuleSource
    {
        return self::asSource($get('source'));
    }

    private static function asAction(mixed $action): ?ShippingRuleAction
    {
        return $action instanceof ShippingRuleAction ? $action : ShippingRuleAction::tryFrom((string) $action);
    }

    private static function asSource(mixed $source): ?ShippingRuleSource
    {
        return $source instanceof ShippingRuleSource ? $source : ShippingRuleSource::tryFrom((string) $source);
    }

    /**
     * One Builder block per registered condition. An unavailable condition
     * leaves the picker (`maxItems(0)`) but a rule that holds it still renders
     * and saves it.
     *
     * @return list<Block>
     */
    public static function conditionBlocks(): array
    {
        return array_map(
            fn (ShippingRuleCondition $condition): Block => Block::make($condition->key())
                ->label(fn (?array $state): string => $state === null
                    ? $condition->label()
                    : ($condition->summarize($state) ?? $condition->label()))
                ->icon($condition->icon())
                ->maxItems(fn (): ?int => $condition->isAvailable() ? null : 0)
                ->schema($condition->formSchema()),
            app(ShippingRuleConditions::class)->all(),
        );
    }
}
