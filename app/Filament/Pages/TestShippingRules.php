<?php

namespace App\Filament\Pages;

use App\DataTransferObjects\Shipping\HypotheticalPackageInput;
use App\Enums\AmazonOrderProgram;
use App\Enums\DestinationZone;
use App\Enums\ShipmentStatus;
use App\Filament\Resources\ShippingMethodResource;
use App\Filament\Resources\ShippingRules\ShippingRuleResource;
use App\Models\Channel;
use App\Models\Client;
use App\Models\Shipment;
use App\Models\ShippingMethod;
use App\Models\ShippingRule;
use App\Policies\ShippingRulePolicy;
use App\Services\AddressReferenceService;
use App\Services\SettingsService;
use App\Services\ShippingRules\ShippingRuleSimulator;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

/**
 * Dry-run Phase 1 "Test rules" simulator (`shipping-rules-redesign/06`).
 *
 * Accessible to Admins and Managers ({@see ShippingRulePolicy::viewAny()}) from
 * both the Shipping Rules list and each Shipping Method page. Evaluates rules
 * without writing to the database or calling any carrier rating API.
 */
class TestShippingRules extends Page implements HasForms
{
    use InteractsWithForms;

    public const MODE_SHIPMENT = 'shipment';

    public const MODE_HYPOTHETICAL = 'hypothetical';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public ?int $fromShippingMethodId = null;

    /**
     * Cached plain-array simulation result so unrelated Livewire requests
     * (such as typing in the open-Shipment search input) do not re-run rule
     * evaluation or catalog queries.
     *
     * @var array<string, mixed>|null
     */
    public ?array $simulationSnapshot = null;

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.test-shipping-rules';

    protected static ?string $slug = 'test-shipping-rules';

    protected static ?string $title = 'Test Shipping Rules';

    protected ?string $heading = 'Test Shipping Rules';

    public static function canAccess(): bool
    {
        return auth()->user()?->can('viewAny', ShippingRule::class) ?? false;
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        if ($this->fromShippingMethodId !== null) {
            $method = ShippingMethod::query()->find($this->fromShippingMethodId);

            if ($method instanceof ShippingMethod) {
                $methodPage = auth()->user()?->can('update', $method) ? 'edit' : 'view';

                return [
                    ShippingMethodResource::getUrl('index') => 'Shipping Methods',
                    ShippingMethodResource::getUrl($methodPage, ['record' => $method]) => $method->name,
                    '' => 'Test Rules',
                ];
            }
        }

        return [
            ShippingRuleResource::getUrl('index') => 'Shipping Rules',
            '' => 'Test Rules',
        ];
    }

    protected function getHeaderActions(): array
    {
        if ($this->fromShippingMethodId !== null) {
            $method = ShippingMethod::query()->find($this->fromShippingMethodId);

            if ($method instanceof ShippingMethod) {
                $methodPage = auth()->user()?->can('update', $method) ? 'edit' : 'view';

                return [
                    Action::make('backToMethod')
                        ->label("Back to {$method->name}")
                        ->icon(Heroicon::OutlinedArrowLeft)
                        ->color('gray')
                        ->url(ShippingMethodResource::getUrl($methodPage, ['record' => $method])),
                    Action::make('shippingRules')
                        ->label('Shipping Rules')
                        ->icon(Heroicon::OutlinedFunnel)
                        ->color('gray')
                        ->url(ShippingRuleResource::getUrl('index')),
                ];
            }
        }

        return [
            Action::make('backToRules')
                ->label('Back to Shipping Rules')
                ->icon(Heroicon::OutlinedArrowLeft)
                ->color('gray')
                ->url(ShippingRuleResource::getUrl('index')),
        ];
    }

