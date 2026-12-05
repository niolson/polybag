<?php

namespace App\Filament\Resources\ShippingRules\Schemas;

use App\Contracts\ShippingRuleCondition;
use App\Enums\ShippingRuleBlockScope;
use App\Enums\ShippingRuleGroup;
use App\Enums\ShippingRuleSoldThrough;
use App\Enums\SpecialServiceMode;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\Client;
use App\Models\ShippingMethod;
use App\Models\ShippingRule;
use App\Models\ShippingRuleAction;
use App\Models\SpecialService;
use App\Services\SettingsService;
use App\Services\ShippingRules\Actions\AddSpecialServiceAction;
use App\Services\ShippingRules\Actions\AlsoRateShopAction;
use App\Services\ShippingRules\Actions\BlockAction;
use App\Services\ShippingRules\Actions\HoldForPersonAction;
use App\Services\ShippingRules\Actions\PreferAction;
use App\Services\ShippingRules\Actions\PriceLimitAction;
use App\Services\ShippingRules\Actions\RequireAction;
use App\Services\ShippingRules\ShippingRuleActions;
use App\Services\ShippingRules\ShippingRuleConditions;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * When → Then shipping rule authoring form (shipping-rules-redesign PRD decision 4):
 *
 * 1. Rule type: Policies (cumulative, multi-action, optional methods)
 *    vs. Service Routing (single-action, ≥1 shipping method required).
 * 2. When: scope (shipping methods, clients), Match all / any, condition blocks.
 * 3. Then: action repeater for Policies (1+ actions) or single action for Routing.
 * 4. Summary & Name: live plain-English sentence, auto-suggested editable name, enabled toggle.
 */
