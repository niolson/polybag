<?php

namespace App\Filament\Resources\ShippingMethodResource\RelationManagers;

use App\Enums\PostageSourceKind;
use App\Enums\ShippingRuleGroup;
use App\Enums\ShippingRuleSoldThrough;
use App\Filament\Resources\ShippingRules\ShippingRuleResource;
use App\Filament\Resources\ShippingRules\Tables\ShippingRulesTable;
use App\Models\DataSource;
use App\Models\ShippingMethod;
use App\Models\ShippingRule;
use App\Models\ShippingRuleAction;
use App\Services\ShippingRules\Actions\PriceLimitAction;
use App\Services\ShippingRules\Actions\RoutingChoiceAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

/**
 * Every rule that applies on this method, read-only: its own and every
 * all-method rule. (Replaced by the inline Automation Playbook in slice 04.)
 */
class ApplicableShippingRulesRelationManager extends RelationManager
{
    protected static string $relationship = 'shippingRules';

    protected static ?string $title = 'Rules that apply here';

    /** Memoized for one render by {@see allowsShopifyPostage()}. */
    private ?bool $allowsShopifyPostage = null;

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->relationship(null)
            ->query(fn () => ShippingRule::query()
                ->forMethod($this->method()->id)
                ->with([
                    'shippingMethods',
                    'clients',
                    'actions.targetServices.carrier',
                    'actions.targetCarriers',
                    'actions.targetSpecialServices',
                ])
                ->inListOrder())
            ->description(fn (): Htmlable => new HtmlString(e('Change these on the Shipping Rules page. Every matching Guardrails & Options rule applies.')))
            ->recordUrl(fn (ShippingRule $record): string => self::urlFor($record))
            ->paginated(false)
            ->columns([
                ...ShippingRulesTable::columns(withEnabledToggle: false, withScope: false),
                IconColumn::make('enabled')
                    ->boolean(),
                TextColumn::make('warning')
                    ->label('Warning')
                    ->state(fn (ShippingRule $record): ?string => $this->warningFor($record))
                    ->color('warning')
                    ->icon('heroicon-o-exclamation-triangle')
                    ->wrap(),
            ]);
    }

    /**
     * Shown on the Edit page and on the Manager's read-only View page.
     */
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return auth()->user()?->can('viewAny', ShippingRule::class) ?? false;
    }

    /**
     * Warn when a Price limit action stops automatic Shopify Shipping on a
     * method where Shopify postage is possible, or when a Service Routing rule
     * targets a source this method's postage-source rows do not allow.
     */
    private function warningFor(ShippingRule $rule): ?string
    {
        if ($rule->group === ShippingRuleGroup::Routing) {
            $action = $rule->actions->first();

            if ($action instanceof ShippingRuleAction) {
                return RoutingChoiceAction::sourceMismatchWarningForMethods(
                    new Collection([$this->method()->loadMissing('postageSources')]),
                    $action->isShopifyAuto(),
                    $action->soldThrough()->value,
                );
            }

            return null;
        }

        if (! $this->allowsShopifyPostage()) {
            return null;
        }

        $priceAction = $rule->actions->first(fn (ShippingRuleAction $action): bool => $action->type === PriceLimitAction::KEY
            && in_array($action->soldThrough(), [ShippingRuleSoldThrough::Any, ShippingRuleSoldThrough::Shopify], true));

        if (! $priceAction instanceof ShippingRuleAction) {
            return null;
        }

        return $priceAction->targetServices->isEmpty() && $priceAction->targetCarriers->isEmpty()
            ? 'Stops automatic Shopify Shipping: a Shopify Shipping label has no price until it is bought, so automation never buys one while this rule matches.'
            : "Stops automatic Shopify Shipping where Shopify chooses the service: that label has no price or service until it is bought, so automation never buys Shopify's own choice while this rule matches.";
    }

    private function allowsShopifyPostage(): bool
    {
        return $this->allowsShopifyPostage ??= $this->method()->loadMissing('postageSources')->allowsSource(PostageSourceKind::Shopify)
            && DataSource::hasActiveShopifyConnectionSellingPostage();
    }

    private static function urlFor(ShippingRule $rule): string
    {
        return ShippingRuleResource::getUrl(
            auth()->user()?->can('update', $rule) ? 'edit' : 'view',
            ['record' => $rule],
        );
    }

    private function method(): ShippingMethod
    {
        /** @var ShippingMethod */
        return $this->getOwnerRecord();
    }
}
