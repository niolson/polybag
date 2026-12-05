<?php

namespace App\Filament\Resources\ShippingMethodResource\RelationManagers;

use App\Enums\OtdrProtectedOrders;
use App\Enums\SpecialServiceMode;
use App\Filament\Resources\ShippingMethodResource\Widgets\MethodAlsoRateShopRulesTable;
use App\Filament\Resources\ShippingMethodResource\Widgets\MethodGuardrailRulesTable;
use App\Filament\Resources\ShippingMethodResource\Widgets\MethodRoutingRulesTable;
use App\Models\CarrierService;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodPostageSource;
use App\Models\ShippingRule;
use App\Models\SpecialService;
use App\Policies\ShippingRulePolicy;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Livewire as LivewireComponent;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Filament\View\PanelsRenderHook;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Livewire\Attributes\On;

/**
 * Single-place automation view on a Shipping Method (`shipping-rules-redesign/04`):
 *
 * 1. Guardrails & Options applying to this method (method-scoped inline edit + all-method link-out).
 * 2. Service Routing (Prefer / Require in priority order with drag-to-reorder, plus additive Also rate-shop).
 * 3. Baseline Policy summary (default rate-shopped services, postage sources / OTDR, commitment & late-rate fallback).
 *
 * Respects {@see ShippingRulePolicy} throughout: Admins have full
 * inline management on the Edit page; Managers see the full Playbook read-only.
 */
class AutomationPlaybookRelationManager extends RelationManager
{
    protected static string $relationship = 'shippingRules';

    protected static ?string $title = 'Automation Playbook';

    #[On('shipping-rules-updated')]
    public function refreshPlaybook(): void {}

    /**
     * Shown on the Edit page and on the Manager's read-only View page.
     */
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return auth()->user()?->can('viewAny', ShippingRule::class) ?? false;
    }

    public function table(Table $table): Table
    {
        return $table;
    }

    public function content(Schema $schema): Schema
    {
        $methodId = (int) $this->method()->getKey();

        return $schema
            ->components([
                RenderHook::make(PanelsRenderHook::RESOURCE_RELATION_MANAGER_BEFORE),
                LivewireComponent::make(MethodGuardrailRulesTable::class, fn (): array => [
                    'shippingMethodId' => $methodId,
                    'readOnly' => $this->isReadOnly(),
                ])->key("method-guardrails-{$methodId}"),
                LivewireComponent::make(MethodRoutingRulesTable::class, fn (): array => [
                    'shippingMethodId' => $methodId,
                    'readOnly' => $this->isReadOnly(),
                ])->key("method-routing-{$methodId}"),
                LivewireComponent::make(MethodAlsoRateShopRulesTable::class, fn (): array => [
                    'shippingMethodId' => $methodId,
                    'readOnly' => $this->isReadOnly(),
                ])
                    ->key("method-also-rate-shop-{$methodId}")
                    ->visible(fn (): bool => $this->hasAlsoRateShopRules()),
                View::make('filament.resources.shipping-methods.baseline-policy-summary')
                    ->viewData(fn (): array => $this->baselinePolicyData()),
                RenderHook::make(PanelsRenderHook::RESOURCE_RELATION_MANAGER_AFTER),
            ]);
    }

    public function hasAlsoRateShopRules(): bool
    {
        return ShippingRule::query()
            ->alsoRateShop()
            ->whereHas('shippingMethods', fn (Builder $query) => $query->whereKey($this->method()->getKey()))
            ->exists();
    }

    /**
     * Read-only baseline policy recap for section 3 of the playbook.
     *
     * @return array{
     *     defaultServices: list<array{label: string, active: bool}>,
     *     postageSources: list<array{label: string, scope: string, otdr: ?string}>,
     *     commitmentLabel: string,
     *     lateRateLabel: string,
     *     methodSpecialServices: list<string>,
     * }
     */
    public function baselinePolicyData(): array
    {
        $method = $this->method()->fresh([
            'carrierServices.carrier',
            'postageSources',
            'specialServices',
        ]) ?? $this->method()->loadMissing([
            'carrierServices.carrier',
            'postageSources',
            'specialServices',
        ]);

        $defaultServices = $method->carrierServices
            ->map(fn (CarrierService $service): array => [
                'label' => "{$service->carrier->label()} {$service->name}",
                'active' => (bool) ($service->active && $service->carrier->active),
            ])
            ->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();

        $postageSources = $method->postageSources
            ->sortBy(fn (ShippingMethodPostageSource $source): string => $source->source_kind->label())
            ->map(function (ShippingMethodPostageSource $source): array {
                $otdr = $source->otdr_protection_orders?->isNotEmpty()
                    ? $source->otdr_protection_orders
                        ->map(fn (OtdrProtectedOrders $kind): string => $kind->getLabel())
                        ->join(', ')
                    : null;

                return [
                    'label' => $source->source_kind->label(),
                    'scope' => $source->allowsUnlistedServices()
                        ? $source->source_kind->unlistedServicesLabel()
                        : $source->source_kind->listedServicesLabel(),
                    'otdr' => $otdr,
                ];
            })
            ->values()
            ->all();

        $commitmentLabel = filled($method->commitment_days)
            ? "{$method->commitment_days} business ".Str::plural('day', (int) $method->commitment_days)
            : "Order's deliver-by date only (no default commitment)";

        $lateRateLabel = $method->excludes_late_rates
            ? 'Leave for a person to ship'
            : 'Buy the cheapest late rate';

        $methodSpecialServices = $method->specialServices
            ->map(function (SpecialService $service): ?string {
                $pivot = $service->getRelationValue('pivot');
                $rawMode = $pivot instanceof Model ? (string) $pivot->getAttribute('mode') : '';
                $mode = SpecialServiceMode::tryFrom($rawMode);

                if (! in_array($mode, [SpecialServiceMode::Required, SpecialServiceMode::Default], true)) {
                    return null;
                }

                $modeLabel = $mode === SpecialServiceMode::Required ? 'Required' : 'When supported';

                return "{$service->name} ({$modeLabel})";
            })
            ->filter()
            ->values()
            ->all();

        return [
            'defaultServices' => $defaultServices,
            'postageSources' => $postageSources,
            'commitmentLabel' => $commitmentLabel,
            'lateRateLabel' => $lateRateLabel,
            'methodSpecialServices' => $methodSpecialServices,
        ];
    }

    private function method(): ShippingMethod
    {
        /** @var ShippingMethod */
        return $this->getOwnerRecord();
    }
}
