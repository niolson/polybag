<?php

namespace App\Filament\Resources;

use App\DataTransferObjects\ShipmentContents\ContentsMakeup;
use App\DataTransferObjects\Shipping\AddressData;
use App\Enums\AmazonOrderProgram;
use App\Enums\Deliverability;
use App\Enums\DutiesTerms;
use App\Enums\PackSlipState;
use App\Enums\PickingStatus;
use App\Enums\RecipientTaxIdType;
use App\Enums\Role;
use App\Enums\ShipByDue;
use App\Enums\ShipmentStatus;
use App\Enums\ShipmentStatusOrigin;
use App\Enums\TaxRegistrationRegime;
use App\Filament\Concerns\InteractsWithScoutSearch;
use App\Filament\Pages\UnmappedChannelReferences;
use App\Filament\Pages\UnmappedShippingReferences;
use App\Filament\Resources\PickBatches\PickBatchResource;
use App\Filament\Resources\ShipmentResource\Pages;
use App\Filament\Resources\ShipmentResource\RelationManagers\PackagesRelationManager;
use App\Filament\Resources\ShipmentResource\RelationManagers\ShipmentItemsRelationManager;
use App\Filament\Support\AddressForm;
use App\Filament\Support\FilterSection;
use App\Filament\Support\NavigationBadgeCache;
use App\Models\BoxSize;
use App\Models\Location;
use App\Models\Product;
use App\Models\Shipment;
use App\Services\AddressReferenceService;
use App\Services\BatchLabelService;
use App\Services\PickBatchService;
use App\Services\SettingsService;
use App\Services\ShipmentContentsSummary;
use App\Services\ShipmentHoldService;
use App\Support\ExportItn;
use BackedEnum;
use Closure;
use DomainException;
use Filament\Actions;
use Filament\Forms;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationGroup;
use Filament\Resources\Resource;
use Filament\Schemas\Components;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\IconPosition;
use Filament\Tables;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Livewire\Component;

class ShipmentResource extends Resource
{
    use InteractsWithScoutSearch;

    protected static ?string $model = Shipment::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-truck';

    protected static \UnitEnum|string|null $navigationGroup = 'Fulfillment';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'shipment_reference';

    public const HOLD_STATUS_HELD = 'held';

    public const HOLD_STATUS_NOT_HELD = 'not_held';

    public const HOLD_STATUS_AWAITING_VALIDATION = 'awaiting_validation';

    private const ON_HOLD_BADGE = 'On Hold';

    private const AWAITING_VALIDATION_BADGE = 'Awaiting validation';

    /**
     * The URL of the Shipments list on its Open tab, narrowed by any of its
     * filters given. Every link to open Shipments is built here, so none can
     * name a filter the list does not read.
     *
     * @param  self::HOLD_STATUS_*|null  $holdStatus
     */
    public static function openShipmentsUrl(
        ?int $clientId = null,
        ?int $channelId = null,
        ?int $shippingMethodId = null,
        ?ShipByDue $shipByDue = null,
        ?Deliverability $deliverability = null,
        bool $withoutChannel = false,
        bool $withoutShippingMethod = false,
        ?string $holdStatus = null,
        bool $addressConfirmed = false,
    ): string {
        $parameters = ['status_tab' => ShipmentStatus::Open->value];

        $filters = array_filter([
            'client' => $clientId === null ? null : ['value' => $clientId],
            'channel' => $channelId === null ? null : ['value' => $channelId],
            'shipping_method' => $shippingMethodId === null ? null : ['value' => $shippingMethodId],
            'ship_by_due' => $shipByDue === null ? null : ['value' => $shipByDue->value],
            'deliverability' => $deliverability === null ? null : ['value' => $deliverability->value],
            'no_channel' => $withoutChannel ? ['isActive' => true] : null,
            'needs_shipping_method' => $withoutShippingMethod ? ['isActive' => true] : null,
            'hold_status' => $holdStatus === null ? null : ['value' => $holdStatus],
            'held_address_confirmed' => $addressConfirmed ? ['isActive' => true] : null,
        ], fn (?array $filter): bool => $filter !== null);

        if ($filters !== []) {
            $parameters['filters'] = $filters;
        }

        return static::getUrl('index', $parameters);
    }

    /**
     * The URL of the Shipments list filtered to open shipments with no method.
     */
    public static function needsShippingMethodUrl(): string
    {
        return static::openShipmentsUrl(withoutShippingMethod: true);
    }

    /**
     * Said on the status field when the source closed the order, so a manager
     * changing it knows they are overriding the source (`order-reconciliation/02`).
     */
    public static function closedBySourceNotice(?Shipment $record): ?string
    {
        if (! $record?->wasClosedBySource()) {
            return null;
        }

        $source = $record->dataSource->name ?? 'The connection';
        $when = $record->status_changed_at?->timezone(Location::timezone())->format('M j, Y g:i A');

        return "{$source} reported this order ".strtolower((string) $record->status->getLabel())
            .($when !== null ? " on {$when}" : '')
            .'. Changing it here overrides the connection.';
    }

    /**
     * Who set the status and when, under the status on the Shipment view.
     */
    private static function statusOriginText(Shipment $record): ?string
    {
        if ($record->status_origin === null) {
            return null;
        }

        return $record->status_origin->getLabel()
            .($record->status_changed_at ? ', '.$record->status_changed_at->timezone(Location::timezone())->format('M j, Y g:i A') : '');
    }

    /**
     * Where the Shipment is going: "City, ST" in the United States (a military
     * post office keeps its APO/FPO/DPO city), the country's name abroad.
     */
    public static function destinationText(Shipment $record): ?string
    {
        $address = AddressData::fromShipment($record);

        if ($address->country !== 'US') {
            return app(AddressReferenceService::class)->getCountryOptions()[$address->country] ?? $address->country;
        }

        return collect([$address->city, $address->stateOrProvince])->filter(fn (?string $part): bool => filled($part))->join(', ') ?: null;
    }

    private static function flagsMissingMethod(Shipment $record): bool
    {
        return $record->status === ShipmentStatus::Open && $record->needsShippingMethod();
    }

    /**
     * The Status column's badges: the status, then a hold or the validation
     * gate when either is in force on an open Shipment.
     *
     * @return list<ShipmentStatus|string>
     */
    private static function statusBadges(Shipment $record): array
    {
        return array_values(array_filter([
            $record->status,
            $record->hasActiveHold() ? self::ON_HOLD_BADGE : null,
            $record->hasActiveValidationGate() ? self::AWAITING_VALIDATION_BADGE : null,
        ]));
    }

    /**
     * Awaiting validation is offered only while the validation gate is on: with
     * it off nothing waits, and the Deliverability filter's *Not checked*
     * answers "not validated yet".
     *
     * @return array<string, string>
     */
    private static function holdStatusOptions(): array
    {
        $options = [
            self::HOLD_STATUS_HELD => 'On hold',
            self::HOLD_STATUS_NOT_HELD => 'Not on hold',
        ];

        if (app(SettingsService::class)->addressValidationGateEnabled()) {
            $options[self::HOLD_STATUS_AWAITING_VALIDATION] = 'Awaiting validation';
        }

        return $options;
    }

