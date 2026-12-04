<?php

namespace App\Filament\Resources\ShippingMethodResource\RelationManagers;

use App\Enums\PostageSourceKind;
use App\Enums\ShippingRuleSoldThrough;
use App\Filament\Resources\ShippingRules\ShippingRuleResource;
use App\Filament\Resources\ShippingRules\Tables\ShippingRulesTable;
use App\Models\DataSource;
use App\Models\ShippingMethod;
use App\Models\ShippingRule;
use App\Services\PostageSources\MethodSourceAllowance;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

/**
 * Every rule that applies on this method, read-only: its own and every
 * all-method rule, by action, Try first rules in their order
 * (shipping-rules PRD decision 6, `shipping-rules/09` decision 4).
 *
 * This is the one place derived warnings belong. Rules are changed on the
 * Shipping Rules page, which each row links to.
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
        // Not the `shippingRules` relationship, which holds only the rules
        // that list this method: rules for every method list none.
        return $table
            ->relationship(null)
            ->query(fn () => ShippingRule::query()
                ->forMethod($this->method()->id)
                ->with(['shippingMethods', 'clients', 'targetServices.carrier', 'targetCarriers'])
                ->inListOrder())
            ->description(fn (): Htmlable => $this->description())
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
     * How the rules combine, then a warning for each service the method buys
     * only by rules that no enabled rule here buys. The warning is
     * about a service, not a rule, so it has no row; the Services tab offers
     * to remove it.
     */
    private function description(): Htmlable
    {
        $text = e('Change these on the Shipping Rules page. Every matching Never use, Don\'t buy automatically, Hold for a person and Also compare rule applies; of the matching Try first rules, only the first in their order counts.');

        foreach (app(MethodSourceAllowance::class)->servicesNoRuleBuys($this->method()) as $service) {
            $text .= '<br><span class="text-warning-600 dark:text-warning-400">'
                .e("Automation never buys {$service} on this method: it is bought only by rules, and no enabled rule here buys it. Remove it on the Services tab if nothing should.")
                .'</span>';
        }

        return new HtmlString($text);
    }

    /**
     * What a rule does here that its own page doesn't show: a Try first target
     * this method's allowance doesn't permit does nothing, and so does an Also
     * compare target this method doesn't list as *Only by rules*, and a price limit
     * stops automatic Shopify Shipping where it could be bought: every
     * Shopify purchase when the rule names nothing else, and Shopify's own
     * choice always.
     */
    private function warningFor(ShippingRule $rule): ?string
    {
        if ($rule->setsPriceLimit()) {
            // A rule sold through another source never reaches Shopify.
            if (! $this->allowsShopifyPostage() || ! in_array($rule->sold_through, [ShippingRuleSoldThrough::Any, ShippingRuleSoldThrough::Shopify], true)) {
                return null;
            }

            // Shopify's own choice is within a price rule's targets whatever
            // they name, and a blind purchase for a service it names counts
            // as over.
            return $rule->targetServices->isEmpty() && $rule->targetCarriers->isEmpty()
                ? 'Stops automatic Shopify Shipping: a Shopify Shipping label has no price until it is bought, so automation never buys one while this rule matches.'
                : "Stops automatic Shopify Shipping where Shopify chooses the service: that label has no price or service until it is bought, so automation never buys Shopify's own choice while this rule matches.";
        }

        if (! $rule->action->buysServices()) {
            return null;
        }

        $unpermitted = app(MethodSourceAllowance::class)->unpermittedTargets($rule, $this->method());

        return $unpermitted === []
            ? null
            : collect($unpermitted)
                ->map(fn (array $target): string => "{$target['target']} does nothing here: {$target['reason']}.")
                ->implode(' ');
    }

    /**
     * Whether Shopify postage is possible on this method: it has a Shopify
     * row, and some active Shopify connection sells postage. Read live, once
     * per render, rather than stored.
     */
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
