<?php

namespace App\Filament\Resources\ShippingRules\Schemas;

use App\Contracts\ShippingRuleCondition;
use App\Enums\PostageSourceKind;
use App\Enums\ShippingRuleAction;
use App\Enums\ShippingRuleSoldThrough;
use App\Enums\ShippingRuleTargetKind;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\ShippingMethodPostageSource;
use App\Models\ShippingRule;
use App\Services\SettingsService;
use App\Services\ShippingRules\ShippingRuleConditions;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Radio;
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
                            ->options(ShippingRuleAction::class)
                            ->required()
                            ->live()
                            ->helperText(fn (Get $get): ?string => self::actionFrom($get)?->getDescription())
                            ->rule(fn (Get $get, ?ShippingRule $record): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($get, $record): void {
                                $action = self::asAction($value);

                                // A price rule names nothing else, so the
                                // only thing wrong with one is its limit,
                                // which that field reports.
                                if ($action === null || self::priceLimitShown($get)) {
                                    return;
                                }

                                $problem = ShippingRule::incoherence(
                                    $action,
                                    self::targetKindFrom($get),
                                    self::soldThroughFrom($get, $record),
                                    self::targetsShown($get) ? (array) $get('targetServices') : [],
                                    self::carriersShown($get) ? (array) $get('targetCarriers') : [],
                                );

                                if ($problem !== null) {
                                    $fail($problem);
                                }
                            }),
                        Radio::make('target_kind')
                            ->label("Don't auto-buy")
                            ->options(ShippingRuleTargetKind::class)
                            ->default(ShippingRuleTargetKind::Services->value)
                            ->live()
                            ->required(fn (Get $get): bool => self::actionFrom($get) === ShippingRuleAction::DontAutoBuy)
                            ->helperText('Everything holds every matching shipment for a person to ship. Rates over a price withholds every rate over the limit, and every Shopify Shipping purchase, which has no price until it is bought.')
                            ->visible(fn (Get $get): bool => self::actionFrom($get) === ShippingRuleAction::DontAutoBuy),
                        TextInput::make('price_limit')
                            ->label('Price limit')
                            ->prefix('$')
                            ->suffix('USD')
                            ->numeric()
                            ->step(0.01)
                            // The column is decimal(10,2): a larger value would
                            // fail the save on MySQL, and a third decimal would
                            // be rounded silently.
                            ->maxValue(99999999.99)
                            ->rule('decimal:0,2')
                            ->validationMessages(['decimal' => 'Enter the limit in dollars and cents, with at most two decimal places.'])
                            ->required(fn (Get $get): bool => self::priceLimitShown($get))
                            ->helperText("Compared with each package's quoted total. A rate with no price counts as over it. Packers can still buy any of them.")
                            ->rule(fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                                $problem = ShippingRule::incoherence(
                                    ShippingRuleAction::DontAutoBuy,
                                    ShippingRuleTargetKind::Price,
                                    ShippingRuleSoldThrough::Any,
                                    [],
                                    [],
                                    is_numeric($value) ? (float) $value : null,
                                );

                                if ($problem !== null) {
                                    $fail($problem);
                                }
                            })
                            ->visible(fn (Get $get): bool => self::priceLimitShown($get)),
                        Select::make('targetServices')
                            ->label('Services')
                            ->relationship('targetServices', 'name', fn (EloquentBuilder $query) => $query->with('carrier')->orderBy('carrier_id')->orderBy('name'))
                            ->getOptionLabelFromRecordUsing(fn (CarrierService $record): string => "{$record->carrier->label()} — {$record->name}")
                            ->multiple()
                            ->searchable()
                            ->preload()
                            ->live()
                            ->helperText(fn (Get $get): string => self::actionFrom($get) === ShippingRuleAction::Prefer
                                ? 'Automation buys the cheapest on-time offer among these. To prefer every service of a carrier, list them.'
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
                            ->helperText(fn (Get $get): string => self::actionFrom($get) === ShippingRuleAction::Prefer
                                ? "Any compares priced offers only, so never a Shopify blind purchase. Shopify with no service is Shopify's own choice; Amazon Buy Shipping with no service is any Amazon offer."
                                : 'An offer must also be sold through this. With no services or carriers, this alone is the match.')
                            ->visible(fn (Get $get): bool => self::soldThroughShown($get)),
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
     * "Don't offer UPS sold through Amazon" would become "Don't offer UPS",
     * from every source, on an edit that only renamed it.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function dehydrate(array $data, ?ShippingRule $record = null): array
    {
        $data['conditions'] = ShippingRule::allOf(is_array($data['conditions'] ?? null) ? $data['conditions'] : []);
        $data['sold_through'] ??= ($record->sold_through ?? ShippingRuleSoldThrough::Any)->value;
        $data['target_kind'] ??= ShippingRuleTargetKind::Services->value;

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

    private static function targetsShown(Get $get): bool
    {
        return self::actionFrom($get) !== null
            && ! in_array(self::targetKindFrom($get), [ShippingRuleTargetKind::Everything, ShippingRuleTargetKind::Price], true);
    }

    /**
     * Don't auto-buy *rates over a price* sets a limit and names nothing
     * else (shipping-rules PRD decision 4).
     */
    private static function priceLimitShown(Get $get): bool
    {
        return self::targetKindFrom($get) === ShippingRuleTargetKind::Price;
    }

    /**
     * Prefer targets are services only (shipping-rules PRD decision 7).
     */
    private static function carriersShown(Get $get): bool
    {
        return self::targetsShown($get) && self::actionFrom($get) !== ShippingRuleAction::Prefer;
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

    private static function targetKindFrom(Get $get): ShippingRuleTargetKind
    {
        if (self::actionFrom($get) !== ShippingRuleAction::DontAutoBuy) {
            return ShippingRuleTargetKind::Services;
        }

        $kind = $get('target_kind');

        return $kind instanceof ShippingRuleTargetKind ? $kind : (ShippingRuleTargetKind::tryFrom((string) $kind) ?? ShippingRuleTargetKind::Services);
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