    /**
     * A hold counts only on an open Shipment, as the badges show it.
     *
     * @param  Builder<Shipment>  $query
     * @return Builder<Shipment>
     */
    private static function applyHoldStatus(Builder $query, ?string $value): Builder
    {
        return match ($value) {
            self::HOLD_STATUS_HELD => $query->scopes('openHeld'),
            self::HOLD_STATUS_NOT_HELD => $query->where(fn (Builder $query): Builder => $query
                ->where('shipments.status', '!=', ShipmentStatus::Open)
                ->orWhere('shipments.on_hold', false)),
            self::HOLD_STATUS_AWAITING_VALIDATION => app(SettingsService::class)->addressValidationGateEnabled()
                ? $query->where('shipments.status', ShipmentStatus::Open)->where('shipments.awaiting_validation', true)
                : $query,
            default => $query,
        };
    }

    private static function putOnHoldBulkAction(): Actions\BulkAction
    {
        return Actions\BulkAction::make('put-on-hold')
            ->label('Put on Hold')
            ->icon('heroicon-o-pause-circle')
            ->authorize(fn (): bool => auth()->user()->can('holdAny', Shipment::class))
            ->schema([
                Forms\Components\TextInput::make('hold_reason')
                    ->label('Reason')
                    ->required()
                    ->maxLength(ShipmentHoldService::MAX_REASON_LENGTH),
            ])
            ->modalHeading('Put on Hold')
            ->modalDescription('Keep the selected open shipments off the floor until a manager releases them. Shipments already on hold keep their reason.')
            ->modalSubmitActionLabel('Put on Hold')
            ->action(function (Collection $records, array $data): void {
                $service = app(ShipmentHoldService::class);
                $user = auth()->user();
                $held = 0;
                $notOpen = 0;
                $alreadyHeld = 0;
                $changedMeanwhile = 0;

                foreach (Shipment::query()->whereKey($records->modelKeys())->get() as $shipment) {
                    if ($shipment->status !== ShipmentStatus::Open) {
                        $notOpen++;
                    } elseif ($shipment->isOnHold()) {
                        $alreadyHeld++;
                    } elseif ($service->placeHold($shipment, $data['hold_reason'], $user)) {
                        $held++;
                    } else {
                        // Held or closed by someone else since it was read.
                        $changedMeanwhile++;
                    }
                }

                self::sendHoldResult(
                    "{$held} ".str('shipment')->plural($held).' put on hold',
                    $held,
                    array_filter([
                        $alreadyHeld > 0 ? "{$alreadyHeld} already on hold" : null,
                        $notOpen > 0 ? "{$notOpen} not open" : null,
                        $changedMeanwhile > 0 ? "{$changedMeanwhile} changed by someone else" : null,
                    ]),
                );
            })
            ->deselectRecordsAfterCompletion();
    }

    private static function releaseHoldBulkAction(): Actions\BulkAction
    {
        return Actions\BulkAction::make('release-hold')
            ->label('Release Hold')
            ->icon('heroicon-o-play-circle')
            ->authorize(fn (): bool => auth()->user()->can('holdAny', Shipment::class))
            ->requiresConfirmation()
            ->modalHeading('Release Hold')
            ->modalDescription(function (Collection $records): string {
                $description = 'Release the holds on the selected open shipments so the floor can work on them.';
                $needsReview = $records
                    ->filter(fn (Model $shipment): bool => $shipment instanceof Shipment
                        && $shipment->hasActiveHold()
                        && in_array($shipment->deliverability, Deliverability::needsReview(), true))
                    ->count();

                if ($needsReview > 0) {
                    $description .= " {$needsReview} of them ".($needsReview === 1 ? 'has an address that needs' : 'have addresses that need').' review before shipping.';
                }

                return $description;
            })
            ->modalIconColor('warning')
            ->modalSubmitActionLabel('Release Hold')
            ->action(function (Collection $records): void {
                $service = app(ShipmentHoldService::class);
                $user = auth()->user();
                $released = 0;
                $notOpen = 0;
                $notHeld = 0;
                $changedMeanwhile = 0;

                foreach (Shipment::query()->whereKey($records->modelKeys())->get() as $shipment) {
                    if ($shipment->status !== ShipmentStatus::Open) {
                        $notOpen++;
                    } elseif (! $shipment->isOnHold()) {
                        // Never a gate bypass: that is decided one Shipment
                        // at a time, on its own page.
                        $notHeld++;
                    } elseif ($service->releaseHold($shipment, $user)) {
                        $released++;
                    } else {
                        // Released, updated or closed by someone else since
                        // it was read.
                        $changedMeanwhile++;
                    }
                }

                self::sendHoldResult(
                    "{$released} ".str('hold')->plural($released).' released',
                    $released,
                    array_filter([
                        $notHeld > 0 ? "{$notHeld} not on hold" : null,
                        $notOpen > 0 ? "{$notOpen} not open" : null,
                        $changedMeanwhile > 0 ? "{$changedMeanwhile} changed by someone else" : null,
                    ]),
                );
            })
            ->deselectRecordsAfterCompletion();
    }

    /**
     * @param  list<string>  $skipped
     */
    private static function sendHoldResult(string $title, int $changed, array $skipped): void
    {
        $notification = Notification::make()->title($title);

        if ($skipped !== []) {
            $notification->body('Skipped: '.implode(', ', $skipped).'.');
        }

        ($changed > 0 && $skipped === [] ? $notification->success() : $notification->warning())->send();
    }

    /**
     * Products for the Product filter, by SKU or name. Inactive Products are kept:
     * open orders can still hold them. In multi-client mode the selected Client's
     * catalog only, so two clients' identical SKUs aren't mixed up.
     *
     * @return array<int, string>
     */
    private static function searchProducts(string $search, HasTable $livewire): array
    {
        $multiClient = (bool) app(SettingsService::class)->get('multi_client_enabled', false);
        $clientId = $multiClient ? ($livewire->getTableFilterState('client')['value'] ?? null) : null;
        $pattern = '%'.addcslashes($search, '\\%_').'%';

        return Product::query()
            ->with('client')
            ->when(filled($clientId), fn (Builder $query): Builder => $query->where('client_id', $clientId))
            ->where(fn (Builder $query): Builder => $query
                ->where('sku', 'like', $pattern)
                ->orWhere('name', 'like', $pattern))
            ->orderBy('sku')
            ->limit(50)
            ->get()
            ->mapWithKeys(fn (Product $product): array => [$product->id => self::productLabel($product, $multiClient && blank($clientId))])
            ->all();
    }

    /**
     * @param  array<int, int|string>  $productIds
     * @return array<int, string>
     */
    private static function productLabels(array $productIds): array
    {
        $multiClient = (bool) app(SettingsService::class)->get('multi_client_enabled', false);

        return Product::query()
            ->with('client')
            ->whereKey($productIds)
            ->get()
            ->mapWithKeys(fn (Product $product): array => [$product->id => self::productLabel($product, $multiClient)])
            ->all();
    }

