<?php

namespace App\Filament\Resources\ShippingMethodResource\Widgets;

use App\Enums\PostageSourceKind;
use App\Enums\ShippingRuleGroup;
use App\Enums\ShippingRuleSoldThrough;
use App\Filament\Resources\ShippingRules\Schemas\ShippingRuleForm;
use App\Filament\Resources\ShippingRules\ShippingRuleResource;
use App\Filament\Resources\ShippingRules\Tables\ShippingRulesTable;
use App\Models\DataSource;
use App\Models\ShippingMethod;
use App\Models\ShippingRule;
use App\Models\ShippingRuleAction;
use App\Services\ShippingRules\Actions\PriceLimitAction;
use App\Services\ShippingRules\Actions\RoutingChoiceAction;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Widgets\TableWidget;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

/**
 * Shared foundation for the tables inside a Shipping Method's Automation
 * Playbook (`shipping-rules-redesign/04`).
 */
abstract class AbstractMethodRuleTable extends TableWidget
{
    #[Locked]
    public int $shippingMethodId;

    #[Locked]
    public bool $readOnly = false;

    protected int|string|array $columnSpan = 'full';

    private ?ShippingMethod $cachedMethod = null;

    private ?bool $cachedAllowsShopifyPostage = null;

    public static function canView(): bool
    {
        return auth()->user()?->can('viewAny', ShippingRule::class) ?? false;
    }

    #[On('shipping-rules-updated')]
    public function refreshRules(): void
    {
        $this->cachedMethod = null;
        $this->cachedAllowsShopifyPostage = null;
    }

    protected function method(): ShippingMethod
    {
        return $this->cachedMethod ??= ShippingMethod::query()
            ->with('postageSources')
            ->findOrFail($this->shippingMethodId);
    }

    protected function allowsShopifyPostage(): bool
    {
        return $this->cachedAllowsShopifyPostage ??= $this->method()->allowsSource(PostageSourceKind::Shopify)
            && DataSource::hasActiveShopifyConnectionSellingPostage();
    }

    protected function canCreateRules(): bool
    {
        return ! $this->readOnly && (auth()->user()?->can('create', ShippingRule::class) ?? false);
    }

    protected function canUpdateRule(ShippingRule $record): bool
    {
        return ! $this->readOnly && (auth()->user()?->can('update', $record) ?? false);
    }

    protected function canDeleteRule(ShippingRule $record): bool
    {
        return ! $this->readOnly && (auth()->user()?->can('delete', $record) ?? false);
    }

    protected function canReorderRules(): bool
    {
        return ! $this->readOnly && (auth()->user()?->can('reorder', ShippingRule::class) ?? false);
    }

    protected function sentenceColumn(): TextColumn
    {
        $unreadable = fn (ShippingRule $record): bool => $record->hasUnreadableConditions() || $record->hasUnreadableActions();

        return TextColumn::make('sentence')
            ->label('Rule')
            ->state(fn (ShippingRule $record): string => $record->sentence(withScope: false))
            ->description(fn (ShippingRule $record): ?string => $unreadable($record) ? ShippingRulesTable::UNREADABLE_CONDITIONS : null)
            ->color(fn (ShippingRule $record): ?string => $unreadable($record) ? 'danger' : null)
            ->wrap();
    }

    protected function clientsColumn(): ?TextColumn
    {
        if (! ShippingRuleForm::multiClientEnabled()) {
            return null;
        }

        return TextColumn::make('clients')
            ->label('Clients')
            ->state(fn (ShippingRule $record): string => $record->clients->isEmpty()
                ? 'All clients'
                : $record->clients->sortBy('name')->pluck('name')->join(', '))
            ->badge()
            ->color(fn (ShippingRule $record): string => $record->clients->isEmpty() ? 'gray' : 'primary');
    }

