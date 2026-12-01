<?php

namespace App\Filament\Resources\ShippingMethodResource\RelationManagers;

use App\Enums\PostageSourceKind;
use App\Enums\ShippingRuleAction;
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
 * all-method rule, in priority order (shipping-rules PRD decision 6).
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
                ->orderBy('priority')
                ->orderBy('id'))
            ->description(fn (): Htmlable => $this->description())
            ->recordUrl(fn (ShippingRule $record): string => self::urlFor($record))
            ->paginated(false)
            ->columns([
                ...ShippingRulesTable::columns(withEnabledToggle: false),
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
     * How the rules combine, then a warning for each service the method
     * excludes from rate shopping that no enabled Prefer rule here buys.
     * The warning is about a service, not a rule, so it has no row.
     */
    private function description(): Htmlable
    {
        $text = e('Change these on the Shipping Rules page. Every matching Don\'t offer and Don\'t auto-buy rule applies; of the matching Prefer rules, only the highest counts.');

        foreach (app(MethodSourceAllowance::class)->servicesNoPreferRuleBuys($this->method()) as $service) {
            $text .= '<br><span class="text-warning-600 dark:text-warning-400">'
                .e("Automation never buys {$service} on this method: it is excluded from rate shopping, and no enabled Prefer rule here picks it.")
                .'</span>';
        }

        return new HtmlString($text);
    }

    /**
     * What a rule does here that its own page doesn't show: a Prefer target
     * this method's allowance doesn't permit does nothing, and a price limit
     * stops automatic Shopify Shipping where it could be bought.
     */
    private function warningFor(ShippingRule $rule): ?string
    {
        if ($rule->setsPriceLimit()) {
            return $this->allowsShopifyPostage()
                ? 'Stops automatic Shopify Shipping: a Shopify Shipping label has no price until it is bought, so automation never buys one while this rule matches.'
                : null;
        }

        if ($rule->action !== ShippingRuleAction::Prefer) {
            return null;
        }

        $unpermitted = app(MethodSourceAllowance::class)->unpermittedPreferTargets($rule, $this->method());

        return $unpermitted === []
            ? null
            : implode(', ', $unpermitted).' does nothing here: this method doesn\'t let automation buy it.';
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
