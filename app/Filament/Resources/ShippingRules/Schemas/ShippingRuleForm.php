<?php

namespace App\Filament\Resources\ShippingRules\Schemas;

use App\Contracts\ShippingRuleCondition;
use App\Enums\PostageSourceKind;
use App\Enums\ShippingRuleAction;
use App\Enums\ShippingRuleSoldThrough;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodPostageSource;
use App\Models\ShippingRule;
use App\Services\PostageSources\MethodSourceAllowance;
use App\Services\SettingsService;
use App\Services\ShippingRules\ShippingRuleConditions;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\HtmlString;

/**
 * One rule: where it applies, when, and what it does there (shipping-rules
 * PRD decisions 2, 6 and 7).
 */
class ShippingRuleForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Where it applies')
                    ->schema([
                        TextInput::make('name')
                            ->required()
                            ->maxLength(255)
                            ->helperText('Decline reasons name the rule, so name what it is for: "International review".'),
                        Select::make('shippingMethods')
                            ->label('Shipping methods')
                            ->relationship('shippingMethods', 'name', fn (EloquentBuilder $query) => $query->orderBy('name'))
                            ->multiple()
                            ->preload()
                            ->live()
                            ->placeholder('All methods')
                            ->helperText('Leave blank for every method, including ones added later.'),
                        Select::make('clients')
                            ->relationship('clients', 'name', fn (EloquentBuilder $query) => $query->orderBy('name'))
                            ->multiple()
                            ->preload()
                            ->placeholder('All clients')
                            ->helperText('Leave blank for every client.')
                            ->visible(fn (): bool => self::multiClientEnabled()),
                        Toggle::make('enabled')
                            ->default(true),
                    ])
                    ->columnSpanFull(),
                Section::make('What it does')
                    ->schema([
                        Select::make('action')
                            ->options(fn (?ShippingRule $record): array => self::actionOptions($record))
                            ->required()
                            ->live()
                            // Also compare is never sold through Shopify, which
                            // its Sold through select no longer offers.
                            ->afterStateUpdated(function (Get $get, Set $set): void {
                                $soldThrough = $get('sold_through');

                                if (self::actionFrom($get) === ShippingRuleAction::AlsoCompare
                                    && self::asSoldThrough($soldThrough) === ShippingRuleSoldThrough::Shopify) {
                                    $set('sold_through', ShippingRuleSoldThrough::Any->value);
                                }
                            })
                            ->helperText(fn (Get $get): ?string => self::actionFrom($get)?->getDescription())
                            ->rule(fn (Get $get, ?ShippingRule $record): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($get, $record): void {
                                $action = self::asAction($value);
                                $price = self::priceLimitShown($get) ? $get('price_limit') : null;

                                // A price that isn't a positive amount is
                                // reported by its own field.
                                if ($action === null || (filled($price) && ! (is_numeric($price) && (float) $price > 0))) {
                                    return;
                                }

                                $problem = ShippingRule::incoherence(
                                    $action,
                                    self::soldThroughFrom($get, $record),
                                    self::targetsShown($get) ? (array) $get('targetServices') : [],
                                    self::carriersShown($get) ? (array) $get('targetCarriers') : [],
                                    filled($price) ? (float) $price : null,
                                );

                                if ($problem !== null) {
                                    $fail($problem);
                                }
                            }),
                        Select::make('targetServices')
                            ->label('Services')
                            ->relationship('targetServices', 'name', fn (EloquentBuilder $query) => $query->with('carrier')->orderBy('carrier_id')->orderBy('name'))
                            ->getOptionLabelFromRecordUsing(fn (CarrierService $record): string => "{$record->carrier->label()} — {$record->name}")
                            ->multiple()
                            ->searchable()
                            ->preload()
                            ->live()
                            ->helperText(fn (Get $get): string => match (self::actionFrom($get)) {
                                ShippingRuleAction::TryFirst => 'Automation buys the cheapest on-time offer among these. To try every service of a carrier first, list them.',
                                ShippingRuleAction::AlsoCompare => 'These compete in rate shopping where the method lists them as Only by rules. A service rate shopping already compares, or one the method doesn\'t list, does nothing.',
                                default => 'Matches an offer for any of these services.',
                            })
                            ->visible(fn (Get $get): bool => self::targetsShown($get)),
                        Select::make('targetCarriers')
                            ->label('Carriers')
                            ->relationship('targetCarriers', 'name', fn (EloquentBuilder $query) => $query->orderBy('name'))
                            ->getOptionLabelFromRecordUsing(fn (Carrier $record): string => $record->label())
                            ->multiple()
                            ->searchable()
                            ->preload()
                            ->live()
                            ->helperText('Matches every offer a carrier carries, including services nobody has mapped.')
                            ->visible(fn (Get $get): bool => self::carriersShown($get)),
                        Select::make('sold_through')
                            ->label('Sold through')
                            ->options(fn (Get $get): array => self::soldThroughOptions(self::actionFrom($get)))
                            ->default(ShippingRuleSoldThrough::Any->value)
                            ->selectablePlaceholder(false)
                            ->live()
                            ->helperText(fn (Get $get, ?ShippingRule $record): string => self::soldThroughHelp($get, $record))
                            ->visible(fn (Get $get): bool => self::soldThroughShown($get)),
                        TextEntry::make('does_nothing')
                            ->hiddenLabel()
                            ->state(fn (Get $get, ?ShippingRule $record): ?HtmlString => self::doesNothingWarning(self::ruleFromState(self::stateFrom($get), $record)))
                            // Worked out once per render, in state(): empty when
                            // every target does something.
                            ->visible(fn (Get $get): bool => self::actionFrom($get)?->buysServices() === true)
                            ->columnSpanFull(),
                        TextInput::make('price_limit')
                            ->label('Only rates over')
                            ->prefix('$')
                            ->suffix('USD')
                            ->numeric()
                            ->step(0.01)
                            // The column is decimal(10,2): a larger value would
                            // fail the save on MySQL, and a third decimal would
                            // be rounded silently.
                            ->maxValue(99999999.99)
                            ->nullable()
                            ->rule('decimal:0,2')
                            ->validationMessages(['decimal' => 'Enter the limit in dollars and cents, with at most two decimal places.'])
                            ->helperText("Optional. Compared with each package's quoted total, among what the services, carriers and source above match, or every rate when they name nothing. A rate with no price counts as over it, and so does Shopify's own choice, which has no price until it is bought. Packers can still buy any of them.")
                            ->rule(fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                                if (blank($value)) {
                                    return;
                                }

                                $problem = ShippingRule::incoherence(
                                    ShippingRuleAction::DontBuyAutomatically,
                                    ShippingRuleSoldThrough::Any,
                                    [],
                                    [],
                                    is_numeric($value) ? (float) $value : (string) $value,
                                );

                                if ($problem !== null) {
                                    $fail($problem);
                                }
                            })
                            ->visible(fn (Get $get): bool => self::priceLimitShown($get)),
                    ])
                    ->columnSpanFull(),
                Builder::make('conditions')
                    ->blocks(self::conditionBlocks())
                    ->helperText(fn (?ShippingRule $record): string => self::hasUnreadableConditions($record)
                        ? "This rule's saved conditions can't be checked, so automation declines while it is in scope. Add its conditions again, or delete the rule."
                        : 'Every condition must match. With none, the rule applies to every shipment in its scope.')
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

    /**
     * The form's state as the model stores it: conditions in their envelope.
     *
     * Where the form hid Sold through, a new rule is sold through Any and an
     * existing one keeps what it had. Resetting it would widen the rule:
     * "Never use UPS sold through Amazon" would become "Never use UPS",
     * from every source, on an edit that only renamed it. A blank price is
     * no price.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function dehydrate(array $data, ?ShippingRule $record = null): array
    {
        $data['conditions'] = ShippingRule::allOf(is_array($data['conditions'] ?? null) ? $data['conditions'] : []);
        $data['sold_through'] ??= ($record->sold_through ?? ShippingRuleSoldThrough::Any)->value;

        // Kept from a hidden field, Shopify would make an Also compare rule
        // the validation already refused to save.
        if (self::asAction($data['action'] ?? null) === ShippingRuleAction::AlsoCompare && self::asSoldThrough($data['sold_through']) === ShippingRuleSoldThrough::Shopify) {
            $data['sold_through'] = ShippingRuleSoldThrough::Any->value;
        }

        if (array_key_exists('price_limit', $data) && blank($data['price_limit'])) {
            $data['price_limit'] = null;
        }

        return $data;
    }

    /**
     * The stored rule as the form edits it: conditions as the Builder's list.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function hydrate(array $data, ShippingRule $record): array
    {
        return [...$data, 'conditions' => $record->conditionList() ?? []];
    }

    /**
     * The rule as this form state describes it, unsaved, with its methods and
     * targets set as relations, for what {@see MethodSourceAllowance} asks
     * before a save. Null until an action is chosen.
     *
     * Sold through is what {@see dehydrate()} would save.
     *
     * @param  array<string, mixed>  $state  The form's raw state
     */
    public static function ruleFromState(array $state, ?ShippingRule $record = null): ?ShippingRule
    {
        $action = self::asAction($state['action'] ?? null);

        if ($action === null) {
            return null;
        }

        $methodIds = self::ids($state['shippingMethods'] ?? []);
        $serviceIds = $action->namesTargets() ? self::ids($state['targetServices'] ?? []) : [];

        $rule = new ShippingRule([
            'action' => $action,
            'sold_through' => self::soldThroughFromState($action, $methodIds, $state['sold_through'] ?? null, $record),
        ]);
        $rule->setRelation('shippingMethods', ShippingMethod::query()->whereKey($methodIds)->orderBy('name')->get());
        $rule->setRelation('targetServices', CarrierService::query()->whereKey($serviceIds)->with('carrier')->orderBy('name')->get());
        $rule->setRelation('targetCarriers', new Collection);

        return $rule;
    }

    /**
     * The editor's live warning (`shipping-rules/08` decision 6): per active
     * method in the rule's scope, what a rule that buys names that does
     * nothing there, and why. Past three methods it collapses to a count.
     */
    public static function doesNothingWarning(?ShippingRule $rule): ?HtmlString
    {
        if ($rule === null || ! $rule->action->buysServices()) {
            return null;
        }

        $allowance = app(MethodSourceAllowance::class);
        $named = $rule->shippingMethods->modelKeys();

        $lines = ShippingMethod::query()
            ->where('active', true)
            ->when($named !== [], fn (EloquentBuilder $query) => $query->whereKey($named))
            ->with('postageSources')
            ->orderBy('name')
            ->get()
            ->map(function (ShippingMethod $method) use ($allowance, $rule): ?string {
                $targets = $allowance->unpermittedTargets($rule, $method);

                if ($targets === []) {
                    return null;
                }

                return "Does nothing on {$method->name}: ".collect($targets)
                    ->map(fn (array $target): string => "{$target['target']}, because {$target['reason']}".($target['listable'] ? '; saving offers to add it' : ''))
                    ->implode('. ').'.';
            })
            ->filter()
            ->values();

        if ($lines->isEmpty()) {
            return null;
        }

        $items = $lines->map(fn (string $line): string => '<li>'.e($line).'</li>')->implode('');
        $html = $lines->count() > 3
            ? '<details><summary class="cursor-pointer">'.e("Does nothing on {$lines->count()} methods").'</summary><ul class="mt-1 list-disc ps-5">'.$items.'</ul></details>'
            : '<ul class="list-disc ps-5">'.$items.'</ul>';

        return new HtmlString('<div class="text-sm text-warning-600 dark:text-warning-400">'.$html.'</div>');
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
     * The actions a person can choose, and the rule's own if it is one not
     * yet offered, so an edit doesn't lose it.
     *
     * @return array<string, string>
     */
    private static function actionOptions(?ShippingRule $record): array
    {
        $actions = ShippingRuleAction::offered();

        if ($record?->action !== null && ! in_array($record->action, $actions, true)) {
            $actions[] = $record->action;
        }

        return collect($actions)
            ->mapWithKeys(fn (ShippingRuleAction $action): array => [$action->value => $action->getLabel()])
            ->all();
    }

    /**
     * Every action but Hold for a person names targets.
     */
    private static function targetsShown(Get $get): bool
    {
        return self::actionFrom($get)?->namesTargets() ?? false;
    }

    /**
     * Only Don't buy automatically sets a price, within its targets
     * (`shipping-rules/09` decision 1).
     */
    private static function priceLimitShown(Get $get): bool
    {
        return self::actionFrom($get) === ShippingRuleAction::DontBuyAutomatically;
    }

    /**
     * Try first and Also compare targets are services only (shipping-rules
     * PRD decision 7).
     */
    private static function carriersShown(Get $get): bool
    {
        return self::actionFrom($get)?->namesCarriers() ?? false;
    }

    /**
     * Try first through Shopify buys a blind purchase, which has no price or
     * delivery date to be cheapest or on time by (`shipping-rules/09`
     * decision 5).
     */
    private static function soldThroughHelp(Get $get, ?ShippingRule $record): string
    {
        if (self::actionFrom($get) === ShippingRuleAction::AlsoCompare) {
            return 'Its services compete only through this source. Shopify Shipping is never compared: its label has no price until it is bought.';
        }

        if (self::actionFrom($get) !== ShippingRuleAction::TryFirst) {
            return 'An offer must also be sold through this. With no services or carriers, this alone is the match.';
        }

        if (self::soldThroughFrom($get, $record) === ShippingRuleSoldThrough::Shopify) {
            return "Shopify Shipping quotes no price or delivery date, so automation buys this blind purchase whatever the due-by date: cheapest on-time doesn't apply. With no service, it buys Shopify's own choice.";
        }

        return "Any compares priced offers only, so never a Shopify blind purchase. Shopify with no service is Shopify's own choice; Amazon Buy Shipping with no service is any Amazon offer.";
    }

    /**
     * Every source, except Shopify for Also compare: a blind purchase has no
     * price to compare (`shipping-rules/09` decision 6).
     *
     * @return array<string, string>
     */
    private static function soldThroughOptions(?ShippingRuleAction $action): array
    {
        return collect(ShippingRuleSoldThrough::cases())
            ->reject(fn (ShippingRuleSoldThrough $soldThrough): bool => $action === ShippingRuleAction::AlsoCompare && $soldThrough === ShippingRuleSoldThrough::Shopify)
            ->mapWithKeys(fn (ShippingRuleSoldThrough $soldThrough): array => [$soldThrough->value => $soldThrough->getLabel()])
            ->all();
    }

    /**
     * Shown only when one of the rule's methods (every method, when it lists
     * none) lets Shopify or Amazon sell: with direct postage alone, Sold
     * through narrows nothing.
     */
    private static function soldThroughShown(Get $get): bool
    {
        return self::soldThroughShownFor(self::actionFrom($get), self::ids($get('shippingMethods')));
    }

    /**
     * @param  list<int>  $methodIds
     */
    private static function soldThroughShownFor(?ShippingRuleAction $action, array $methodIds): bool
    {
        if (! ($action?->namesTargets() ?? false)) {
            return false;
        }

        return ShippingMethodPostageSource::query()
            ->whereIn('source_kind', [PostageSourceKind::Shopify, PostageSourceKind::Amazon])
            ->when($methodIds !== [], fn (EloquentBuilder $query) => $query->whereIn('shipping_method_id', $methodIds))
            ->exists();
    }

    private static function actionFrom(Get $get): ?ShippingRuleAction
    {
        return self::asAction($get('action'));
    }

    private static function asSoldThrough(mixed $soldThrough): ?ShippingRuleSoldThrough
    {
        return $soldThrough instanceof ShippingRuleSoldThrough ? $soldThrough : ShippingRuleSoldThrough::tryFrom((string) $soldThrough);
    }

    private static function asAction(mixed $action): ?ShippingRuleAction
    {
        return $action instanceof ShippingRuleAction ? $action : ShippingRuleAction::tryFrom((string) $action);
    }

    /**
     * Where the form hides it, what {@see dehydrate()} saves: the stored
     * value on edit, Any on create.
     */
    private static function soldThroughFrom(Get $get, ?ShippingRule $record): ShippingRuleSoldThrough
    {
        return self::soldThroughFromState(self::actionFrom($get), self::ids($get('shippingMethods')), $get('sold_through'), $record);
    }

    /**
     * @param  list<int>  $methodIds
     */
    private static function soldThroughFromState(?ShippingRuleAction $action, array $methodIds, mixed $soldThrough, ?ShippingRule $record): ShippingRuleSoldThrough
    {
        if (! self::soldThroughShownFor($action, $methodIds)) {
            $kept = $record->sold_through ?? ShippingRuleSoldThrough::Any;

            // Also compare is never sold through Shopify, and a hidden field
            // can't be changed to fix that.
            return $action === ShippingRuleAction::AlsoCompare && $kept === ShippingRuleSoldThrough::Shopify
                ? ShippingRuleSoldThrough::Any
                : $kept;
        }

        return $soldThrough instanceof ShippingRuleSoldThrough ? $soldThrough : (ShippingRuleSoldThrough::tryFrom((string) $soldThrough) ?? ShippingRuleSoldThrough::Any);
    }

    /**
     * The fields {@see ruleFromState()} reads, from a live form.
     *
     * @return array<string, mixed>
     */
    private static function stateFrom(Get $get): array
    {
        return [
            'action' => $get('action'),
            'shippingMethods' => $get('shippingMethods'),
            'targetServices' => $get('targetServices'),
            'sold_through' => $get('sold_through'),
        ];
    }

    /**
     * A multi-select's state as IDs.
     *
     * @return list<int>
     */
    private static function ids(mixed $state): array
    {
        return array_values(array_map(intval(...), array_filter((array) $state, fn (mixed $id): bool => filled($id))));
    }
}