class ShippingRuleForm
{
    public static function configure(
        Schema $schema,
        ?ShippingRuleGroup $lockedGroup = null,
        ?int $defaultMethodId = null,
    ): Schema {
        return $schema
            ->components([
                $lockedGroup !== null
                    ? Hidden::make('group')
                        ->default($lockedGroup->value)
                    : Section::make('Rule type')
                        ->schema([
                            ToggleButtons::make('group')
                                ->label('Rule type')
                                ->hiddenLabel()
                                ->options(collect(ShippingRuleGroup::cases())
                                    ->mapWithKeys(fn (ShippingRuleGroup $group): array => [$group->value => $group->getLabel()])
                                    ->all())
                                ->tooltips(collect(ShippingRuleGroup::cases())
                                    ->mapWithKeys(fn (ShippingRuleGroup $group): array => [$group->value => $group->getDescription()])
                                    ->all())
                                ->default(ShippingRuleGroup::Guardrail->value)
                                ->inline()
                                ->live()
                                ->required()
                                ->helperText(fn (Get $get): string => self::groupFrom($get('group'))->getDescription())
                                ->afterStateUpdated(function (Set $set, Get $get, ?string $state): void {
                                    $targetGroup = self::groupFrom($state);
                                    $registry = app(ShippingRuleActions::class);
                                    $current = is_array($get('actions')) ? array_values($get('actions')) : [];

                                    $allValidForGroup = $current !== []
                                        && ($targetGroup->allowsMultipleActions() || count($current) === 1)
                                        && collect($current)->every(function (mixed $item) use ($registry, $targetGroup): bool {
                                            $type = is_array($item) ? (string) ($item['type'] ?? '') : '';

                                            return $type !== '' && $registry->find($type)?->group() === $targetGroup;
                                        });

                                    if (! $allValidForGroup) {
                                        $set('actions', [['type' => null]]);
                                    }
                                }),
                        ])
                        ->columnSpanFull(),
                Section::make('When')
                    ->description('Choose which packages this rule applies to.')
                    ->schema([
                        Select::make('shippingMethods')
                            ->label('Shipping methods')
                            ->relationship('shippingMethods', 'name', fn (EloquentBuilder $query) => $query->orderBy('name'))
                            ->multiple()
                            ->preload()
                            ->live()
                            ->when(
                                $defaultMethodId !== null,
                                fn (Select $select): Select => $select->default([$defaultMethodId]),
                            )
                            ->required(fn (Get $get): bool => self::groupFrom($get('group'))->requiresShippingMethod())
                            ->validationMessages([
                                'required' => 'Service Routing rules must apply to at least one shipping method.',
                            ])
                            ->placeholder(fn (Get $get): string => self::groupFrom($get('group'))->requiresShippingMethod()
                                ? 'Select at least one shipping method'
                                : 'All methods')
                            ->helperText(fn (Get $get): string => self::groupFrom($get('group'))->requiresShippingMethod()
                                ? 'Required for Service Routing. Choose at least one shipping method this rule applies to.'
                                : 'Optional for policies. Leave blank to apply to every shipping method, including ones added later.'),
                        Select::make('clients')
                            ->relationship('clients', 'name', fn (EloquentBuilder $query) => $query->orderBy('name'))
                            ->multiple()
                            ->preload()
                            ->live()
                            ->placeholder('All clients')
                            ->helperText('Leave blank to apply to every client.')
                            ->visible(fn (): bool => self::multiClientEnabled()),
                        ToggleButtons::make('condition_match')
                            ->label('Match')
                            ->options([
                                'all' => 'All conditions',
                                'any' => 'Any condition',
                            ])
                            ->default('all')
                            ->inline()
                            ->live()
                            ->required(),
                        Builder::make('conditions')
                            ->label('Conditions')
                            ->blocks(self::conditionBlocks())
                            ->live()
                            ->helperText(fn (?ShippingRule $record, Get $get): string => self::hasUnreadableConditions($record)
                                ? "This rule's saved conditions can't be checked, so automation declines while it is in scope. Add its conditions again, or delete the rule."
                                : ($get('condition_match') === 'any'
                                    ? 'At least one condition must match. With none, the rule applies to every shipment in its scope.'
                                    : 'Every condition must match. With none, the rule applies to every shipment in its scope.'))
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
                    ])
                    ->columnSpanFull(),
                Section::make('Then')
                    ->description(fn (Get $get): string => self::groupFrom($get('group'))->allowsMultipleActions()
                        ? 'Choose one or more policy actions to apply when a package matches.'
                        : 'Choose one Service Routing action to apply when a package matches.')
                    ->schema([
                        Repeater::make('actions')
                            ->label(fn (Get $get): string => self::groupFrom($get('group'))->allowsMultipleActions() ? 'Actions' : 'Action')
                            ->addActionLabel('Add action')
                            ->minItems(1)
                            ->maxItems(fn (Get $get): ?int => self::groupFrom($get('group'))->allowsMultipleActions() ? null : 1)
                            ->addable(fn (Get $get): bool => self::groupFrom($get('group'))->allowsMultipleActions())
                            ->deletable(fn (Get $get): bool => self::groupFrom($get('group'))->allowsMultipleActions())
                            ->defaultItems(1)
                            ->reorderable(false)
                            ->live()
                            ->helperText(fn (?ShippingRule $record): ?string => $record?->hasUnreadableActions()
                                ? "This rule's saved actions can't be checked, so automation declines while it is in scope. Configure valid actions below, or delete the rule."
                                : null)
                            ->schema([
                                Select::make('type')
                                    ->label('Action')
                                    ->options(fn (Get $get): array => app(ShippingRuleActions::class)->optionsForGroup(self::groupFrom($get('../../group'))))
                                    ->required()
                                    ->live()
                                    ->afterStateUpdated(function (Select $component): void {
                                        foreach ($component->getContainer()->getComponents(withHidden: true) as $sibling) {
                                            if ($sibling instanceof Group) {
                                                $sibling->getChildSchema()->fill();
                                            }
                                        }
                                    })
                                    ->helperText(fn (Get $get): ?string => app(ShippingRuleActions::class)->find((string) $get('type'))?->description())
                                    ->rule(fn (Get $get): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($get): void {
                                        $type = (string) $value;
                                        $expectedGroup = self::groupFrom($get('../../group'));
                                        $handler = app(ShippingRuleActions::class)->find($type);

                                        if ($handler === null) {
                                            $fail('Choose a valid action.');

                                            return;
                                        }

                                        if ($handler->group() !== $expectedGroup) {
                                            $fail("“{$handler->label()}” is not a {$expectedGroup->getLabel()} action.");

                                            return;
                                        }

                                        // Price limit's own TextInput reports numeric/decimal issues directly.
                                        if ($type === PriceLimitAction::KEY) {
                                            $price = $get('price_limit');

                                            if (blank($price) || ! is_numeric($price) || (float) $price <= 0) {
                                                return;
                                            }
                                        }

                                        $normalized = self::normalizeActionItem([
                                            'type' => $type,
                                            'price_limit' => $get('price_limit'),
                                            'applies_to' => $get('applies_to'),
                                            'sold_through' => $get('sold_through'),
                                            'shopify_auto' => $get('shopify_auto'),
                                            'mode' => $get('mode'),
                                            'target_service_ids' => $get('target_service_ids'),
                                            'target_carrier_ids' => $get('target_carrier_ids'),
                                            'target_special_service_id' => $get('target_special_service_id'),
                                        ]);

                                        $problem = $handler->validate($normalized['config'], [
                                            'carrier_service_ids' => $normalized['carrier_service_ids'],
                                            'carrier_ids' => $normalized['carrier_ids'],
                                            'special_service_ids' => $normalized['special_service_ids'],
                                        ]);

                                        if ($problem !== null) {
                                            $fail($problem);
                                        }
                                    }),
                                Group::make()
                                    ->schema(fn (Get $get): array => app(ShippingRuleActions::class)->find((string) $get('type'))?->formSchema() ?? []),
                            ])
                            ->columnSpanFull(),
                    ])
                    ->columnSpanFull(),
                Section::make('Summary & Name')
                    ->schema([
                        TextEntry::make('live_summary')
                            ->label('Live summary')
                            ->state(fn (Get $get): string => self::liveSummary($get))
                            ->columnSpanFull(),
                        TextInput::make('name')
                            ->label('Rule name')
                            ->maxLength(255)
                            ->placeholder(fn (Get $get): string => self::suggestedNameFromGet($get))
                            ->helperText('Optional — leave blank to auto-name from the summary above. Decline reasons name the rule.'),
                        Toggle::make('enabled')
                            ->default(true),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    /**
     * Hydrate the stored rule into form state (`condition_match`, `conditions`,
     * and the `actions` repeater array).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function hydrate(array $data, ShippingRule $record): array
    {
        $record->loadMissing(['actions.targetServices', 'actions.targetCarriers', 'actions.targetSpecialServices']);
        $registry = app(ShippingRuleActions::class);

        $actions = [];

        foreach ($record->actions as $action) {
            $item = ['type' => $action->type];

            // Keep unregistered actions visible in the repeater so validation
            // fails explicitly instead of silently dropping them on save.
            if ($registry->find((string) $action->type) === null) {
                $actions[] = $item;

                continue;
            }

            if ($action->type === PriceLimitAction::KEY) {
                $limit = $action->configValue('price_limit');
                $item['price_limit'] = is_numeric($limit) ? number_format((float) $limit, 2, '.', '') : $limit;
                $item['sold_through'] = $action->configValue('sold_through', ShippingRuleSoldThrough::Any->value);
                $item['target_service_ids'] = $action->targetServices->pluck('id')->all();
                $item['target_carrier_ids'] = $action->targetCarriers->pluck('id')->all();
            } elseif ($action->type === BlockAction::KEY) {
                $item['applies_to'] = $action->configValue('applies_to', ShippingRuleBlockScope::Automation->value);
                $item['sold_through'] = $action->configValue('sold_through', ShippingRuleSoldThrough::Any->value);
                $item['target_service_ids'] = $action->targetServices->pluck('id')->all();
                $item['target_carrier_ids'] = $action->targetCarriers->pluck('id')->all();
            } elseif (in_array($action->type, [PreferAction::KEY, RequireAction::KEY], true)) {
                $shopifyAuto = $action->isShopifyAuto();
                $item['shopify_auto'] = $shopifyAuto;
                $item['sold_through'] = $action->configValue(
                    'sold_through',
                    $shopifyAuto ? ShippingRuleSoldThrough::Shopify->value : ShippingRuleSoldThrough::Any->value,
                );
                $item['target_service_ids'] = $action->targetServices->pluck('id')->all();
            } elseif ($action->type === AlsoRateShopAction::KEY) {
                $item['sold_through'] = $action->configValue('sold_through', ShippingRuleSoldThrough::Any->value);
                $item['target_service_ids'] = $action->targetServices->pluck('id')->all();
            } elseif ($action->type === AddSpecialServiceAction::KEY) {
                $item['mode'] = $action->configValue('mode', SpecialServiceMode::Required->value);
                $item['target_special_service_id'] = $action->targetSpecialServices->first()?->id;
            }

            $actions[] = $item;
        }

        return [
            ...$data,
            'group' => $record->group->value,
            'condition_match' => $record->conditionMatch() ?? 'all',
            'conditions' => $record->conditionList() ?? [],
            'actions' => $actions,
        ];
    }

    /**
     * Dehydrate form state into `shipping_rules` columns (without `actions` or
     * `condition_match`), auto-generating `name` when left blank.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $rawState  Optional full Livewire form state (including relationship fields for auto-naming)
     * @return array<string, mixed>
     */
    public static function dehydrate(array $data, array $rawState = [], ?ShippingRule $record = null): array
    {
        $match = ($data['condition_match'] ?? 'all') === 'any' ? 'any' : 'all';
        $conditions = is_array($data['conditions'] ?? null) ? $data['conditions'] : [];
        $group = $data['group'] ?? $record?->group->value ?? ShippingRuleGroup::Guardrail->value;

        $mergedState = [...$rawState, ...$data, 'group' => $group];
        $name = trim((string) ($data['name'] ?? ''));

        if ($name === '') {
            $name = self::ruleFromState($mergedState)->suggestedName();
        }

        unset($data['condition_match'], $data['actions']);

        return [
            ...$data,
            'name' => $name,
            'group' => $group,
            'conditions' => ShippingRule::conditionEnvelope($match, $conditions),
        ];
    }

    /**
     * Atomically create a rule with its method/client scopes and actions from
     * validated form data (used by inline modals on the Shipping Method Playbook).
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $rawState
     */
    public static function createFromFormData(array $data, array $rawState = []): ShippingRule
    {
        $actions = self::extractActions($data);
        $dehydrated = self::dehydrate($data, $rawState);

        $firstType = $actions[0]['type'] ?? null;

        if (($dehydrated['group'] ?? null) === ShippingRuleGroup::Routing->value
            && in_array($firstType, [PreferAction::KEY, RequireAction::KEY], true)) {
            $dehydrated['priority'] = ShippingRule::nextRoutingPriority();
        }

        $methodIds = self::ids($rawState['shippingMethods'] ?? $data['shippingMethods'] ?? []);
        $clientIds = self::multiClientEnabled()
            ? self::ids($rawState['clients'] ?? $data['clients'] ?? [])
            : null;

        return DB::transaction(function () use ($dehydrated, $methodIds, $clientIds, $actions): ShippingRule {
            /** @var ShippingRule $rule */
            $rule = ShippingRule::query()->create($dehydrated);
            $rule->syncShippingMethods($methodIds);

            if ($clientIds !== null) {
                $rule->clients()->sync($clientIds);
            }

            $rule->assertScopeIsValid();
            $rule->replaceActions($actions);

            return $rule;
        });
    }

    /**
     * Atomically update a rule with its method/client scopes and actions from
     * validated form data (used by inline modals on the Shipping Method Playbook).
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $rawState
     */
    public static function updateFromFormData(ShippingRule $record, array $data, array $rawState = []): ShippingRule
    {
        $wasPrioritized = $record->isPrioritizedRouting();
        $actions = self::extractActions($data);
        $dehydrated = self::dehydrate($data, $rawState, $record);

        $firstType = $actions[0]['type'] ?? null;
        $nowPrioritized = ($dehydrated['group'] ?? null) === ShippingRuleGroup::Routing->value
            && in_array($firstType, [PreferAction::KEY, RequireAction::KEY], true);

        if ($nowPrioritized && ! $wasPrioritized) {
            $dehydrated['priority'] = ShippingRule::nextRoutingPriority();
        }

        $methodIds = self::ids($rawState['shippingMethods'] ?? $data['shippingMethods'] ?? []);
        $clientIds = self::multiClientEnabled()
            ? self::ids($rawState['clients'] ?? $data['clients'] ?? [])
            : null;

        return DB::transaction(function () use ($record, $dehydrated, $methodIds, $clientIds, $actions): ShippingRule {
            $record->update($dehydrated);
            $record->syncShippingMethods($methodIds);

            if ($clientIds !== null) {
                $record->clients()->sync($clientIds);
            }

            $record->assertScopeIsValid();
            $record->replaceActions($actions);

            return $record;
        });
    }

    /**
     * Extract normalized action specs for {@see ShippingRule::replaceActions()}.
     *
     * @param  array<string, mixed>  $data
     * @return list<array{type: string, config: array<string, mixed>, carrier_service_ids: list<int>, carrier_ids: list<int>, special_service_ids: list<int>}>
     */
    public static function extractActions(array $data): array
    {
        $items = is_array($data['actions'] ?? null) ? array_values($data['actions']) : [];

        return array_map(self::normalizeActionItem(...), $items);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{type: string, config: array<string, mixed>, carrier_service_ids: list<int>, carrier_ids: list<int>, special_service_ids: list<int>}
     */
    public static function normalizeActionItem(array $item): array
    {
        $type = (string) ($item['type'] ?? '');

        if ($type === HoldForPersonAction::KEY) {
            return [
                'type' => $type,
                'config' => [],
                'carrier_service_ids' => [],
                'carrier_ids' => [],
                'special_service_ids' => [],
            ];
        }

        if ($type === PriceLimitAction::KEY) {
            $soldThrough = is_string($item['sold_through'] ?? null) && filled($item['sold_through'])
                ? $item['sold_through']
                : ShippingRuleSoldThrough::Any->value;
            $limit = $item['price_limit'] ?? null;

            return [
                'type' => $type,
                'config' => [
                    'price_limit' => is_numeric($limit) ? round((float) $limit, 2) : $limit,
                    'sold_through' => $soldThrough,
                ],
                'carrier_service_ids' => self::ids($item['target_service_ids'] ?? []),
                'carrier_ids' => self::ids($item['target_carrier_ids'] ?? []),
                'special_service_ids' => [],
            ];
        }

        if ($type === BlockAction::KEY) {
            $appliesTo = is_string($item['applies_to'] ?? null) && filled($item['applies_to'])
                ? $item['applies_to']
                : ShippingRuleBlockScope::Automation->value;
            $soldThrough = is_string($item['sold_through'] ?? null) && filled($item['sold_through'])
                ? $item['sold_through']
                : ShippingRuleSoldThrough::Any->value;

            return [
                'type' => $type,
                'config' => [
                    'applies_to' => $appliesTo,
                    'sold_through' => $soldThrough,
                ],
                'carrier_service_ids' => self::ids($item['target_service_ids'] ?? []),
                'carrier_ids' => self::ids($item['target_carrier_ids'] ?? []),
                'special_service_ids' => [],
            ];
        }

        if (in_array($type, [PreferAction::KEY, RequireAction::KEY], true)) {
            $shopifyAuto = (bool) ($item['shopify_auto'] ?? false);
            $soldThrough = $shopifyAuto
                ? ShippingRuleSoldThrough::Shopify->value
                : (is_string($item['sold_through'] ?? null) && filled($item['sold_through'])
                    ? $item['sold_through']
                    : ShippingRuleSoldThrough::Any->value);

            return [
                'type' => $type,
                'config' => [
                    'shopify_auto' => $shopifyAuto,
                    'sold_through' => $soldThrough,
                ],
                'carrier_service_ids' => $shopifyAuto ? [] : self::ids($item['target_service_ids'] ?? []),
                'carrier_ids' => [],
                'special_service_ids' => [],
            ];
        }

        if ($type === AlsoRateShopAction::KEY) {
            $soldThrough = is_string($item['sold_through'] ?? null) && filled($item['sold_through'])
                ? $item['sold_through']
                : ShippingRuleSoldThrough::Any->value;

            return [
                'type' => $type,
                'config' => [
                    'sold_through' => $soldThrough,
                ],
                'carrier_service_ids' => self::ids($item['target_service_ids'] ?? []),
                'carrier_ids' => [],
                'special_service_ids' => [],
            ];
        }

        if ($type === AddSpecialServiceAction::KEY) {
            $mode = is_string($item['mode'] ?? null) && filled($item['mode'])
                ? $item['mode']
                : SpecialServiceMode::Required->value;
            $specialServiceIds = filled($item['target_special_service_id'] ?? null)
                ? [(int) $item['target_special_service_id']]
                : [];

            return [
                'type' => $type,
                'config' => [
                    'mode' => $mode,
                ],
                'carrier_service_ids' => [],
                'carrier_ids' => [],
                'special_service_ids' => $specialServiceIds,
            ];
        }

        return [
            'type' => $type,
            'config' => [],
            'carrier_service_ids' => self::ids($item['target_service_ids'] ?? []),
            'carrier_ids' => self::ids($item['target_carrier_ids'] ?? []),
            'special_service_ids' => self::ids($item['target_special_service_ids'] ?? []),
        ];
    }

    /**
     * Build an unsaved {@see ShippingRule} with hydrated relations from live
     * form state, used for the live summary and auto-suggested name.
     *
     * @param  array<string, mixed>  $state
     */
    public static function ruleFromState(array $state): ShippingRule
    {
        $match = ($state['condition_match'] ?? 'all') === 'any' ? 'any' : 'all';
        $conditions = is_array($state['conditions'] ?? null) ? array_values($state['conditions']) : [];
        $group = $state['group'] ?? ShippingRuleGroup::Guardrail;
        $group = $group instanceof ShippingRuleGroup ? $group : (ShippingRuleGroup::tryFrom((string) $group) ?? ShippingRuleGroup::Guardrail);

        $rule = new ShippingRule([
            'group' => $group,
            'conditions' => ShippingRule::conditionEnvelope($match, $conditions),
        ]);

        $methodIds = self::ids($state['shippingMethods'] ?? []);
        $clientIds = self::ids($state['clients'] ?? []);

        $rule->setRelation('shippingMethods', $methodIds === []
            ? new Collection
            : ShippingMethod::query()->whereKey($methodIds)->orderBy('name')->get());
        $rule->setRelation('clients', $clientIds === []
            ? new Collection
            : Client::query()->whereKey($clientIds)->orderBy('name')->get());

        $extracted = self::extractActions($state);
        $allServiceIds = [];
        $allCarrierIds = [];
        $allSpecialServiceIds = [];

        foreach ($extracted as $spec) {
            $allServiceIds = [...$allServiceIds, ...$spec['carrier_service_ids']];
            $allCarrierIds = [...$allCarrierIds, ...$spec['carrier_ids']];
            $allSpecialServiceIds = [...$allSpecialServiceIds, ...$spec['special_service_ids']];
        }

        $servicesById = $allServiceIds === []
            ? new Collection
            : CarrierService::query()->whereKey(array_unique($allServiceIds))->with('carrier')->get()->keyBy('id');
        $carriersById = $allCarrierIds === []
            ? new Collection
            : Carrier::query()->whereKey(array_unique($allCarrierIds))->get()->keyBy('id');
        $specialServicesById = $allSpecialServiceIds === []
            ? new Collection
            : SpecialService::query()->whereKey(array_unique($allSpecialServiceIds))->get()->keyBy('id');

        $actionModels = new Collection;

        foreach ($extracted as $index => $spec) {
            if ($spec['type'] === '') {
                continue;
            }

            $action = new ShippingRuleAction([
                'type' => $spec['type'],
                'config' => $spec['config'],
                'sort_order' => $index,
            ]);
            $action->setRelation('targetServices', new Collection(
                array_values(array_filter(array_map(fn (int $id) => $servicesById->get($id), $spec['carrier_service_ids'])))
            ));
            $action->setRelation('targetCarriers', new Collection(
                array_values(array_filter(array_map(fn (int $id) => $carriersById->get($id), $spec['carrier_ids'])))
            ));
            $action->setRelation('targetSpecialServices', new Collection(
                array_values(array_filter(array_map(fn (int $id) => $specialServicesById->get($id), $spec['special_service_ids'])))
            ));
            $actionModels->push($action);
        }

        $rule->setRelation('actions', $actionModels);

        return $rule;
    }

    public static function liveSummary(Get $get): string
    {
        $rule = self::ruleFromState(self::stateFrom($get));

        if ($rule->actions->isEmpty()) {
            return 'Choose an action above to preview this rule.';
        }

        return $rule->sentence();
    }

    public static function suggestedNameFromGet(Get $get): string
    {
        return self::ruleFromState(self::stateFrom($get))->suggestedName();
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

    public static function multiClientEnabled(): bool
    {
        return (bool) app(SettingsService::class)->get('multi_client_enabled', false);
    }

    private static function hasUnreadableConditions(?ShippingRule $record): bool
    {
        return $record !== null && $record->conditionList() === null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function stateFrom(Get $get): array
    {
        return [
            'group' => $get('group'),
            'shippingMethods' => $get('shippingMethods'),
            'clients' => $get('clients'),
            'condition_match' => $get('condition_match'),
            'conditions' => $get('conditions'),
            'actions' => $get('actions'),
        ];
    }

    private static function groupFrom(mixed $value): ShippingRuleGroup
    {
        if ($value instanceof ShippingRuleGroup) {
            return $value;
        }

        return is_string($value)
            ? (ShippingRuleGroup::tryFrom($value) ?? ShippingRuleGroup::Guardrail)
            : ShippingRuleGroup::Guardrail;
    }

    /**
     * @return list<int>
     */
    private static function ids(mixed $state): array
    {
        return array_values(array_map(intval(...), array_filter((array) $state, fn (mixed $id): bool => filled($id))));
    }
}
