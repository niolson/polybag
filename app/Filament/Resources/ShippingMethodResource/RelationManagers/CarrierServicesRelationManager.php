<?php

namespace App\Filament\Resources\ShippingMethodResource\RelationManagers;

use App\Enums\ShippingRuleGroup;
use App\Filament\Resources\ShippingRules\Schemas\ShippingRuleForm;
use App\Filament\Resources\ShippingRules\ShippingRuleResource;
use App\Filament\Support\CarrierLogoColumn;
use App\Models\CarrierService;
use App\Models\ShippingMethod;
use App\Models\ShippingRule;
use App\Services\ShippingRules\Actions\AlsoRateShopAction;
use App\Services\ShippingRules\Actions\PreferAction;
use App\Services\ShippingRules\Actions\RequireAction;
use Filament\Actions;
use Filament\Forms;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\View\PanelsRenderHook;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\On;

/**
 * The default services this shipping method rate-shops, plus a read-only
 * "Also used by rules" summary derived live from enabled Service Routing rules
 * targeting this method (`shipping-rules-redesign/04`).
 */
class CarrierServicesRelationManager extends RelationManager
{
    protected static string $relationship = 'carrierServices';

    #[On('shipping-rules-updated')]
    public function refreshAlsoUsedByRules(): void {}

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getTabsContentComponent(),
                RenderHook::make(PanelsRenderHook::RESOURCE_RELATION_MANAGER_BEFORE),
                EmbeddedTable::make(),
                View::make('filament.resources.shipping-methods.also-used-by-rules')
                    ->viewData(fn (): array => [
                        'services' => $this->alsoUsedByRules(),
                    ]),
                RenderHook::make(PanelsRenderHook::RESOURCE_RELATION_MANAGER_AFTER),
            ]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Forms\Components\TextInput::make('name')
                    ->required()
                    ->maxLength(255),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->columns([
                CarrierLogoColumn::make('carrier.name', fn ($record) => $record->carrier),
                Tables\Columns\TextColumn::make('service_code'),
                Tables\Columns\TextColumn::make('name'),
                // Nothing buys a service unless it and its carrier are both
                // active; the Ship page shows its offers grayed out.
                Tables\Columns\IconColumn::make('active')
                    ->label('Active')
                    ->boolean()
                    ->state(fn (CarrierService $record): bool => $record->active && $record->carrier?->active)
                    ->tooltip(fn (CarrierService $record): ?string => match (true) {
                        ! $record->active => 'Inactive: nothing buys this service. Its offers show grayed out on the Ship page.',
                        ! $record->carrier?->active => "{$record->carrier?->label()} is inactive: nothing buys this service. Its offers show grayed out on the Ship page.",
                        default => null,
                    }),
            ])
            ->headerActions([
                Actions\AttachAction::make()
                    ->preloadRecordSelect(),
            ])
            ->recordActions([
                Actions\DetachAction::make(),
            ])
            ->groupedBulkActions([
                Actions\DetachBulkAction::make(),
            ]);
    }

    /**
     * Active catalog services named by enabled Service Routing rules targeting
     * this method that are not in the method's default rate-shopping list.
     *
     * @return list<array{
     *     service_id: int,
     *     carrier_label: string,
     *     service_name: string,
     *     display_name: string,
     *     service_code: string,
     *     rules: list<array{id: int, name: string, url: string, clients: list<string>}>,
     * }>
     */
    public function alsoUsedByRules(): array
    {
        $method = $this->method();
        $defaultServiceIds = $method->carrierServices()
            ->pluck('carrier_services.id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $rules = ShippingRule::query()
            ->where('enabled', true)
            ->where('group', ShippingRuleGroup::Routing->value)
            ->whereHas('shippingMethods', fn (Builder $query) => $query->whereKey($method->getKey()))
            ->with([
                'clients:id,name',
                'actions.targetServices.carrier',
            ])
            ->inListOrder()
            ->get();

        $multiClient = ShippingRuleForm::multiClientEnabled();
        $routingTypes = [PreferAction::KEY, RequireAction::KEY, AlsoRateShopAction::KEY];

        /** @var array<int, array{service_id: int, carrier_label: string, service_name: string, display_name: string, service_code: string, rules: array<int, array{id: int, name: string, url: string, clients: list<string>}>}> $byService */
        $byService = [];

        foreach ($rules as $rule) {
            $ruleUrl = ShippingRuleResource::getUrl(
                auth()->user()?->can('update', $rule) ? 'edit' : 'view',
                ['record' => $rule],
            );
            $clients = $multiClient
                ? $rule->clients->sortBy('name')->pluck('name')->values()->all()
                : [];

            foreach ($rule->actions as $action) {
                if (! in_array($action->type, $routingTypes, true)) {
                    continue;
                }

                foreach ($action->targetServices as $service) {
                    $serviceId = (int) $service->id;

                    if (in_array($serviceId, $defaultServiceIds, true)) {
                        continue;
                    }

                    if (! $service->active || ! $service->carrier->active) {
                        continue;
                    }

                    if (! isset($byService[$serviceId])) {
                        $byService[$serviceId] = [
                            'service_id' => $serviceId,
                            'carrier_label' => $service->carrier->label(),
                            'service_name' => $service->name,
                            'display_name' => $service->displayName(),
                            'service_code' => $service->service_code,
                            'rules' => [],
                        ];
                    }

                    $byService[$serviceId]['rules'][(int) $rule->id] = [
                        'id' => (int) $rule->id,
                        'name' => $rule->name,
                        'url' => $ruleUrl,
                        'clients' => $clients,
                    ];
                }
            }
        }

        $entries = array_map(
            fn (array $entry): array => [
                ...$entry,
                'rules' => array_values($entry['rules']),
            ],
            array_values($byService),
        );

        usort($entries, function (array $a, array $b): int {
            $carrierComparison = strcasecmp($a['carrier_label'], $b['carrier_label']);

            return $carrierComparison !== 0
                ? $carrierComparison
                : strcasecmp($a['service_name'], $b['service_name']);
        });

        return $entries;
    }

    private function method(): ShippingMethod
    {
        /** @var ShippingMethod */
        return $this->getOwnerRecord();
    }
}