    public function mount(): void
    {
        $requestedMethod = request()->query('shipping_method_id');
        $preselectedMethodId = is_numeric($requestedMethod)
            && ShippingMethod::query()->whereKey((int) $requestedMethod)->exists()
            ? (int) $requestedMethod
            : null;

        $this->fromShippingMethodId = $preselectedMethodId;

        $this->form->fill([
            'mode' => $preselectedMethodId !== null ? self::MODE_HYPOTHETICAL : self::MODE_SHIPMENT,
            'shipment_id' => null,
            'shipping_method_id' => $preselectedMethodId,
            'client_id' => null,
            'country' => 'US',
            'region' => null,
            'postal_code' => null,
            'address_type' => 'residential',
            'is_po_box' => false,
            'weight' => null,
            'length' => null,
            'width' => null,
            'height' => null,
            'order_value' => null,
            'item_count' => 1,
            'channel_id' => null,
            'amazon_programs' => [],
        ]);

        if ($preselectedMethodId !== null) {
            $this->runSimulation();
        }
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Test Input')
                    ->description('Switch between a real open Shipment and hypothetical package values. Your inputs stay filled as you tweak values to compare outcomes.')
                    ->schema([
                        ToggleButtons::make('mode')
                            ->label('Input Mode')
                            ->options([
                                self::MODE_SHIPMENT => 'Test an open Shipment',
                                self::MODE_HYPOTHETICAL => 'Enter hypothetical package',
                            ])
                            ->icons([
                                self::MODE_SHIPMENT => Heroicon::OutlinedTruck,
                                self::MODE_HYPOTHETICAL => Heroicon::OutlinedCube,
                            ])
                            ->inline()
                            ->grouped()
                            ->live()
                            ->afterStateUpdated(function (): void {
                                $this->refreshSimulationIfReady();
                            }),
                        Select::make('shipment_id')
                            ->label('Open Shipment')
                            ->placeholder('Search by shipment reference, recipient, city, or postal code…')
                            ->searchable()
                            ->options(fn (): array => $this->recentOpenShipmentOptions())
                            ->getSearchResultsUsing(fn (string $search): array => $this->searchOpenShipments($search))
                            ->getOptionLabelUsing(fn (mixed $value): ?string => $this->openShipmentLabel($value))
                            ->live()
                            ->afterStateUpdated(function (): void {
                                $this->refreshSimulationIfReady();
                            })
                            ->visible(fn (Get $get): bool => $get('mode') === self::MODE_SHIPMENT)
                            ->helperText('Uses the shipment\'s real method, client, validated destination, items, value, channel, Amazon programs, and active Package Draft weight and dimensions when present.'),
                        Grid::make(['default' => 1, 'md' => 3])
                            ->visible(fn (Get $get): bool => $get('mode') === self::MODE_HYPOTHETICAL)
                            ->schema([
                                Select::make('shipping_method_id')
                                    ->label('Shipping Method')
                                    ->options(fn (): array => $this->shippingMethodOptions())
                                    ->searchable()
                                    ->preload()
                                    ->placeholder('Select a shipping method')
                                    ->live()
                                    ->afterStateUpdated(function (): void {
                                        $this->refreshSimulationIfReady();
                                    }),
                                Select::make('client_id')
                                    ->label('Client')
                                    ->options(fn (): array => Client::query()
                                        ->where('active', true)
                                        ->orderBy('name')
                                        ->pluck('name', 'id')
                                        ->all())
                                    ->searchable()
                                    ->preload()
                                    ->placeholder('Unspecified (all-client rules only)')
                                    ->visible(fn (): bool => (bool) app(SettingsService::class)->get('multi_client_enabled', false))
                                    ->live()
                                    ->afterStateUpdated(function (): void {
                                        $this->refreshSimulationIfReady();
                                    }),
                                Select::make('channel_id')
                                    ->label('Sales Channel')
                                    ->options(fn (): array => Channel::query()
                                        ->orderBy('name')
                                        ->pluck('name', 'id')
                                        ->all())
                                    ->searchable()
                                    ->preload()
                                    ->placeholder('Unspecified')
                                    ->live()
                                    ->afterStateUpdated(function (): void {
                                        $this->refreshSimulationIfReady();
                                    }),
                                Select::make('country')
                                    ->label('Destination Country')
                                    ->options(fn (): array => app(AddressReferenceService::class)->getCountryOptions())
                                    ->searchable()
                                    ->default('US')
                                    ->live()
                                    ->afterStateUpdated(function (Get $get, Set $set, mixed $state): void {
                                        $country = strtoupper(trim((string) $state));
                                        $regions = $this->regionOptionsForCountry($country);
                                        $currentRegion = $get('region');

                                        if (! is_string($currentRegion) || ! array_key_exists($currentRegion, $regions)) {
                                            $set('region', null);
                                        }

                                        if ($country !== 'US') {
                                            $set('is_po_box', false);
                                        }

                                        $this->refreshSimulationIfReady();
                                    }),
                                Select::make('region')
                                    ->label(fn (Get $get): string => app(AddressReferenceService::class)
                                        ->getAdministrativeAreaLabel(strtoupper(trim((string) ($get('country') ?: 'US')))))
                                    ->options(fn (Get $get): array => $this->regionOptionsForCountry((string) ($get('country') ?? '')))
                                    ->searchable()
                                    ->placeholder('Unspecified')
                                    ->visible(fn (Get $get): bool => $this->regionOptionsForCountry((string) ($get('country') ?? '')) !== [])
                                    ->live()
                                    ->afterStateUpdated(function (): void {
                                        $this->refreshSimulationIfReady();
                                    }),
                                TextInput::make('postal_code')
                                    ->label('Postal Code')
                                    ->placeholder('e.g. 99501')
                                    ->maxLength(32)
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(function (): void {
                                        $this->refreshSimulationIfReady();
                                    }),
                                Select::make('address_type')
                                    ->label('Address Type')
                                    ->options([
                                        'residential' => 'Residential',
                                        'commercial' => 'Commercial',
                                    ])
                                    ->default('residential')
                                    ->selectablePlaceholder(false)
                                    ->live()
                                    ->afterStateUpdated(function (): void {
                                        $this->refreshSimulationIfReady();
                                    }),
                                TextInput::make('weight')
                                    ->label('Package Weight')
                                    ->suffix('lbs')
                                    ->numeric()
                                    ->minValue(0)
                                    ->step(0.01)
                                    ->placeholder('e.g. 2.5')
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(function (): void {
                                        $this->refreshSimulationIfReady();
                                    }),
                                TextInput::make('length')
                                    ->label('Length')
                                    ->suffix('in')
                                    ->numeric()
                                    ->minValue(0)
                                    ->step(0.01)
                                    ->placeholder('e.g. 12')
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(function (): void {
                                        $this->refreshSimulationIfReady();
                                    }),
                                TextInput::make('width')
                                    ->label('Width')
                                    ->suffix('in')
                                    ->numeric()
                                    ->minValue(0)
                                    ->step(0.01)
                                    ->placeholder('e.g. 10')
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(function (): void {
                                        $this->refreshSimulationIfReady();
                                    }),
                                TextInput::make('height')
                                    ->label('Height')
                                    ->suffix('in')
                                    ->numeric()
                                    ->minValue(0)
                                    ->step(0.01)
                                    ->placeholder('e.g. 8')
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(function (): void {
                                        $this->refreshSimulationIfReady();
                                    }),
                                TextInput::make('order_value')
                                    ->label('Order Value')
                                    ->prefix('$')
                                    ->suffix('USD')
                                    ->numeric()
                                    ->minValue(0)
                                    ->step(0.01)
                                    ->placeholder('e.g. 125.00')
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(function (): void {
                                        $this->refreshSimulationIfReady();
                                    }),
                                TextInput::make('item_count')
                                    ->label('Item Count')
                                    ->numeric()
                                    ->integer()
                                    ->minValue(0)
                                    ->placeholder('e.g. 1')
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(function (): void {
                                        $this->refreshSimulationIfReady();
                                    }),
                                Select::make('amazon_programs')
                                    ->label('Amazon Program')
                                    ->options(AmazonOrderProgram::class)
                                    ->multiple()
                                    ->placeholder('None')
                                    ->visible(fn (): bool => app(SettingsService::class)->amazonFeaturesEnabled())
                                    ->live()
                                    ->afterStateUpdated(function (): void {
                                        $this->refreshSimulationIfReady();
                                    }),
                                Toggle::make('is_po_box')
                                    ->label('PO Box Address')
                                    ->helperText('Filters candidate services by PO Box capability.')
                                    ->inline(false)
                                    ->visible(fn (Get $get): bool => strtoupper(trim((string) ($get('country') ?? ''))) === 'US')
                                    ->live()
                                    ->afterStateUpdated(function (): void {
                                        $this->refreshSimulationIfReady();
                                    }),
                            ]),
                    ])
                    ->footerActions([
                        Action::make('simulate')
                            ->label('Test Rules')
                            ->icon(Heroicon::OutlinedPlay)
                            ->action(fn () => $this->simulate()),
                    ]),
            ])
            ->statePath('data');
    }

    public function simulate(): void
    {
        $state = $this->data ?? [];
        $mode = (string) ($state['mode'] ?? self::MODE_SHIPMENT);

        if ($mode === self::MODE_SHIPMENT && blank($state['shipment_id'] ?? null)) {
            $this->simulationSnapshot = null;

            Notification::make()
                ->warning()
                ->title('Choose an Open Shipment')
                ->body('Select an open Shipment or switch to hypothetical package inputs.')
                ->send();

            return;
        }

        if ($mode === self::MODE_HYPOTHETICAL && blank($state['shipping_method_id'] ?? null)) {
            $this->simulationSnapshot = null;

            Notification::make()
                ->warning()
                ->title('Choose a Shipping Method')
                ->body('Select a Shipping Method to simulate rules against.')
                ->send();

            return;
        }

        $this->runSimulation();
    }

    public function ruleUrl(int $ruleId): string
    {
        $page = auth()->user()?->can('create', ShippingRule::class) ? 'edit' : 'view';

        return ShippingRuleResource::getUrl($page, ['record' => $ruleId]);
    }

    private function refreshSimulationIfReady(): void
    {
        $state = $this->data ?? [];
        $mode = (string) ($state['mode'] ?? self::MODE_SHIPMENT);

        $ready = $mode === self::MODE_SHIPMENT
            ? filled($state['shipment_id'] ?? null)
            : filled($state['shipping_method_id'] ?? null);

        if (! $ready) {
            $this->simulationSnapshot = null;

            return;
        }

        $this->runSimulation();
    }

    private function runSimulation(): void
    {
        $state = $this->data ?? [];
        $mode = (string) ($state['mode'] ?? self::MODE_SHIPMENT);
        $simulator = app(ShippingRuleSimulator::class);

        if ($mode === self::MODE_SHIPMENT) {
            $shipmentId = is_numeric($state['shipment_id'] ?? null) ? (int) $state['shipment_id'] : null;

            if ($shipmentId === null) {
                $this->simulationSnapshot = null;

                return;
            }

            $shipment = Shipment::query()
                ->where('status', ShipmentStatus::Open)
                ->find($shipmentId);

            $this->simulationSnapshot = $shipment instanceof Shipment
                ? $simulator->simulateShipment($shipment)->toViewArray()
                : null;

            return;
        }

        $methodId = is_numeric($state['shipping_method_id'] ?? null) ? (int) $state['shipping_method_id'] : null;

        if ($methodId === null) {
            $this->simulationSnapshot = null;

            return;
        }

        $amazonPrograms = [];

        foreach ((array) ($state['amazon_programs'] ?? []) as $programValue) {
            $program = $programValue instanceof AmazonOrderProgram
                ? $programValue
                : (is_string($programValue) ? AmazonOrderProgram::tryFrom($programValue) : null);

            if ($program !== null) {
                $amazonPrograms[] = $program;
            }
        }

        $input = new HypotheticalPackageInput(
            shippingMethodId: $methodId,
            clientId: is_numeric($state['client_id'] ?? null) ? (int) $state['client_id'] : null,
            country: filled($state['country'] ?? null) ? (string) $state['country'] : null,
            region: filled($state['region'] ?? null) ? (string) $state['region'] : null,
            postalCode: filled($state['postal_code'] ?? null) ? (string) $state['postal_code'] : null,
            addressType: ($state['address_type'] ?? 'residential') === 'commercial' ? 'commercial' : 'residential',
            isPoBox: (bool) ($state['is_po_box'] ?? false),
            weight: is_numeric($state['weight'] ?? null) ? (float) $state['weight'] : null,
            orderValue: is_numeric($state['order_value'] ?? null) ? (float) $state['order_value'] : null,
            itemCount: is_numeric($state['item_count'] ?? null) ? (int) $state['item_count'] : null,
            channelId: is_numeric($state['channel_id'] ?? null) ? (int) $state['channel_id'] : null,
            amazonPrograms: $amazonPrograms,
            length: is_numeric($state['length'] ?? null) ? (float) $state['length'] : null,
            width: is_numeric($state['width'] ?? null) ? (float) $state['width'] : null,
            height: is_numeric($state['height'] ?? null) ? (float) $state['height'] : null,
        );

        $this->simulationSnapshot = $simulator->simulateHypothetical($input)->toViewArray();
    }

    /**
     * Active shipping methods, plus the pre-selected method when launched from
     * an inactive Shipping Method page so the select displays it rather than
     * appearing blank.
     *
     * @return array<int, string>
     */
    private function shippingMethodOptions(): array
    {
        return ShippingMethod::query()
            ->where('active', true)
            ->when(
                $this->fromShippingMethodId !== null,
                fn (Builder $query) => $query->orWhereKey($this->fromShippingMethodId),
            )
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (ShippingMethod $method): array => [
                $method->id => $method->active ? $method->name : "{$method->name} (Inactive)",
            ])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    private function regionOptionsForCountry(string $country): array
    {
        $country = strtoupper(trim($country));

        if ($country === '') {
            return [];
        }

        $options = app(AddressReferenceService::class)->getSubdivisionOptions($country);

        if ($country === 'US') {
            $territories = DestinationZone::UsTerritories->states();

            foreach ($territories as $territory) {
                unset($options[$territory]);
            }
        }

        return $options;
    }

    /**
     * @return array<int, string>
     */
    private function recentOpenShipmentOptions(): array
    {
        return Shipment::query()
            ->where('status', ShipmentStatus::Open)
            ->with('shippingMethod')
            ->latest('id')
            ->limit(25)
            ->get()
            ->mapWithKeys(fn (Shipment $shipment): array => [$shipment->id => $this->formatShipmentOption($shipment)])
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function searchOpenShipments(string $search): array
    {
        $term = trim($search);

        return Shipment::query()
            ->where('status', ShipmentStatus::Open)
            ->with('shippingMethod')
            ->when($term !== '', function (Builder $query) use ($term): void {
                $like = '%'.$term.'%';
                $query->where(function (Builder $q) use ($like): void {
                    $q->where('shipment_reference', 'like', $like)
                        ->orWhere('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)
                        ->orWhere('city', 'like', $like)
                        ->orWhere('postal_code', 'like', $like);
                });
            })
            ->latest('id')
            ->limit(50)
            ->get()
            ->mapWithKeys(fn (Shipment $shipment): array => [$shipment->id => $this->formatShipmentOption($shipment)])
            ->all();
    }

    private function openShipmentLabel(mixed $value): ?string
    {
        if (! is_numeric($value)) {
            return null;
        }

        $shipment = Shipment::query()
            ->with('shippingMethod')
            ->find((int) $value);

        return $shipment instanceof Shipment ? $this->formatShipmentOption($shipment) : null;
    }

    private function formatShipmentOption(Shipment $shipment): string
    {
        $reference = filled($shipment->shipment_reference)
            ? $shipment->shipment_reference
            : "Shipment #{$shipment->id}";

        $recipient = trim(($shipment->first_name ?? '').' '.($shipment->last_name ?? ''));
        $location = implode(', ', array_filter([
            $shipment->validated_city ?? $shipment->city,
            $shipment->validated_state_or_province ?? $shipment->state_or_province,
            $shipment->validated_country ?? $shipment->country,
        ]));
        $method = $shipment->shippingMethod !== null ? $shipment->shippingMethod->name : 'No method';

        $details = implode(' · ', array_filter([$recipient, $location]));

        return $details !== ''
            ? "{$reference} — {$details} ({$method})"
            : "{$reference} ({$method})";
    }
}