    protected function enabledColumn(bool $lockAllMethodRules = false): Column
    {
        if (! $this->canCreateRules()) {
            return IconColumn::make('enabled')
                ->boolean();
        }

        return ToggleColumn::make('enabled')
            ->disabled(fn (ShippingRule $record): bool => ! $this->canUpdateRule($record)
                || ($lockAllMethodRules && $record->shippingMethods->isEmpty()))
            ->tooltip(fn (ShippingRule $record): ?string => $lockAllMethodRules && $record->shippingMethods->isEmpty()
                ? 'All-methods rule — edit on Shipping Rules.'
                : null)
            ->afterStateUpdated(fn () => $this->dispatch('shipping-rules-updated'));
    }

    protected function warningColumn(): TextColumn
    {
        return TextColumn::make('warning')
            ->label('Warning')
            ->state(fn (ShippingRule $record): ?string => $this->warningFor($record))
            ->color('warning')
            ->icon(Heroicon::OutlinedExclamationTriangle)
            ->wrap();
    }

    protected function makeInlineCreateAction(ShippingRuleGroup $group, string $name, string $label): CreateAction
    {
        return CreateAction::make($name)
            ->label($label)
            ->icon(Heroicon::OutlinedPlus)
            ->model(ShippingRule::class)
            ->createAnother(false)
            ->modalWidth('4xl')
            ->schema(fn (Schema $schema): Schema => ShippingRuleForm::configure(
                $schema,
                lockedGroup: $group,
                defaultMethodId: $this->shippingMethodId,
            ))
            ->using(fn (array $data): ShippingRule => ShippingRuleForm::createFromFormData(
                $data,
                $this->getMountedActionSchema()?->getRawState() ?? [],
            ))
            ->after(fn () => $this->dispatch('shipping-rules-updated'))
            ->visible(fn (): bool => $this->canCreateRules())
            ->authorize(fn (): bool => $this->canCreateRules());
    }

    protected function makeInlineEditAction(ShippingRuleGroup $group, ?Closure $extraVisible = null): EditAction
    {
        $allowed = fn (ShippingRule $record): bool => $this->canUpdateRule($record)
            && ($extraVisible === null || (bool) $extraVisible($record));

        return EditAction::make()
            ->modalWidth('4xl')
            ->schema(fn (Schema $schema): Schema => ShippingRuleForm::configure(
                $schema,
                lockedGroup: $group,
            ))
            ->mutateRecordDataUsing(fn (array $data, ShippingRule $record): array => ShippingRuleForm::hydrate($data, $record))
            ->using(fn (ShippingRule $record, array $data): ShippingRule => ShippingRuleForm::updateFromFormData(
                $record,
                $data,
                $this->getMountedActionSchema()?->getRawState() ?? [],
            ))
            ->after(fn () => $this->dispatch('shipping-rules-updated'))
            ->visible($allowed)
            ->authorize($allowed);
    }

    protected function makeInlineDeleteAction(?Closure $extraVisible = null): DeleteAction
    {
        $allowed = fn (ShippingRule $record): bool => $this->canDeleteRule($record)
            && ($extraVisible === null || (bool) $extraVisible($record));

        return DeleteAction::make()
            ->after(fn () => $this->dispatch('shipping-rules-updated'))
            ->visible($allowed)
            ->authorize($allowed);
    }

    protected function makeReadOnlyViewAction(): Action
    {
        return Action::make('view')
            ->label('View')
            ->icon(Heroicon::OutlinedEye)
            ->color('gray')
            ->url(fn (ShippingRule $record): string => ShippingRuleResource::getUrl('view', ['record' => $record]))
            ->visible(fn (ShippingRule $record): bool => ! $this->canUpdateRule($record)
                && (auth()->user()?->can('view', $record) ?? false));
    }

    /**
     * Warn when a Price limit action stops automatic Shopify Shipping on a
     * method where Shopify postage is possible, or when a Service Routing rule
     * targets a source this method's postage-source rows do not allow.
     */
    protected function warningFor(ShippingRule $rule): ?string
    {
        if ($rule->group === ShippingRuleGroup::Routing) {
            $action = $rule->actions->first();

            if ($action instanceof ShippingRuleAction) {
                return RoutingChoiceAction::sourceMismatchWarningForMethods(
                    new Collection([$this->method()]),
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
}