    private static function productLabel(Product $product, bool $withClient): string
    {
        $label = implode(' — ', array_filter([$product->sku, $product->name], filled(...)));

        return $withClient && $product->client !== null ? "{$label} ({$product->client->name})" : $label;
    }

    /**
     * The Product, Total Units and SKUs on Order filters are offered only while the list
     * shows open Shipments; see `ListShipments::showsOnlyOpenShipments()`. The Contents
     * filter follows `ListShipments::offersContentsSummary()`.
     */
    private static function offersContentsFilters(Component $livewire): bool
    {
        return $livewire instanceof Pages\ListShipments && $livewire->showsOnlyOpenShipments();
    }

    /**
     * The Total Units filter's bounds as whole numbers, a blank bound as null.
     *
     * @param  array{min_units?: mixed, max_units?: mixed}  $data
     * @return array{0: ?int, 1: ?int}
     */
    private static function unitBounds(array $data): array
    {
        $bound = fn (mixed $value): ?int => is_numeric($value) && (int) $value >= 0 ? (int) $value : null;

        return [$bound($data['min_units'] ?? null), $bound($data['max_units'] ?? null)];
    }

    public static function getNavigationBadge(): ?string
    {
        $count = NavigationBadgeCache::remember(NavigationBadgeCache::OPEN_SHIPMENTS, function () {
            return Shipment::where('status', ShipmentStatus::Open)->count();
        });

        return $count > 0 ? number_format($count) : null;
    }

    protected static int $globalSearchResultsLimit = 10;

    protected static ?bool $shouldSplitGlobalSearchTerms = false;

    /**
     * @return array<string>
     */
    public static function getGloballySearchableAttributes(): array
    {
        return ['shipment_reference'];
    }

