<?php

namespace App\Filament\Resources\ShippingRules\Schemas;

use App\Contracts\ShippingRuleCondition;
use App\Enums\PostageSourceKind;
use App\Enums\ShippingRuleAction;
use App\Enums\ShippingRuleSoldThrough;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\ShippingMethodPostageSource;
use App\Models\ShippingRule;
use App\Services\SettingsService;
use App\Services\ShippingRules\ShippingRuleConditions;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;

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
                            ->helperText(fn (Get $get): string => self::actionFrom($get) === ShippingRuleAction::TryFirst
                                ? 'Automation buys the cheapest on-time offer among these. To try every service of a carrier first, list them.'
                                : 'Matches an offer for any of these services.')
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
                            ->options(ShippingRuleSoldThrough::class)
                            ->default(ShippingRuleSoldThrough::Any->value)
                            ->selectablePlaceholder(false)
                            ->live()
                            ->helperText(fn (Get $get, ?ShippingRule $record): string => self::soldThroughHelp($get, $record))
                            ->visible(fn (Get $get): bool => self::soldThroughShown($get)),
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
     * Try first targets are services only (shipping-rules PRD decision 7).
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
        if (self::actionFrom($get) !== ShippingRuleAction::TryFirst) {
            return 'An offer must also be sold through this. With no services or carriers, this alone is the match.';
        }

        if (self::soldThroughFrom($get, $record) === ShippingRuleSoldThrough::Shopify) {
            return "Shopify Shipping quotes no price or delivery date, so automation buys this blind purchase whatever the due-by date: cheapest on-time doesn't apply. With no service, it buys Shopify's own choice.";
        }

        return "Any compares priced offers only, so never a Shopify blind purchase. Shopify with no service is Shopify's own choice; Amazon Buy Shipping with no service is any Amazon offer.";
    }

    /**
     * Shown only when one of the rule's methods (every method, when it lists
     * none) lets Shopify or Amazon sell: with direct postage alone, Sold
     * through narrows nothing.
     */
    private static function soldThroughShown(Get $get): bool
    {
        if (! self::targetsShown($get)) {
            return false;
        }

        $methodIds = array_filter((array) $get('shippingMethods'));

        return ShippingMethodPostageSource::query()
            ->whereIn('source_kind', [PostageSourceKind::Shopify, PostageSourceKind::Amazon])
            ->when($methodIds !== [], fn (EloquentBuilder $query) => $query->whereIn('shipping_method_id', $methodIds))
            ->exists();
    }

    private static function actionFrom(Get $get): ?ShippingRuleAction
    {
        return self::asAction($get('action'));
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
        if (! self::soldThroughShown($get)) {
            return $record->sold_through ?? ShippingRuleSoldThrough::Any;
        }

        $soldThrough = $get('sold_through');

        return $soldThrough instanceof ShippingRuleSoldThrough ? $soldThrough : (ShippingRuleSoldThrough::tryFrom((string) $soldThrough) ?? ShippingRuleSoldThrough::Any);
    }
}