    /**
     * @return array<string, string>
     */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        /** @var Shipment $record */
        // Client, connection and status tell apart Shipments sharing an order reference.
        return array_filter([
            'Name' => trim("{$record->first_name} {$record->last_name}"),
            'Location' => trim("{$record->city}, {$record->state_or_province}"),
            'Client' => $record->client?->name,
            'Connection' => $record->dataSource?->name,
            'Status' => $record->status->getLabel(),
        ]);
    }

    /**
     * Manual Ship's drafts are not Shipments anyone works with, so no list,
     * search or relation built on this resource shows them.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('shipments.status', '!=', ShipmentStatus::Draft);
    }

    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return parent::getGlobalSearchEloquentQuery()->with(['client', 'dataSource']);
    }

    /**
     * "⚠ Shipping method reference is unmapped. Fix it", linking to the page
     * that maps it for someone allowed to open that page.
     *
     * @param  class-string<UnmappedChannelReferences|UnmappedShippingReferences>  $page
     */
    private static function unmappedWarning(string $reference, string $page): HtmlString
    {
        $warning = '⚠ '.e($reference).' reference is unmapped.';

        if (! $page::canAccess()) {
            return new HtmlString($warning);
        }

        return new HtmlString($warning.' <a href="'.e($page::getUrl()).'" class="text-primary-600 hover:underline dark:text-primary-400">Fix it</a>');
    }

    public static function form(Schema $form): Schema
    {
        return $form
            ->columns(2)
            ->schema([
                // Left column — Shipment Details
                Section::make('Shipment Details')
                    // ->inlineLabel()
                    ->schema([
                        Forms\Components\TextInput::make('shipment_reference')
                            ->maxLength(255),
                        Forms\Components\Select::make('status')
                            ->options(ShipmentStatus::selectable())
                            ->disabled(fn (): bool => ! auth()->user()?->role->isAtLeast(Role::Manager))
                            ->helperText(fn (?Shipment $record): ?string => self::closedBySourceNotice($record))
                            ->visibleOn('edit'),
                        Forms\Components\Select::make('channel_id')
                            ->relationship('channel', 'name')
                            ->required(),
                        Forms\Components\Select::make('shipping_method_id')
                            ->relationship('shippingMethod', 'name')
                            ->required(),
                        Forms\Components\TextInput::make('value')
                            ->numeric()
                            ->suffix(fn (Get $get): string => strtoupper((string) ($get('currency') ?: Shipment::DEFAULT_CURRENCY))),
                        // What the value and every item's value are in (`order-currency/01`); fixed once a Label declares them.
                        Forms\Components\TextInput::make('currency')
                            ->default(Shipment::DEFAULT_CURRENCY)
                            ->required()
                            ->length(3)
                            ->regex('/^[A-Za-z]{3}$/')
                            ->live(onBlur: true)
                            ->dehydrateStateUsing(fn (?string $state): string => strtoupper(trim((string) $state)))
                            ->helperText('The ISO 4217 code the order was paid in, such as USD, CAD or EUR.')
                            ->disabled(fn (?Shipment $record): bool => $record !== null && $record->packages()->whereHas('activeLabel')->exists()),
                        Forms\Components\DatePicker::make('ship_by')
                            ->label('Ship By'),
                        Forms\Components\DatePicker::make('deliver_by')
                            ->label('Deliver By'),
                        Forms\Components\Select::make('location_id')
                            ->label('Assigned Location')
                            ->relationship('location', 'name', modifyQueryUsing: fn (Builder $query): Builder => $query->where('active', true))
                            ->searchable()
                            ->preload()
                            ->visible(fn (?Shipment $record): bool => (bool) app(SettingsService::class)->get('multi_location_enabled', false)
                                && $record?->data_source_location_id === null),
                        Forms\Components\Placeholder::make('assigned_location')
                            ->label('Assigned Location')
                            ->content(fn (Shipment $record): string => $record->location->name ?? 'Unassigned')
                            ->visible(fn (?Shipment $record): bool => $record?->data_source_location_id !== null
                                && (bool) app(SettingsService::class)->get('multi_location_enabled', false)),

                        // Unmapped warnings (edit only)
                        Forms\Components\Placeholder::make('unmapped_channel_warning')
                            ->label('')
                            ->content(fn (): HtmlString => self::unmappedWarning('Channel', UnmappedChannelReferences::class))
                            ->visible(fn (?Shipment $record): bool => $record !== null && $record->channel_id === null && filled($record->channel_reference)),

                        Forms\Components\Placeholder::make('unmapped_shipping_warning')
                            ->label('')
                            ->content(fn (): HtmlString => self::unmappedWarning('Shipping method', UnmappedShippingReferences::class))
                            ->visible(fn (?Shipment $record): bool => $record !== null && $record->shipping_method_id === null && filled($record->shipping_method_reference)),
                    ]),

                // Right column — Recipient & Address
                Section::make('Recipient & Address')
                    // ->inlineLabel()
                    ->schema([
                        Section::make('Shipping Address')
                            // ->inlineLabel()
                            ->schema([
                                ...AddressForm::recipientAddressFields(
                                    includeCompany: true,
                                    includePhone: true,
                                    includeEmail: true,
                                ),
                                // Read and removed by EditShipment before the save (`shipment-holds/04`).
                                Forms\Components\Checkbox::make('release_hold_after_saving')
                                    ->label('Release Hold After Saving')
                                    ->default(true)
                                    ->visible(fn (?Shipment $record): bool => $record?->hasActiveHold() === true
                                        && (auth()->user()?->can('hold', $record) ?? false))
                                    ->helperText(fn (?Shipment $record): string => 'On hold: '.($record?->hold_reason ?: 'no reason given')
                                        .'. Applies only if you change the address: the new address is then validated, and held again if it still needs a hold.')
                                    ->columnSpanFull(),
                            ])
                            ->columns(2),
                        // Forms\Components\TextInput::make('phone_extension')
                        //     ->label('Phone Ext.')
                        //     ->maxLength(6),

                        // Validated address section (edit only, when validated)
                        Section::make('Validated Address')
                            ->description(fn (Shipment $record): string => 'Address returned by '.($record->validation_source?->getLabel() ?? 'address validation'))
                            ->icon('heroicon-o-check-badge')
                            ->schema([
                                Forms\Components\Placeholder::make('validated_address1_display')
                                    ->label('Address 1')
                                    ->content(fn (Shipment $record) => $record->validated_address1),
                                Forms\Components\Placeholder::make('validated_address2_display')
                                    ->label('Address 2')
                                    ->content(fn (Shipment $record) => $record->validated_address2 ?: '—'),
                                Forms\Components\Placeholder::make('validated_city_display')
                                    ->label('City')
                                    ->content(fn (Shipment $record) => $record->validated_city),
                                Forms\Components\Placeholder::make('validated_state_or_province_display')
                                    ->label('State or Province')
                                    ->content(fn (Shipment $record) => $record->validated_state_or_province),
                                Forms\Components\Placeholder::make('validated_postal_code_display')
                                    ->label('Postal Code')
                                    ->content(fn (Shipment $record) => $record->validated_postal_code),
                            ])
                            ->columns(2)
                            ->collapsed()
                            ->visible(fn (?Shipment $record): bool => $record !== null && $record->checked && filled($record->validated_address1)),
                    ]),

                self::customsFormSection(),
            ]);
    }

    /**
     * The order's own customs terms (ADR-0008 decisions 2, 3 and 10). Each
     * overrides what the client would otherwise supply, and is a billing
     * decision, so only someone who may update the Shipment — a manager —
     * edits it, exactly as with its shipping method.
     */
    private static function customsFormSection(): Section
    {
        return Section::make('Customs')
            ->description('This order\'s own terms for international labels. Leave a field blank to use the client\'s.')
            ->disabled(fn (?Shipment $record): bool => $record !== null && ! (auth()->user()?->can('update', $record) ?? false))
            ->schema([
                Forms\Components\Select::make('duties_terms')
                    ->label('Duties Terms')
                    ->options(DutiesTerms::class)
                    ->placeholder('Client\'s duties policy')
                    ->native(false)
                    ->helperText('Overrides the client\'s duties policy, in either direction.')
                    ->columnSpanFull(),
                Forms\Components\Select::make('seller_tax_regime')
                    ->label('Seller Tax Regime')
                    ->options(TaxRegistrationRegime::class)
                    ->placeholder('Client\'s registration')
                    ->native(false)
                    ->live()
                    ->requiredWith('seller_tax_number'),
                Forms\Components\TextInput::make('seller_tax_number')
                    ->label('Seller Tax Number')
                    ->maxLength(20)
                    ->helperText(fn (Get $get): string => TaxRegistrationRegime::fromInput($get('seller_tax_regime'))?->numberFormat()
                        ?? 'A registration the channel collected VAT under. It replaces the client\'s, never joins it.')
                    ->requiredWith('seller_tax_regime')
                    ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                        $error = TaxRegistrationRegime::fromInput($get('seller_tax_regime'))?->numberError(is_string($value) ? $value : null);

                        if (filled($value) && $error !== null) {
                            $fail($error);
                        }
                    })
                    ->dehydrateStateUsing(fn (?string $state, Get $get): ?string => filled($state) && ($regime = TaxRegistrationRegime::fromInput($get('seller_tax_regime'))) !== null
                        ? $regime->normalizeNumber($state)
                        : (filled($state) ? $state : null)),
                Forms\Components\Select::make('recipient_tax_id_type')
                    ->label('Recipient Tax ID Type')
                    ->options(RecipientTaxIdType::class)
                    ->native(false)
                    ->live()
                    ->requiredWith('recipient_tax_id'),
                Forms\Components\TextInput::make('recipient_tax_id')
                    ->label('Recipient Tax ID')
                    ->maxLength(RecipientTaxIdType::MAX_LENGTH)
                    ->helperText(fn (Get $get): ?string => RecipientTaxIdType::fromInput($get('recipient_tax_id_type'))?->format())
                    ->requiredWith('recipient_tax_id_type')
                    ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                        $error = RecipientTaxIdType::fromInput($get('recipient_tax_id_type'))?->error(is_string($value) ? $value : null);

                        if (filled($value) && $error !== null) {
                            $fail($error);
                        }
                    })
                    ->dehydrateStateUsing(fn (?string $state, Get $get): ?string => filled($state) && ($type = RecipientTaxIdType::fromInput($get('recipient_tax_id_type'))) !== null
                        ? $type->normalize($state)
                        : (filled($state) ? $state : null)),
                Forms\Components\TextInput::make('export_itn')
                    ->label('Export ITN')
                    ->maxLength(20)
                    ->helperText('The Internal Transaction Number AESDirect returned for this order\'s EEI filing, '.ExportItn::FORMAT.'.')
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        if (filled($value) && ($error = ExportItn::error(is_string($value) ? $value : null)) !== null) {
                            $fail($error);
                        }
                    })
                    ->dehydrateStateUsing(fn (?string $state): ?string => filled($state) ? ExportItn::normalize($state) : null)
                    ->columnSpanFull(),
            ])
            ->columns(2)
            ->collapsible()
            ->collapsed(fn (?Shipment $record): bool => $record === null || collect(Shipment::CUSTOMS_FIELDS)->every(fn (string $field): bool => blank($record->getAttribute($field))))
            ->columnSpanFull();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['shippingMethod', 'channel', 'client', 'location', 'packSlipPrintedBy', 'dataSource']))
            ->searchable()
            ->searchUsing(function (Builder $query, string $search): void {
                static::applyGlobalSearchAttributeConstraints($query, $search);
            })
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->label('ID')
                    ->sortable(),
                Tables\Columns\TextColumn::make('shipment_reference')
                    ->fontFamily('mono')
                    ->size('sm')
                    ->sortable(),
                Tables\Columns\TextColumn::make('client.name')
                    ->label('Client')
                    ->placeholder('—')
                    ->visible(fn () => app(SettingsService::class)->get('multi_client_enabled', false)),
                Tables\Columns\TextColumn::make('location.name')
                    ->label('Location')
                    ->placeholder('—')
                    ->visible(fn () => app(SettingsService::class)->get('multi_location_enabled', false)),
                Tables\Columns\TextColumn::make('channel.name')
                    ->label('Channel')
                    ->icon(fn (Shipment $record): ?string => $record->channel?->icon)
                    ->iconPosition(IconPosition::Before)
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('full_name')
                    ->label('Name')
                    ->state(fn (Shipment $record): string => trim("{$record->first_name} {$record->last_name}"))
                    ->searchable(query: fn ($query, string $search) => $query
                        ->where('first_name', 'like', "{$search}%")
                        ->orWhere('last_name', 'like', "{$search}%"))
                    ->weight(FontWeight::Medium),
                Tables\Columns\TextColumn::make('company')
                    ->placeholder('—')
                    ->toggleable(),
                // A missing method blocks buying a label (`carrier-catalog-reset/16`),
                // so it is flagged, not left blank. Only an open shipment needs one.
                Tables\Columns\TextColumn::make('shippingMethod.name')
                    ->label('Shipping Method')
                    ->default(fn (Shipment $record): ?string => self::flagsMissingMethod($record) ? 'Needs Shipping Method' : null)
                    ->badge(fn (Shipment $record): bool => self::flagsMissingMethod($record))
                    ->color(fn (Shipment $record): ?string => self::flagsMissingMethod($record) ? 'warning' : null),
                Tables\Columns\TextColumn::make('destination')
                    ->label('Destination')
                    ->state(fn (Shipment $record): ?string => self::destinationText($record)),
                Tables\Columns\TextColumn::make('ship_by')
                    ->label('Ship By')
                    ->date()
                    ->sortable()
                    ->placeholder('—')
                    ->color(fn (Shipment $record): ?string => $record->shipByColor())
                    ->toggleable(),
                Tables\Columns\TextColumn::make('deliver_by')
                    ->label('Deliver By')
                    ->date()
                    ->sortable()
                    ->placeholder('—')
                    ->toggleable(),
                // A hold shows beside the status only while it is in force:
                // a closed Shipment keeps its hold fields for reopening.
                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->state(fn (Shipment $record): array => self::statusBadges($record))
                    ->color(fn (mixed $state): string|array|null => match (true) {
                        $state instanceof ShipmentStatus => $state->getColor(),
                        $state === self::ON_HOLD_BADGE => 'danger',
                        default => 'info',
                    })
                    ->tooltip(fn (Shipment $record): ?string => $record->hasActiveHold() ? $record->hold_reason : null)
                    ->description(fn (Shipment $record): ?string => match ($record->status_origin) {
                        ShipmentStatusOrigin::Source => 'By '.($record->dataSource->name ?? 'the connection'),
                        ShipmentStatusOrigin::Manager => 'By a manager',
                        default => null,
                    }),
                Tables\Columns\TextColumn::make('picking_status')
                    ->badge()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->visible(fn () => app(SettingsService::class)->get('picking_enabled', false)),
                Tables\Columns\TextColumn::make('pack_slip')
                    ->label('Pack Slip')
                    ->badge()
                    ->state(fn (Shipment $record): PackSlipState => PackSlipState::forShipment($record))
                    ->tooltip(fn (Shipment $record): ?string => $record->hasPrintedPackSlip()
                        ? 'Printed '.$record->pack_slip_printed_at?->timezone(Location::timezone())->format('M j, Y g:i A')
                            .($record->packSlipPrintedBy ? ' by '.$record->packSlipPrintedBy->name : '')
                        : null)
                    ->toggleable()
                    ->visible(fn (): bool => app(SettingsService::class)->packSlipsEnabled()),
                Tables\Columns\TextColumn::make('deliverability')
                    ->label('Deliverable')
                    ->badge(),
                Tables\Columns\TextColumn::make('amazon')
                    ->label('Amazon')
                    ->badge()
                    ->state(fn (Shipment $record): array => [
                        ...($record->isAmazonFulfilled() ? ['FBA'] : []),
                        ...AmazonOrderProgram::forShipment($record),
                    ])
                    ->color(fn (AmazonOrderProgram|string $state): string => $state instanceof AmazonOrderProgram ? $state->getColor() : 'warning')
                    ->tooltip(fn (Shipment $record): ?string => $record->isAmazonFulfilled()
                        ? 'Fulfilled by Amazon — Amazon ships this order. It cannot be packed here.'
                        : null)
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->visible(fn (): bool => app(SettingsService::class)->amazonFeaturesEnabled()),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime('M j, Y g:i A', timezone: Location::timezone())
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options(ShipmentStatus::selectable()),
                Tables\Filters\SelectFilter::make('picking_status')
                    ->options(PickingStatus::class)
                    ->label('Picking Status')
                    ->visible(fn () => app(SettingsService::class)->get('picking_enabled', false)),
                Tables\Filters\SelectFilter::make('pack_slip')
                    ->label('Pack Slip')
                    ->options(PackSlipState::class)
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->scopes(['withPackSlipState' => [PackSlipState::from($data['value'])]])
                        : $query)
                    ->visible(fn (): bool => app(SettingsService::class)->packSlipsEnabled()),
                Tables\Filters\SelectFilter::make('deliverability')
                    ->options(Deliverability::class)
                    ->label('Deliverability'),
                Tables\Filters\SelectFilter::make('hold_status')
                    ->label('Hold Status')
                    ->options(fn (): array => self::holdStatusOptions())
                    ->query(fn (Builder $query, array $data): Builder => self::applyHoldStatus($query, $data['value'] ?? null)),
                Tables\Filters\Filter::make('held_address_confirmed')
                    ->label('Held, Address Confirmed')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->scopes('openHeldWithConfirmedAddress')),
                Tables\Filters\SelectFilter::make('client')
                    ->relationship('client', 'name')
                    ->label('Client')
                    ->preload()
                    ->visible(fn () => app(SettingsService::class)->get('multi_client_enabled', false)),
                Tables\Filters\SelectFilter::make('location')
                    ->relationship('location', 'name')
                    ->preload()
                    ->visible(fn () => app(SettingsService::class)->get('multi_location_enabled', false)),
                Tables\Filters\SelectFilter::make('channel')
                    ->relationship('channel', 'name')
                    ->label('Channel')
                    ->preload(),
                Tables\Filters\SelectFilter::make('shipping_method')
                    ->relationship('shippingMethod', 'name')
                    ->label('Shipping Method')
                    ->preload(),
                Tables\Filters\SelectFilter::make('ship_by_due')
                    ->label('Ship By')
                    ->options(ShipByDue::class)
                    ->query(fn (Builder $query, array $data): Builder => ShipByDue::fromState($data['value'] ?? null)?->apply($query) ?? $query),
                Tables\Filters\Filter::make('product')
                    ->schema([
                        Forms\Components\Select::make('products')
                            ->label('Product')
                            ->multiple()
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search, HasTable $livewire): array => self::searchProducts($search, $livewire))
                            ->getOptionLabelsUsing(fn (array $values): array => self::productLabels($values)),
                        Forms\Components\Select::make('mode')
                            ->label('Match')
                            ->options([
                                'any' => 'Contains any',
                                'only' => 'Only these',
                            ])
                            ->default('any')
                            ->selectablePlaceholder(false),
                    ])
                    ->columns(2)
                    ->columnSpan(2)
                    ->visible(fn (Component $livewire): bool => self::offersContentsFilters($livewire))
                    ->query(fn (Builder $query, array $data): Builder => filled($data['products'] ?? null)
                        ? $query->scopes(['withProducts' => [$data['products'], ($data['mode'] ?? 'any') === 'only']])
                        : $query)
                    ->indicateUsing(fn (array $data): ?string => filled($data['products'] ?? null)
                        ? (($data['mode'] ?? 'any') === 'only' ? 'Only: ' : 'Contains: ')
                            .Product::query()->whereKey($data['products'])->orderBy('sku')->pluck('sku')->implode(', ')
                        : null),
                Tables\Filters\Filter::make('units')
                    ->schema([
                        Forms\Components\TextInput::make('min_units')
                            ->label('Total Units (Min)')
                            ->integer()
                            ->minValue(1),
                        Forms\Components\TextInput::make('max_units')
                            ->label('Total Units (Max)')
                            ->integer()
                            ->minValue(1),
                    ])
                    ->columns(2)
                    ->visible(fn (Component $livewire): bool => self::offersContentsFilters($livewire))
                    ->query(function (Builder $query, array $data): Builder {
                        [$min, $max] = self::unitBounds($data);

                        return $min === null && $max === null
                            ? $query
                            : $query->scopes(['withUnitCount' => [$min, $max]]);
                    })
                    ->indicateUsing(function (array $data): ?string {
                        [$min, $max] = self::unitBounds($data);

                        return match (true) {
                            $min === null && $max === null => null,
                            $min === $max => "Total Units: {$min}",
                            $max === null => "Total Units: {$min} or more",
                            $min === null => "Total Units: up to {$max}",
                            default => "Total Units: {$min}–{$max}",
                        };
                    }),
                Tables\Filters\SelectFilter::make('line_items')
                    ->label('SKUs on Order')
                    ->visible(fn (Component $livewire): bool => self::offersContentsFilters($livewire))
                    ->options([
                        'single' => 'Single SKU',
                        'multiple' => 'Multiple SKUs',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'single' => $query->scopes(['withSingleProduct' => [true]]),
                        'multiple' => $query->scopes(['withSingleProduct' => [false]]),
                        default => $query,
                    }),
                // Set by clicking a make-up in the Contents summary, so it has no
                // field in the filters form, only a chip (`shipments-product-filters/02`).
                Tables\Filters\Filter::make('contents')
                    ->schema([
                        Forms\Components\Hidden::make('makeup'),
                    ])
                    ->visible(fn (Component $livewire): bool => $livewire instanceof Pages\ListShipments && $livewire->offersContentsSummary())
                    ->query(function (Builder $query, array $data): Builder {
                        $makeup = ContentsMakeup::parse($data['makeup'] ?? null);

                        return $makeup === [] ? $query : $query->scopes(['withContents' => [$makeup]]);
                    })
                    ->indicateUsing(function (array $data, HasTable $livewire): ?string {
                        $makeup = ContentsMakeup::parse($data['makeup'] ?? null);

                        if ($makeup === []) {
                            return null;
                        }

                        $nameClients = $livewire instanceof Pages\ListShipments && $livewire->namesClientsInContents();

                        return 'Contents: '.app(ShipmentContentsSummary::class)->label($makeup, $nameClients);
                    }),
                Tables\Filters\Filter::make('needs_shipping_method')
                    ->label('Needs Shipping Method')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->scopes('needingShippingMethod')),
                Tables\Filters\Filter::make('no_channel')
                    ->label('No Channel')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->scopes('openWithoutChannel')),
                Tables\Filters\Filter::make('created_at')
                    ->form([
                        Forms\Components\DatePicker::make('created_from')
                            ->label('Created From'),
                        Forms\Components\DatePicker::make('created_until')
                            ->label('Created Until'),
                    ])
                    ->columns(2)
                    ->columnSpan(2)
                    ->query(function ($query, array $data) {
                        return $query
                            ->when($data['created_from'], fn ($query, $date) => $query->whereDate('created_at', '>=', $date))
                            ->when($data['created_until'], fn ($query, $date) => $query->whereDate('created_at', '<=', $date));
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if ($data['created_from'] ?? null) {
                            $indicators['created_from'] = 'From '.$data['created_from'];
                        }
                        if ($data['created_until'] ?? null) {
                            $indicators['created_until'] = 'Until '.$data['created_until'];
                        }

                        return $indicators;
                    }),

            ], layout: FiltersLayout::Dropdown)
            ->deferFilters(false)
            ->filtersFormColumns(4)
            // Status is the tab group above the table, so its filter is reached
            // only from a URL; Contents is set from the Contents summary. The
            // exact Deliverability filter stays available alongside the grouped
            // Deliverability tabs. Hidden filters drop out of their group.
            ->filtersFormSchema(fn (array $filters): array => array_values(array_filter([
                FilterSection::make('Contents', $filters, ['product', 'units', 'line_items']),
                FilterSection::make('Fulfillment', $filters, ['ship_by_due', 'needs_shipping_method', 'picking_status', 'pack_slip', 'deliverability', 'hold_status', 'held_address_confirmed']),
                FilterSection::make('Order', $filters, ['client', 'location', 'channel', 'no_channel', 'shipping_method', 'created_at']),
            ])))
            ->defaultSort('created_at', 'desc')
            ->defaultPaginationPageOption(25)
            ->recordActions([])
            ->toolbarActions([
                Actions\BulkAction::make('batch-ship')
                    ->label('Batch Ship')
                    ->icon('heroicon-o-paper-airplane')
                    ->visible(fn (): bool => auth()->user()->role->isAtLeast(Role::Manager) && app(SettingsService::class)->get('batch_shipping_enabled', true))
                    ->schema([
                        Forms\Components\Select::make('box_size_id')
                            ->label('Box Size')
                            ->options(fn (): array => BoxSize::query()->active()->get()
                                ->sortBy(fn (BoxSize $box): float => (float) $box->length * (float) $box->width * (float) $box->height)
                                ->mapWithKeys(fn (BoxSize $box): array => [$box->id => $box->pickerLabel()])
                                ->all())
                            ->required()
                            ->searchable(),
                        Forms\Components\Hidden::make('label_format')
                            ->default('pdf'),
                        Forms\Components\Hidden::make('label_dpi'),
                        Forms\Components\Hidden::make('has_report_printer')
                            ->default(false),
                        Components\View::make('filament.components.batch-ship-local-storage'),
                    ])
                    ->modalHeading('Batch Ship')
                    ->modalDescription('Buy a label for each selected shipment, packed in the same box size, within its shipping method\'s rules, then print them from the batch page. Shipments that can\'t be batch shipped are skipped and listed.')
                    ->modalSubmitActionLabel('Buy Labels')
                    ->action(function (Collection $records, array $data): void {
                        if ($records->count() > 100) {
                            Notification::make()
                                ->title('Too Many Shipments Selected')
                                ->body('Batch Ship is limited to 100 shipments at a time. You selected '.$records->count().'.')
                                ->danger()
                                ->send();

                            return;
                        }

                        $service = app(BatchLabelService::class);

                        $validation = $service->validateShipmentsForBatch($records, (bool) ($data['has_report_printer'] ?? false));

                        if ($validation->allIneligible()) {
                            Notification::make()
                                ->title('No Eligible Shipments')
                                ->body('None of the selected shipments are eligible for batch shipping.')
                                ->danger()
                                ->send();

                            return;
                        }

                        $created = $service->createBatch(
                            $validation->eligible,
                            BoxSize::findOrFail($data['box_size_id']),
                            auth()->user(),
                            $data['label_format'] ?: 'pdf',
                            $data['label_dpi'] ? (int) $data['label_dpi'] : null,
                            (bool) ($data['has_report_printer'] ?? false),
                        );

                        // A Shipment can also be skipped while its Package is
                        // drafted, when an overlapping run took it first.
                        $skipped = $validation->ineligible->concat($created->skipped);

                        if ($skipped->isNotEmpty()) {
                            $skippedCount = $skipped->count();
                            Notification::make()
                                ->title("{$skippedCount} ".str('Shipment')->plural($skippedCount).' Skipped')
                                ->body($skipped->map(fn ($item): string => "{$item['shipment']->shipment_reference}: {$item['reason']}")->join("\n"))
                                ->warning()
                                ->persistent()
                                ->send();
                        }

                        if ($created->batch === null) {
                            return;
                        }

                        redirect(LabelBatchResource::getUrl('view', ['record' => $created->batch]));
                    })
                    ->deselectRecordsAfterCompletion(),
                self::putOnHoldBulkAction(),
                self::releaseHoldBulkAction(),
                Actions\BulkAction::make('create-picking-batch')
                    ->label('Create Pick Batch')
                    ->icon('heroicon-o-inbox-stack')
                    ->visible(fn (): bool => app(SettingsService::class)->get('picking_enabled', false))
                    ->requiresConfirmation()
                    ->modalHeading('Create Pick Batch')
                    ->modalDescription('Create a pick batch from the selected shipments. Only open shipments with pending picking status that are not on hold or awaiting address validation will be included.')
                    ->modalSubmitActionLabel('Create Batch')
                    ->action(function (Collection $records): void {
                        // Counted for the message only: the service skips these
                        // under its own lock either way.
                        $pending = Shipment::query()
                            ->whereKey($records->modelKeys())
                            ->where('status', ShipmentStatus::Open)
                            ->where('picking_status', PickingStatus::Pending);
                        $keptOffFloor = (clone $pending)->count() - (clone $pending)->readyForFloor()->count();

                        try {
                            $batch = app(PickBatchService::class)->createFromShipments(
                                $records,
                                auth()->user(),
                            );
                        } catch (DomainException $exception) {
                            Notification::make()
                                ->warning()
                                ->title('Select Shipments for One Client')
                                ->body($exception->getMessage())
                                ->send();

                            return;
                        }

                        if ($batch === null) {
                            Notification::make()
                                ->warning()
                                ->title('No Eligible Shipments')
                                ->body($keptOffFloor > 0
                                    ? "{$keptOffFloor} ".str('shipment')->plural($keptOffFloor).' on hold or awaiting address validation. Release them to pick them.'
                                    : 'Only open shipments with pending picking status that are not on hold or awaiting address validation can be added to a pick batch.')
                                ->send();

                            return;
                        }

                        if ($keptOffFloor > 0) {
                            Notification::make()
                                ->warning()
                                ->title("{$keptOffFloor} ".str('Shipment')->plural($keptOffFloor).' Left Out')
                                ->body('On hold or awaiting address validation. Release them to pick them.')
                                ->send();
                        }

                        redirect(PickBatchResource::getUrl('view', ['record' => $batch]));
                    })
                    ->deselectRecordsAfterCompletion(),
            ])
            ->maxSelectableRecords(1000);
    }

    public static function infolist(Schema $infolist): Schema
    {
        return $infolist
            ->columns(2)
            ->schema([
                // Full history of holds and releases lives in the audit log.
                Callout::make('On Hold')
                    ->key('hold_callout')
                    ->warning()
                    ->icon('heroicon-o-pause-circle')
                    ->columnSpanFull()
                    ->visible(fn (Shipment $record): bool => $record->hasActiveHold())
                    ->description(fn (Shipment $record): string => ($record->hold_reason ?: 'No reason given.')
                        .' It stays off picking, pack slips, packing and Batch Ship until a manager releases it.'),
                Callout::make('Awaiting address validation')
                    ->key('validation_gate_callout')
                    ->info()
                    ->columnSpanFull()
                    ->visible(fn (Shipment $record): bool => ! $record->hasActiveHold() && $record->hasActiveValidationGate())
                    ->description('Address validation has not answered for this address yet, so it stays off the floor until it does or a manager releases the validation gate.'),
                // Left column — Shipment Details
                Section::make('Shipment Details')
                    ->inlineLabel()
                    ->schema([
                        TextEntry::make('shipment_reference')
                            ->weight(FontWeight::Bold)
                            ->copyable()
                            ->icon('heroicon-o-clipboard')
                            ->iconPosition('after'),
                        TextEntry::make('status')
                            ->badge()
                            ->helperText(fn (Shipment $record): ?string => self::statusOriginText($record)),
                        TextEntry::make('external_carrier')
                            ->label('Shipped Elsewhere By')
                            ->visible(fn (Shipment $record): bool => filled($record->external_carrier)),
                        TextEntry::make('external_tracking_number')
                            ->label('Tracking (Shipped Elsewhere)')
                            ->copyable()
                            ->helperText('PolyBag does not track this parcel.')
                            ->visible(fn (Shipment $record): bool => filled($record->external_tracking_number)),
                        TextEntry::make('fulfilled_by')
                            ->label('Fulfillment')
                            ->badge()
                            ->color('warning')
                            ->state('Fulfilled by Amazon (FBA)')
                            ->helperText('Amazon picks, packs and ships this order. It cannot be packed or confirmed from here.')
                            ->visible(fn (Shipment $record): bool => app(SettingsService::class)->amazonFeaturesEnabled() && $record->isAmazonFulfilled()),
                        TextEntry::make('amazon_programs')
                            ->label('Amazon Program')
                            ->badge()
                            ->state(fn (Shipment $record): array => AmazonOrderProgram::forShipment($record))
                            ->visible(fn (Shipment $record): bool => app(SettingsService::class)->amazonFeaturesEnabled() && AmazonOrderProgram::forShipment($record) !== []),
                        TextEntry::make('picking_status')
                            ->badge()
                            ->visible(fn () => app(SettingsService::class)->get('picking_enabled', false)),
                        TextEntry::make('pack_slip')
                            ->label('Pack Slip')
                            ->state(fn (Shipment $record): string => $record->hasPrintedPackSlip()
                                ? ($record->packSlipIsOutOfDate() ? 'Out of date. ' : '')
                                    .'Printed '.$record->pack_slip_printed_at?->timezone(Location::timezone())->format('M j, Y g:i A')
                                    .($record->packSlipPrintedBy ? ' by '.$record->packSlipPrintedBy->name : '')
                                : 'Not printed')
                            ->color(fn (Shipment $record): ?string => match (true) {
                                ! $record->hasPrintedPackSlip() => 'gray',
                                $record->packSlipIsOutOfDate() => 'warning',
                                default => null,
                            })
                            ->visible(fn (): bool => app(SettingsService::class)->packSlipsEnabled()),
                        TextEntry::make('active_pick_batch')
                            ->label('Pick Batch')
                            ->state(fn (Shipment $record): ?string => $record->activePickBatch() ? 'Batch #'.$record->activePickBatch()->id : null)
                            ->url(fn (Shipment $record): ?string => ($batch = $record->activePickBatch()) && PickBatchResource::canView($batch)
                                ? PickBatchResource::getUrl('view', ['record' => $batch])
                                : null)
                            ->visible(fn (Shipment $record): bool => $record->activePickBatch() !== null),
                        TextEntry::make('client.name')
                            ->label('Client')
                            ->placeholder('—')
                            ->visible(fn () => app(SettingsService::class)->get('multi_client_enabled', false)),
                        TextEntry::make('channel.name')
                            ->label('Channel')
                            ->icon(fn (Shipment $record): ?string => $record->channel?->icon)
                            ->iconPosition(IconPosition::Before)
                            ->placeholder('—'),
                        TextEntry::make('shippingMethod.name')
                            ->label('Shipping Method')
                            ->placeholder('—'),
                        TextEntry::make('value')
                            ->money(fn (Shipment $record): string => $record->currency),
                        TextEntry::make('ship_by')
                            ->label('Ship By')
                            ->date()
                            ->placeholder('—'),
                        TextEntry::make('deliver_by')
                            ->label('Deliver By')
                            ->date()
                            ->placeholder('—'),
                        TextEntry::make('ordered_at')
                            ->label('Ordered')
                            ->dateTime('M j, Y g:i A', timezone: Location::timezone())
                            ->placeholder('—'),
                        TextEntry::make('created_at')
                            ->dateTime('M j, Y g:i A', timezone: Location::timezone()),
                        TextEntry::make('updated_at')
                            ->dateTime('M j, Y g:i A', timezone: Location::timezone()),

                        // Unmapped warnings
                        TextEntry::make('channel_reference')
                            ->label('Unmapped Channel')
                            ->icon('heroicon-o-exclamation-triangle')
                            ->color('warning')
                            ->url(fn (): ?string => UnmappedChannelReferences::canAccess() ? UnmappedChannelReferences::getUrl() : null)
                            ->visible(fn (Shipment $record): bool => $record->channel_id === null && filled($record->channel_reference)),

                        TextEntry::make('shipping_method_reference')
                            ->label('Unmapped Shipping Method')
                            ->icon('heroicon-o-exclamation-triangle')
                            ->color('warning')
                            ->url(fn (): ?string => UnmappedShippingReferences::canAccess() ? UnmappedShippingReferences::getUrl() : null)
                            ->visible(fn (Shipment $record): bool => $record->shipping_method_id === null && filled($record->shipping_method_reference)),
                    ]),

                // Right column — Recipient & Address
                Section::make('Recipient & Address')
                    ->inlineLabel()
                    ->schema([
                        TextEntry::make('first_name'),
                        TextEntry::make('last_name'),
                        TextEntry::make('company')
                            ->placeholder('—'),
                        TextEntry::make('phone')
                            ->placeholder('—'),
                        TextEntry::make('email')
                            ->placeholder('—'),

                        Section::make(fn (Shipment $record): string => $record->checked && filled($record->validated_address1)
                            ? 'Shipping Address (Validated)'
                            : 'Shipping Address')
                            ->description(fn (Shipment $record): string => match (true) {
                                $record->checked && filled($record->validated_address1) => 'Showing the validated address',
                                $record->checked => 'Checked, no corrections',
                                default => 'Not checked yet',
                            })
                            ->icon(fn (Shipment $record): string => $record->checked && filled($record->validated_address1)
                                ? 'heroicon-o-check-badge'
                                : 'heroicon-o-map-pin')
                            ->inlineLabel()
                            ->schema([
                                TextEntry::make('effective_address1')
                                    ->label('Address 1')
                                    ->state(fn (Shipment $record): ?string => $record->checked && filled($record->validated_address1)
                                        ? $record->validated_address1
                                        : $record->address1),
                                TextEntry::make('effective_address2')
                                    ->label('Address 2')
                                    ->state(fn (Shipment $record): ?string => $record->checked && filled($record->validated_address1)
                                        ? $record->validated_address2
                                        : $record->address2)
                                    ->placeholder('—'),
                                TextEntry::make('effective_city')
                                    ->label('City')
                                    ->state(fn (Shipment $record): ?string => $record->checked && filled($record->validated_address1)
                                        ? $record->validated_city
                                        : $record->city),
                                TextEntry::make('effective_state_or_province')
                                    ->label('State or Province')
                                    ->state(fn (Shipment $record): ?string => $record->checked && filled($record->validated_address1)
                                        ? $record->validated_state_or_province
                                        : $record->state_or_province),
                                TextEntry::make('effective_postal_code')
                                    ->label('Postal Code')
                                    ->state(fn (Shipment $record): ?string => $record->checked && filled($record->validated_address1)
                                        ? $record->validated_postal_code
                                        : $record->postal_code),
                                TextEntry::make('country'),
                            ])
                            ->columns(2),

                        TextEntry::make('deliverability')
                            ->label('Deliverability')
                            ->badge()
                            ->placeholder('Not checked'),
                        TextEntry::make('validation_source')
                            ->label('Validated by')
                            ->placeholder('—'),
                        TextEntry::make('validation_message')
                            ->label('Address Check Result')
                            ->placeholder('—')
                            ->columnSpanFull(),
                    ]),

                Section::make('Customs')
                    ->description('This order\'s own terms. A blank field uses the client\'s.')
                    ->inlineLabel()
                    ->schema([
                        TextEntry::make('duties_terms')
                            ->label('Duties Terms')
                            ->placeholder('Client\'s duties policy'),
                        TextEntry::make('seller_tax_registration')
                            ->label('Seller Tax Registration')
                            ->state(fn (Shipment $record): ?string => $record->seller_tax_regime !== null
                                ? $record->seller_tax_regime->getLabel().' '.$record->seller_tax_number
                                : null)
                            ->placeholder('Client\'s registration'),
                        TextEntry::make('recipient_tax_id')
                            ->label('Recipient Tax ID')
                            ->state(fn (Shipment $record): ?string => filled($record->recipient_tax_id)
                                ? trim(($record->recipient_tax_id_type?->getLabel() ?? '').' '.$record->recipient_tax_id)
                                : null)
                            ->placeholder('—'),
                        TextEntry::make('export_itn')
                            ->label('Export ITN')
                            ->copyable()
                            ->placeholder('—'),
                    ])
                    ->columns(2)
                    ->columnSpanFull()
                    ->visible(fn (Shipment $record): bool => $record->country !== 'US'
                        || collect(Shipment::CUSTOMS_FIELDS)->contains(fn (string $field): bool => filled($record->getAttribute($field)))),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            RelationGroup::make('Items & Packages', [
                ShipmentItemsRelationManager::class,
                PackagesRelationManager::class,
            ]),
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListShipments::route('/'),
            'create' => Pages\CreateShipment::route('/create'),
            'view' => Pages\ViewShipment::route('/{record}'),
            'edit' => Pages\EditShipment::route('/{record}/edit'),
        ];
    }
}
