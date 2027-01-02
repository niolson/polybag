<?php

namespace App\Filament\Resources\DataSources\Schemas;

use App\DataTransferObjects\QueryPreviewResult;
use App\DataTransferObjects\ShipmentImport\ShopifyMetafieldReference;
use App\Enums\AmazonMarketplace;
use App\Enums\AppMode;
use App\Enums\ImportExistingBehavior;
use App\Enums\OffAmazonShippingStatus;
use App\Enums\ProductCatalogSyncStatus;
use App\Enums\ScheduleInterval;
use App\Enums\ShopifyMetafieldOwner;
use App\Filament\Components\LazyOptionsSelect;
use App\Filament\Pages\Settings as SettingsPage;
use App\Http\Integrations\Shopify\ShopifyConnector;
use App\Models\Carrier;
use App\Models\CarrierAccountScope;
use App\Models\Channel;
use App\Models\Client;
use App\Models\DataSource;
use App\Models\Location;
use App\Models\ShippingMethod;
use App\Services\CredentialFieldVisibility;
use App\Services\OAuthService;
use App\Services\ProductCatalog\ProductCatalogSync;
use App\Services\SettingsService;
use App\Services\ShipmentImport\DataSourceFactory;
use App\Services\ShipmentImport\ImportConnectionConfig;
use App\Services\ShipmentImport\RawSqlGuard;
use App\Services\ShipmentImport\Sources\AmazonSource;
use App\Services\ShipmentImport\Sources\DatabaseSource;
use App\Services\ShipmentImport\Sources\ShopifySource;
use App\Services\SshTunnel;
use App\Services\StoreWriteGuard;
use Carbon\Carbon;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\StateCasts\Contracts\StateCast;
use Filament\Schemas\Components\StateCasts\OptionStateCast;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Throwable;

class DataSourceForm
{
    private const DRIVERS = [
        DatabaseSource::class => 'Database',
        ShopifySource::class => 'Shopify',
        AmazonSource::class => 'Amazon',
    ];

    /** Reference guide for the Database driver — `docs/data-sources/database.md` in this repo. */
    private const DATABASE_SOURCE_DOCS_URL = 'https://github.com/niolson/polybag/blob/main/docs/data-sources/database.md';

    private const CONNECTION_TEST_TIMEOUT_SECONDS = 5;

    private const QUERY_PREVIEW_ROWS = 5;

    private const QUERY_PREVIEW_TTL_SECONDS = 300;

    private const QUERY_PREVIEW_TIMEOUT_SECONDS = 10;

    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('General')
                ->schema([
                    TextInput::make('name')
                        ->required()
                        ->maxLength(255),

                    Select::make('client_id')
                        ->label('Client')
                        ->options(fn () => Client::orderBy('name')->pluck('name', 'id'))
                        ->nullable()
                        ->searchable()
                        ->helperText('Leave blank to share this connection with every client.')
                        ->visible(fn (): bool => self::multiClientEnabled()),

                    Select::make('source_type')
                        ->label('Connection Type')
                        ->options(self::DRIVERS)
                        ->required()
                        ->live()
                        ->disabled(fn (?DataSource $record) => $record?->exists)
                        ->dehydrated(),

                    Toggle::make('active')
                        ->default(true)
                        ->helperText('Whether this connection may be used at all.')
                        // An Amazon seller ID is known only once OAuth records it,
                        // so the form can only refuse it on activation.
                        ->rules([fn (Get $get, ?DataSource $record): Closure => self::accountIdentityRule($get, $record, AmazonSource::class)]),

                    Toggle::make('import_enabled')
                        ->label('Import Orders')
                        ->default(true)
                        ->live()
                        ->helperText('Turn off for a connection that only buys postage or receives tracking. Orders already imported from it keep their postage and tracking export.'),

                    Select::make('schedule_interval')
                        ->label('Import Schedule')
                        ->options(ScheduleInterval::class)
                        ->nullable()
                        ->placeholder('Disabled (manual only)')
                        ->helperText('How often this connection should automatically import.')
                        ->visible(self::importsOrders(...)),

                    Select::make('settings.on_existing')
                        ->label('Existing Shipments')
                        ->options(ImportExistingBehavior::class)
                        ->default(ImportExistingBehavior::default()->value)
                        ->selectablePlaceholder(false)
                        ->helperText('What to do when an imported shipment already exists. Shipped and cancelled shipments are never updated.')
                        ->visible(self::importsOrders(...)),
                ])
                ->columns(2),

            Section::make('Postage')
                ->description(fn (Get $get): string => $get('source_type') === AmazonSource::class
                    ? 'Whether this connection sells Amazon Buy Shipping for its own Amazon orders. Amazon Shipping for orders from other channels is set separately, below.'
                    : 'Whether this connection sells Shopify Shipping for its own orders.')
                ->schema([
                    Toggle::make('sells_postage')
                        ->label('Sells Postage')
                        ->default(false)
                        ->helperText(fn (Get $get): string => $get('source_type') === AmazonSource::class
                            ? 'Buys labels on this Amazon account. When on, Amazon is asked for rates wherever an order\'s shipping method allows Amazon Buy Shipping, and the shipping method decides what auto-ship and batch ship may buy.'
                            : 'Buys labels on this Shopify account. Shopify Shipping reaches USPS Connect eCommerce rates without your own USPS account, but reports no price or service, and no carrier until the label comes back. Its labels cannot be voided from PolyBag. When on, it is offered wherever an order\'s shipping method allows Shopify, and auto-ship and batch ship buy it only when a shipping rule selects it or it is the shipping method\'s sole eligible choice.')
                        ->columnSpanFull(),

                    Placeholder::make('demo_development_store')
                        ->label('Demo Mode')
                        ->content(fn (DataSource $record): HtmlString => self::renderDemoDevelopmentStore($record))
                        ->visible(fn (Get $get, ?DataSource $record): bool => AppMode::current() === AppMode::Demo
                            && (bool) $record?->exists
                            && $get('source_type') === ShopifySource::class)
                        ->columnSpanFull(),
                ])
                ->visible(fn (Get $get): bool => DataSource::driverSellsPostage($get('source_type'))),

            // ── Shopify ────────────────────────────────────────────────────────────

            Section::make('Shopify Connection')
                ->schema([
                    self::connectNotice('shopify_connect_notice', ShopifySource::class, 'Shopify', 'Enter the store\'s own Shopify app Client ID and Client Secret below.'),

                    Placeholder::make('shopify_oauth_status')
                        ->label('OAuth Status')
                        ->content(fn (?DataSource $record): HtmlString => self::renderShopifyOAuthStatus($record))
                        ->visible(fn (?DataSource $record): bool => (bool) $record?->exists)
                        ->columnSpanFull(),

                    TextInput::make('settings.shop_domain')
                        ->label('Shop Domain')
                        ->placeholder('your-store.myshopify.com')
                        ->helperText('Must be your store\'s .myshopify.com domain — this is where the store\'s API credentials are sent.')
                        ->required()
                        ->maxLength(255)
                        ->rule('regex:'.ShopifyConnector::SHOP_DOMAIN_PATTERN)
                        ->rules([fn (Get $get, ?DataSource $record): Closure => self::accountIdentityRule($get, $record, ShopifySource::class)]),

                    TextInput::make('settings.client_id')
                        ->label('App Client ID')
                        ->password()
                        ->placeholder(fn (?DataSource $record): string => filled($record?->secret('client_id')) ? 'Configured (leave empty to keep)' : 'Not configured — shared OAuth connection used if available')
                        ->afterStateHydrated(fn ($component) => $component->state(null))
                        ->dehydrated(fn ($state): bool => filled($state))
                        ->helperText('The Shopify app Client ID for this store. Required unless connected through guided OAuth.')
                        ->live(onBlur: true)
                        ->visible(self::showsAppCredentials(...)),

                    TextInput::make('settings.client_secret')
                        ->label('App Client Secret')
                        ->password()
                        ->placeholder(fn (?DataSource $record): string => filled($record?->secret('client_secret')) ? 'Configured (leave empty to keep)' : 'Not configured — shared OAuth connection used if available')
                        ->afterStateHydrated(fn ($component) => $component->state(null))
                        ->dehydrated(fn ($state): bool => filled($state))
                        ->helperText('The Shopify app Client Secret for this store. Required unless connected through guided OAuth.')
                        ->visible(self::showsAppCredentials(...)),
                ])
                ->visible(fn (Get $get): bool => $get('source_type') === ShopifySource::class)
                ->columns(2),

            Section::make('Shopify Order Settings')
                ->schema([
                    Select::make('settings.channel_name')
                        ->label('Channel')
                        ->options(fn () => Channel::query()->where('active', true)->orderBy('name')->pluck('name', 'id'))
                        ->required()
                        ->searchable()
                        ->helperText('Used for Online Store, Draft Orders and POS orders. Orders from any other source, such as a marketplace, are listed on Map Channel References until you map them. To give POS or Draft Orders a channel of their own, add the alias pos or shopify-draft-orders to that channel.')
                        ->visible(self::importsOrders(...)),

                    Select::make('settings.shipping_method')
                        ->label('Default Shipping Method')
                        ->options(fn () => ShippingMethod::query()->where('active', true)->orderBy('name')->pluck('name', 'id'))
                        ->nullable()
                        ->searchable()
                        ->helperText('Used when the shipping option the buyer chose at checkout has no shipping method alias.')
                        ->visible(self::importsOrders(...)),

                    LazyOptionsSelect::make('settings.part_number_metafield')
                        ->label('Part Number Metafield (Fallback)')
                        ->searchable()
                        // Choices cost a few Shopify queries, so they are fetched
                        // when the dropdown opens rather than on every form
                        // render, and a saved choice is labeled from the setting.
                        ->loadOptionsUsing(fn (DataSource $record): array => self::shopifyPartNumberMetafieldOptions($record))
                        ->getOptionLabelUsing(fn (mixed $value): ?string => ShopifyMetafieldReference::fromOptionValue($value)?->label())
                        ->stateCast(self::shopifyMetafieldStateCast())
                        // Null rather than left out, so clearing it replaces a
                        // saved setting instead of EditDataSource keeping it.
                        ->dehydrateStateUsing(fn (mixed $state): ?array => ShopifyMetafieldReference::fromOptionValue($state)?->toSetting())
                        ->createOptionForm([
                            TextInput::make('namespace_key')
                                ->label('Metafield')
                                ->placeholder('custom.mpn')
                                ->helperText('The metafield\'s namespace and key, separated by a dot.')
                                ->required()
                                ->rule(ShopifyMetafieldReference::namespaceKeyRule())
                                ->validationMessages(['regex' => 'Enter the metafield as namespace.key.']),
                            Select::make('owner')
                                ->label('Owner')
                                ->options(ShopifyMetafieldOwner::class)
                                ->default(ShopifyMetafieldOwner::Variant->value)
                                ->selectablePlaceholder(false)
                                ->required(),
                        ])
                        ->createOptionUsing(fn (array $data): ?string => ShopifyMetafieldReference::fromNamespaceKey(
                            (string) $data['namespace_key'],
                            $data['owner'] instanceof ShopifyMetafieldOwner ? $data['owner'] : ShopifyMetafieldOwner::from($data['owner']),
                        )?->optionValue())
                        ->createOptionModalHeading('Type a metafield')
                        ->helperText('Part numbers come from each variant\'s NS-PID barcode, the manufacturer part number EU customs asks for, with no setting needed. Choose a metafield only if some products keep their part number there instead. It is read when a variant has no NS-PID barcode, and an empty one leaves the product\'s part number unchanged.')
                        ->visible(fn (Get $get, ?DataSource $record): bool => self::importsOrders($get) && self::canListShopifyMetafields($record)),

                    Toggle::make('settings.notify_customer')
                        ->label('Notify Customer on Fulfillment')
                        ->default(false),

                    Toggle::make('settings.export_enabled')
                        ->label('Write Fulfillment Back to Shopify')
                        ->default(false),

                    Select::make('settings.'.DataSource::SHIP_DATE_CARRIER_SETTING)
                        ->label("Date Shopify's Choice As")
                        ->options(fn (): array => Carrier::query()
                            ->active()
                            ->orderBy('name')
                            ->get()
                            ->mapWithKeys(fn (Carrier $carrier): array => [$carrier->id => $carrier->label()])
                            ->all())
                        // A connection saved before the setting existed has none,
                        // and is dated by USPS: show that rather than a blank.
                        ->afterStateHydrated(function (Select $component, mixed $state): void {
                            if (blank($state)) {
                                $component->state(Carrier::query()->where('name', Carrier::USPS)->value('id'));
                            }
                        })
                        ->dehydrateStateUsing(fn (mixed $state): ?int => filled($state) ? (int) $state : null)
                        ->selectablePlaceholder(false)
                        ->helperText('When Shopify picks the carrier, the label is dated by this carrier\'s pickup cutoff and pickup days, and ending its shipping day moves it. Falls back to USPS if this carrier is removed.'),
                ])
                ->visible(fn (Get $get): bool => $get('source_type') === ShopifySource::class)
                ->columns(2),

            Section::make('Shopify Location Mapping')
                ->description('Synchronize Shopify locations, then choose where each location is handled in PolyBag. Unmapped fulfillment orders are skipped with an import error.')
                ->schema([
                    Placeholder::make('shopify_location_sync_help')
                        ->label('Location Catalog')
                        ->content('Use “Sync Shopify Locations” above after connecting Shopify. Shopify controls this list; rows cannot be added, removed, or reordered.')
                        ->columnSpanFull(),
                    Repeater::make('locations')
                        ->relationship()
                        ->defaultItems(0)
                        ->schema([
                            TextInput::make('name')
                                ->label('Shopify Location')
                                ->disabled()
                                ->dehydrated(false),
                            Hidden::make('address')->dehydrated(false),
                            Hidden::make('is_active')->dehydrated(false),
                            Hidden::make('location_id')->dehydrated(false),
                            Hidden::make('ignored_at')->dehydrated(false),
                            Placeholder::make('address_display')
                                ->label('Shopify Address')
                                ->content(fn (Get $get): string => self::formatShopifyAddress($get('address'))),
                            Placeholder::make('catalog_status')
                                ->label('Catalog Status')
                                ->content(fn (Get $get): string => $get('is_active') ? 'Active' : 'Inactive — no new work will import'),
                            Select::make('mapping_target')
                                ->label(fn (): string => self::multiLocationEnabled() ? 'PolyBag Location' : 'Handling')
                                ->options(fn (): array => self::shopifyLocationOptions())
                                ->placeholder('Unmapped')
                                ->formatStateUsing(fn (mixed $state, Get $get): ?string => match (true) {
                                    filled($get('ignored_at')) => 'ignore',
                                    filled($get('location_id')) => 'location:'.$get('location_id'),
                                    default => null,
                                })
                                ->searchable(fn (): bool => self::multiLocationEnabled()),
                        ])
                        ->columns(4)
                        ->addable(false)
                        ->deletable(false)
                        ->reorderable(false)
                        ->mutateRelationshipDataBeforeSaveUsing(fn (array $data): array => self::normalizeShopifyLocationMapping($data))
                        ->columnSpanFull(),
                ])
                ->visible(fn (Get $get, ?DataSource $record): bool => $get('source_type') === ShopifySource::class
                    && (bool) $record?->exists
                    && self::importsOrders($get)),

            Section::make('Product Catalog')
                ->schema([
                    Placeholder::make('product_catalog_sync')
                        ->label('Last Sync')
                        ->content(fn (DataSource $record): string => self::describeProductCatalogSync($record))
                        ->columnSpanFull(),
                ])
                ->visible(fn (?DataSource $record): bool => (bool) $record?->exists
                    && DataSource::driverSyncsProductCatalog($record->source_type)),

            // ── Amazon ─────────────────────────────────────────────────────────────

            Section::make('Amazon SP-API Connection')
                ->schema([
                    Placeholder::make('amazon_mfa_warning')
                        ->label('')
                        ->content('⚠ Amazon SP-API connections give access to customer PII. Multi-Factor Authentication must be required for all users before this connection can be active. Enable it in [App Settings → Security]('.SettingsPage::getUrl().').')
                        ->markdown()
                        ->visible(fn (): bool => ! app(SettingsService::class)->get('require_mfa', false))
                        ->columnSpanFull(),

                    self::connectNotice('amazon_connect_notice', AmazonSource::class, 'Amazon', 'Enter the seller\'s own Amazon Refresh Token and App Client ID and Secret below.', 'Its marketplaces are set from the ones Amazon reports for the seller.'),

                    Placeholder::make('amazon_oauth_status')
                        ->label('OAuth Status')
                        ->content(fn (?DataSource $record): HtmlString => self::renderAmazonOAuthStatus($record))
                        ->visible(fn (?DataSource $record): bool => (bool) $record?->exists)
                        ->columnSpanFull(),

                    Select::make('settings.marketplace_ids')
                        ->label('Marketplaces')
                        ->multiple()
                        ->options(fn (?DataSource $record): array => self::amazonMarketplaceOptions($record))
                        ->placeholder('Select marketplaces')
                        ->required()
                        ->live()
                        ->afterStateUpdated(fn (Get $get, Set $set, mixed $state): mixed => $set(
                            'settings.primary_marketplace_id',
                            DataSource::primaryAmazonMarketplaceIdIn([
                                'marketplace_ids' => is_array($state) ? $state : [],
                                'primary_marketplace_id' => $get('settings.primary_marketplace_id'),
                            ]),
                        ))
                        ->helperText('The marketplaces this connection imports orders from. Available marketplaces are discovered after Amazon OAuth. Manual connections may choose from the supported North American marketplaces.')
                        // A new connection signing in through OAuth has none discovered yet. The callback
                        // selects the seller's only marketplace, or asks for a choice among several.
                        ->visible(fn (Get $get, ?DataSource $record): bool => self::choosesAmazonMarketplaces($get, $record)),

                    Select::make('settings.primary_marketplace_id')
                        ->label('Primary Marketplace')
                        ->options(fn (Get $get, ?DataSource $record): array => array_intersect_key(
                            self::amazonMarketplaceOptions($record),
                            array_flip(DataSource::amazonMarketplaceIdsIn(['marketplace_ids' => $get('settings.marketplace_ids')])),
                        ))
                        ->required()
                        ->helperText('Used where there is no order to take a marketplace from: the product catalog sync, and Amazon Shipping for orders from other channels.')
                        ->visible(fn (Get $get, ?DataSource $record): bool => self::choosesAmazonMarketplaces($get, $record)
                            && count(DataSource::amazonMarketplaceIdsIn(['marketplace_ids' => $get('settings.marketplace_ids')])) > 1),

                    TextInput::make('settings.refresh_token')
                        ->label('Refresh Token')
                        ->password()
                        ->placeholder(fn (?DataSource $record): string => filled($record?->secret('refresh_token')) ? 'Configured (leave empty to keep)' : 'Not configured')
                        ->afterStateHydrated(fn ($component) => $component->state(null))
                        ->dehydrated(fn ($state): bool => filled($state))
                        ->required(fn (?DataSource $record): bool => ! $record?->exists && ! app(OAuthService::class)->isBrokerConfigured())
                        ->helperText('Required when guided OAuth is not available. Otherwise leave it empty and connect through Amazon.')
                        ->live(onBlur: true)
                        ->visible(self::showsAppCredentials(...)),

                    TextInput::make('settings.client_id')
                        ->label('App Client ID')
                        ->password()
                        ->placeholder(fn (?DataSource $record): string => filled($record?->secret('client_id')) ? 'Configured (leave empty to keep)' : 'Not configured — shared OAuth connection used if available')
                        ->afterStateHydrated(fn ($component) => $component->state(null))
                        ->dehydrated(fn ($state): bool => filled($state))
                        ->helperText('Your own SP-API application credentials. Required when guided OAuth is not available — see docs/self-hosting.md.')
                        ->visible(self::showsAppCredentials(...)),

                    TextInput::make('settings.client_secret')
                        ->label('App Client Secret')
                        ->password()
                        ->placeholder(fn (?DataSource $record): string => filled($record?->secret('client_secret')) ? 'Configured (leave empty to keep)' : 'Not configured — shared OAuth connection used if available')
                        ->afterStateHydrated(fn ($component) => $component->state(null))
                        ->dehydrated(fn ($state): bool => filled($state))
                        ->helperText('Your own SP-API application credentials. Required when guided OAuth is not available — see docs/self-hosting.md.')
                        ->visible(self::showsAppCredentials(...)),
                ])
                ->visible(fn (Get $get): bool => $get('source_type') === AmazonSource::class)
                ->columns(2),

            Section::make('Amazon Order Settings')
                ->schema([
                    Select::make('settings.channel_name')
                        ->label('Channel')
                        ->options(fn () => Channel::query()->where('active', true)->orderBy('name')->pluck('name', 'id'))
                        ->required()
                        ->searchable()
                        ->visible(self::importsOrders(...)),

                    Select::make('settings.shipping_method')
                        ->label('Default Shipping Method')
                        ->options(fn () => ShippingMethod::query()->where('active', true)->orderBy('name')->pluck('name', 'id'))
                        ->nullable()
                        ->searchable()
                        ->visible(self::importsOrders(...)),

                    TextInput::make('settings.lookback_days')
                        ->label('Lookback Days')
                        ->numeric()
                        ->default(30)
                        ->minValue(1)
                        ->maxValue(365)
                        ->visible(self::importsOrders(...)),

                    Toggle::make('settings.export_enabled')
                        ->label('Write Shipment Confirmation Back to Amazon')
                        ->default(false),

                    Toggle::make('settings.import_fba_orders')
                        ->label('Import Amazon-Fulfilled (FBA) Orders')
                        ->default(false)
                        ->helperText('Off by default. Amazon picks, packs and ships FBA orders from its own warehouse, so packing one here creates a duplicate shipment and a confirmation Amazon rejects. Turn this on only if you want them visible for reference — imported FBA orders are badged and cannot be packed or exported.')
                        ->columnSpanFull()
                        ->visible(self::importsOrders(...)),
                ])
                ->visible(fn (Get $get): bool => $get('source_type') === AmazonSource::class)
                ->columns(2),

            Section::make('Amazon Shipping for Other Channels')
                ->description('Buy Amazon Shipping labels through this connection for orders that did not come from Amazon — Shopify, database, or manually created orders. Amazon orders always use the connection they came from.')
                ->schema([
                    Toggle::make('offers_off_amazon_shipping')
                        ->label('Offer Amazon Shipping for Orders From Other Channels')
                        ->default(false)
                        ->live()
                        ->helperText('Independent of order import. When turned on, PolyBag checks with Amazon that the account can ship these orders.')
                        ->columnSpanFull(),

                    Placeholder::make('off_amazon_shipping_check')
                        ->label('Amazon Shipping Account Check')
                        ->content(fn (?DataSource $record): HtmlString => self::renderOffAmazonShippingCheck($record))
                        ->visible(fn (Get $get, ?DataSource $record): bool => (bool) $record?->exists && (bool) $get('offers_off_amazon_shipping'))
                        ->columnSpanFull(),

                    Repeater::make('off_amazon_shipping_scopes')
                        ->label('Assignments')
                        ->helperText(fn (Get $get): string => filled($get('client_id'))
                            ? 'This connection belongs to a client, so it only ships that client\'s orders. Choose locations to narrow it further.'
                            : 'Which orders this connection ships. The most specific assignment wins: location and client, then location, then client, then all.')
                        ->formatStateUsing(fn (?DataSource $record): array => $record?->offAmazonShippingScopes()
                            ->orderBy('id')
                            ->get(['location_id', 'client_id'])
                            ->map(fn (CarrierAccountScope $scope): array => [
                                'location_id' => $scope->location_id,
                                'client_id' => $scope->client_id,
                            ])
                            ->all() ?? [])
                        ->schema([
                            Select::make('location_id')
                                ->label('Location')
                                ->options(fn () => Location::active()->pluck('name', 'id'))
                                ->placeholder('All locations')
                                ->nullable()
                                ->visible(self::multiLocationEnabled(...)),
                            Select::make('client_id')
                                ->label('Client')
                                ->options(fn () => Client::where('active', true)->pluck('name', 'id'))
                                ->placeholder(fn (Get $get): string => filled($get('../../client_id'))
                                    ? (string) Client::find($get('../../client_id'))?->name
                                    : 'All clients')
                                ->nullable()
                                // A client's own connection is only ever scoped to that client.
                                ->disabled(fn (Get $get): bool => filled($get('../../client_id')))
                                ->visible(self::multiClientEnabled(...)),
                        ])
                        ->columns(2)
                        ->defaultItems(0)
                        ->addActionLabel('Add Assignment')
                        ->rules([fn (Get $get, ?DataSource $record): Closure => self::offAmazonShippingScopesRule($get, $record)])
                        ->visible(fn (Get $get, ?DataSource $record): bool => (bool) $record?->exists
                            && (bool) $get('offers_off_amazon_shipping')
                            && (self::multiLocationEnabled() || self::multiClientEnabled()))
                        ->columnSpanFull(),
                ])
                ->visible(fn (Get $get): bool => $get('source_type') === AmazonSource::class),

            // ── Database ───────────────────────────────────────────────────────────

            Section::make('Database Connection')
                ->key('database_connection', isInheritable: false)
                ->schema([
                    Select::make('settings.db_driver')
                        ->label('Database Driver')
                        ->options(ImportConnectionConfig::DRIVERS)
                        ->default('mysql')
                        ->required()
                        ->live()
                        ->helperText(new HtmlString(
                            'Connection fields, query contracts, field mapping and least-privilege GRANT examples: '
                            .'<a href="'.self::DATABASE_SOURCE_DOCS_URL.'" target="_blank" rel="noopener noreferrer" '
                            .'class="text-primary-600 hover:underline font-medium">Database connection guide</a>.'
                        ))
                        ->afterStateUpdated(fn (Set $set, ?string $state): mixed => $set(
                            'settings.db_port',
                            ImportConnectionConfig::defaultPort($state),
                        )),

                    TextInput::make('settings.db_host')
                        ->label('Host')
                        ->required(fn (Get $get): bool => ImportConnectionConfig::usesHost($get('settings.db_driver')))
                        ->visible(fn (Get $get): bool => ImportConnectionConfig::usesHost($get('settings.db_driver')))
                        ->maxLength(255),

                    TextInput::make('settings.db_port')
                        ->label('Port')
                        ->numeric()
                        ->default(3306)
                        ->visible(fn (Get $get): bool => ImportConnectionConfig::usesHost($get('settings.db_driver'))),

                    TextInput::make('settings.db_schema')
                        ->label('Schema')
                        ->placeholder('public')
                        ->nullable()
                        ->maxLength(255)
                        ->helperText('Sets the connection search_path. Leave blank for "public".')
                        ->visible(fn (Get $get): bool => $get('settings.db_driver') === 'pgsql'),

                    Toggle::make('settings.db_encrypt')
                        ->label('Encrypt Connection')
                        ->default(true)
                        // A record saved before this field existed has no stored
                        // value; treat that as on, so editing it cannot silently
                        // downgrade the connection to plaintext.
                        ->afterStateHydrated(fn (Toggle $component, $state): Toggle => $component->state($state ?? true))
                        ->helperText('ODBC Driver 18 encrypts by default. Turn this off only for a server that cannot do TLS.')
                        ->visible(fn (Get $get): bool => $get('settings.db_driver') === 'sqlsrv'),

                    Toggle::make('settings.db_trust_server_certificate')
                        ->label('Trust Server Certificate')
                        ->default(false)
                        ->helperText('Required for a server using a self-signed certificate, which is common on-premises. Skips certificate validation.')
                        ->visible(fn (Get $get): bool => $get('settings.db_driver') === 'sqlsrv'),

                    TextInput::make('settings.db_database')
                        ->label(fn (Get $get): string => $get('settings.db_driver') === 'sqlite' ? 'Database File Path' : 'Database')
                        ->required()
                        ->maxLength(255),

                    TextInput::make('settings.db_username')
                        ->label('Username')
                        ->required(fn (Get $get): bool => ImportConnectionConfig::usesHost($get('settings.db_driver')))
                        ->visible(fn (Get $get): bool => ImportConnectionConfig::usesHost($get('settings.db_driver')))
                        ->maxLength(255),

                    TextInput::make('settings.db_password')
                        ->label('Password')
                        ->visible(fn (Get $get): bool => ImportConnectionConfig::usesHost($get('settings.db_driver')))
                        ->password()
                        ->placeholder(fn (?DataSource $record): string => filled($record?->secret('db_password')) ? 'Configured (leave empty to keep)' : 'Not configured')
                        ->afterStateHydrated(fn ($component) => $component->state(null))
                        ->dehydrated(fn ($state): bool => filled($state)),
                ])
                ->footerActions([
                    Action::make('test_db_connection')
                        ->label('Test Connection')
                        ->icon(Heroicon::Signal)
                        ->color('gray')
                        ->action(function (Get $get, ?DataSource $record): void {
                            $tunnel = null;
                            $connName = null;

                            try {
                                ['tunnel' => $tunnel, 'conn_name' => $connName] = self::openTestConnection($get, $record);

                                Notification::make()
                                    ->success()
                                    ->title('Connection Successful')
                                    ->send();
                            } catch (Throwable $e) {
                                Notification::make()
                                    ->danger()
                                    ->title('Connection Failed')
                                    ->body($e->getMessage().' Check the host, port, database name, username and password, then try again.')
                                    ->send();
                            } finally {
                                $tunnel?->close();
                                if ($connName) {
                                    DB::purge($connName);
                                }
                            }
                        }),
                ])
                ->visible(fn (Get $get): bool => $get('source_type') === DatabaseSource::class)
                ->columns(2),

            Section::make('Database Query')
                ->key('database_query', isInheritable: false)
                ->schema([
                    TextInput::make('settings.shipments_table')
                        ->label('Shipments Table')
                        ->default('shipments')
                        ->maxLength(255)
                        ->visible(self::importsOrders(...)),

                    TextInput::make('settings.shipment_items_table')
                        ->label('Items Table')
                        ->default('shipment_items')
                        ->maxLength(255)
                        ->visible(self::importsOrders(...)),

                    TextInput::make('settings.client_column')
                        ->label('Client Column')
                        ->nullable()
                        ->maxLength(255)
                        ->helperText('Column in each row that identifies the client (matched by name). When set, the Client field above is ignored and each row maps to its own client.')
                        ->columnSpanFull()
                        ->visible(fn (Get $get): bool => self::multiClientEnabled() && self::importsOrders($get)),

                    Textarea::make('settings.shipments_query')
                        ->label('Custom Shipments Query')
                        ->nullable()
                        ->rows(3)
                        ->rule(RawSqlGuard::rule(RawSqlGuard::READ, 'Custom Shipments Query'))
                        ->helperText('Optional. Overrides the table setting above. Leave blank to use the table-based query. ⚠️ Runs verbatim against the configured database — must be a single SELECT statement.')
                        ->dehydrateStateUsing(fn (?string $state): ?string => $state ? str_replace("\u{00A0}", ' ', $state) : $state)
                        ->columnSpanFull()
                        ->visible(self::importsOrders(...)),

                    Textarea::make('settings.shipment_items_query')
                        ->label('Custom Items Query')
                        ->nullable()
                        ->rows(3)
                        ->rule(RawSqlGuard::rule(RawSqlGuard::READ, 'Custom Items Query'))
                        ->helperText('Use :shipment_reference as the placeholder. Leave blank to query by shipment_id. ⚠️ Runs verbatim against the configured database — must be a single SELECT statement.')
                        ->dehydrateStateUsing(fn (?string $state): ?string => $state ? str_replace("\u{00A0}", ' ', $state) : $state)
                        ->columnSpanFull()
                        ->visible(self::importsOrders(...)),

                    Textarea::make('settings.status_query')
                        ->label('Status Query')
                        ->nullable()
                        ->rows(3)
                        ->rule(RawSqlGuard::rule(RawSqlGuard::READ, 'Status Query'))
                        ->helperText('Optional. Closes shipments the source shipped or cancelled. Run after each import for every open shipment, with :shipment_reference as the placeholder. Return a status column (open, shipped or cancelled), and optionally external_carrier and external_tracking_number. A shipment with no row is left as it is. ⚠️ Runs verbatim against the configured database — must be a single SELECT statement.')
                        ->dehydrateStateUsing(fn (?string $state): ?string => $state ? str_replace("\u{00A0}", ' ', $state) : $state)
                        ->columnSpanFull()
                        ->visible(self::importsOrders(...)),

                    Toggle::make('settings.mark_exported_enabled')
                        ->label('Mark Exported After Import')
                        ->live()
                        ->visible(self::importsOrders(...)),

                    Textarea::make('settings.mark_exported_query')
                        ->label('Mark Exported Query')
                        ->nullable()
                        ->rows(2)
                        ->rule(RawSqlGuard::rule(RawSqlGuard::MARK_EXPORTED, 'Mark Exported Query'))
                        ->helperText('Use :shipment_reference as placeholder. ⚠️ Runs automatically on every import against the configured database — must be a single UPDATE or INSERT statement.')
                        ->dehydrateStateUsing(fn (?string $state): ?string => $state ? str_replace("\u{00A0}", ' ', $state) : $state)
                        ->columnSpanFull()
                        ->visible(fn (Get $get): bool => self::importsOrders($get) && (bool) $get('settings.mark_exported_enabled')),

                    TextInput::make('settings.max_affected_rows')
                        ->label('Max Affected Rows Per Write')
                        ->numeric()
                        ->minValue(1)
                        ->default(1)
                        ->helperText('Safety cap for the Mark Exported and Export queries: a write that would affect more rows than this is rolled back. These run once per record, so 1 is correct unless your source stores multiple rows per shipment.')
                        ->columnSpanFull(),
                ])
                ->footerActions([
                    Action::make('test_queries')
                        ->label('Preview Queries')
                        ->icon(Heroicon::CheckCircle)
                        ->color('gray')
                        ->visible(self::importsOrders(...))
                        ->modalHeading('Query Preview')
                        ->modalDescription('Runs the read queries against the configured database and shows the first rows, raw and mapped. The write queries are parse-checked only — a preview never writes.')
                        ->modalWidth('7xl')
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel('Close')
                        // Run the queries once, when the action is mounted. modalContent
                        // is evaluated again on every Livewire render while the modal is
                        // open — a field change, a poll — and re-running the operator's
                        // SQL against a customer database, re-auditing it each time, is
                        // not what one click asked for.
                        ->mountUsing(function (HasActions $livewire, Get $get, ?DataSource $record): void {
                            $token = Str::uuid()->toString();

                            $built = self::buildQueryPreview($get, $record);

                            // The cache will not unserialize objects, so the result goes in as an array.
                            Cache::put(
                                self::queryPreviewCacheKey($token),
                                [...$built, 'preview' => $built['preview']?->toArray()],
                                self::QUERY_PREVIEW_TTL_SECONDS,
                            );

                            $livewire->mergeMountedActionArguments(['preview_token' => $token]);
                        })
                        ->modalContent(fn (Action $action): View => view(
                            'filament.resources.data-sources.query-preview',
                            self::queryPreview($action->getArguments()['preview_token'] ?? null),
                        )),
                ])
                ->visible(fn (Get $get): bool => $get('source_type') === DatabaseSource::class)
                ->columns(2),

            Section::make('Database Export')
                ->schema([
                    Toggle::make('settings.export_enabled')
                        ->label('Write Tracking Back to Source Database')
                        ->live()
                        ->default(false),

                    Toggle::make('global_export')
                        ->label('Global Export Destination')
                        ->helperText('When enabled, all shipped packages write tracking data here — regardless of which connection they came from, including manual shipments.')
                        ->default(false)
                        ->visible(fn (Get $get): bool => self::multiClientEnabled() && (bool) $get('settings.export_enabled')),

                    Textarea::make('settings.export_query')
                        ->label('Export Query')
                        ->nullable()
                        ->rows(3)
                        ->rule(RawSqlGuard::rule(RawSqlGuard::EXPORT, 'Export Query'))
                        ->rule(DatabaseSource::exportQueryParametersRule())
                        // PackageExportService::ExportValues. The last two are
                        // null unless the package came from a Shopify/Amazon
                        // source, which a global export destination does receive.
                        ->helperText('Available parameters: :tracking_number, :carrier, :service, :weight, :height, :width, :length, :cost, :source_record_id (the ID the order was imported with; empty for manual shipments and orders from other connections), :shipment_reference (the order number), :fulfillment_order_id (Shopify), :amazon_order_id. Match this connection\'s own orders by :source_record_id. ⚠️ Runs automatically for every shipped package against the configured database — must be a single INSERT or UPDATE statement.')
                        ->dehydrateStateUsing(fn (?string $state): ?string => $state ? str_replace("\u{00A0}", ' ', $state) : $state)
                        ->columnSpanFull()
                        ->visible(fn (Get $get): bool => (bool) $get('settings.export_enabled')),
                ])
                ->visible(fn (Get $get): bool => $get('source_type') === DatabaseSource::class)
                ->columns(2)
                ->collapsible()
                ->collapsed(),

            Section::make('SSH Tunnel')
                ->schema([
                    Toggle::make('settings.ssh_enabled')
                        ->label('Enable SSH Tunnel')
                        ->live()
                        ->default(false),

                    TextInput::make('settings.ssh_host')
                        ->label('SSH Host')
                        ->maxLength(253)
                        ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                            if (filled($value) && (! is_string($value) || ! SshTunnel::isValidHost($value))) {
                                $fail('Enter a valid hostname or IP address for the SSH host.');
                            }
                        })
                        ->visible(fn (Get $get): bool => (bool) $get('settings.ssh_enabled')),

                    TextInput::make('settings.ssh_port')
                        ->label('SSH Port')
                        ->numeric()
                        ->minValue(1)
                        ->maxValue(65535)
                        ->default(22)
                        ->visible(fn (Get $get): bool => (bool) $get('settings.ssh_enabled')),

                    TextInput::make('settings.ssh_user')
                        ->label('SSH User')
                        ->maxLength(128)
                        ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                            if (filled($value) && (! is_string($value) || ! SshTunnel::isValidUser($value))) {
                                $fail('Enter a valid SSH username without spaces or a leading dash.');
                            }
                        })
                        ->visible(fn (Get $get): bool => (bool) $get('settings.ssh_enabled')),

                    TextInput::make('settings.ssh_remote_host')
                        ->label('Remote DB Host')
                        ->maxLength(253)
                        ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                            if (filled($value) && (! is_string($value) || ! SshTunnel::isValidHost($value))) {
                                $fail('Enter a valid hostname or IP address for the remote DB host.');
                            }
                        })
                        ->helperText('Override if DB runs on a different host than the SSH server.')
                        ->visible(fn (Get $get): bool => (bool) $get('settings.ssh_enabled')),

                    TextInput::make('settings.ssh_remote_port')
                        ->label('Remote DB Port')
                        ->numeric()
                        ->minValue(1)
                        ->maxValue(65535)
                        ->visible(fn (Get $get): bool => (bool) $get('settings.ssh_enabled')),

                    Textarea::make('settings.ssh_host_key')
                        ->label('SSH Host Key')
                        ->nullable()
                        ->rows(2)
                        ->helperText('Host key of the SSH Host above (not this PolyBag server). Run `ssh-keyscan -t ed25519 <ssh-host>` against that host and paste the line as-is — its hostname must match SSH Host exactly.')
                        ->columnSpanFull()
                        ->visible(fn (Get $get): bool => (bool) $get('settings.ssh_enabled')),

                    TextInput::make('ssh_public_key')
                        ->label('SSH Public Key')
                        ->helperText('Add this to ~/.ssh/authorized_keys on the SSH host. Optionally append permitopen="host:port" to restrict forwarding to a specific server.')
                        ->readOnly()
                        ->copyable()
                        ->dehydrated(false)
                        ->formatStateUsing(function (): string {
                            $pubKeyPath = storage_path('app/private/ssh/id_ed25519.pub');
                            if (! file_exists($pubKeyPath)) {
                                return 'SSH key not generated. Run: php artisan app:generate-ssh-key';
                            }

                            return 'restrict,port-forwarding '.trim(file_get_contents($pubKeyPath));
                        })
                        ->columnSpanFull()
                        ->visible(fn (Get $get): bool => (bool) $get('settings.ssh_enabled')),
                ])
                ->visible(fn (Get $get): bool => $get('source_type') === DatabaseSource::class)
                ->columns(2)
                ->collapsible()
                ->collapsed(),
        ]);
    }

    /**
     * Whether the form describes a connection that imports orders. Everything
     * this gates is import-only; export and postage settings stay visible.
     */
    private static function importsOrders(Get $get): bool
    {
        return (bool) ($get('import_enabled') ?? true);
    }

    /**
     * The scope rules of ADR-0002's 2026-09-22 amendment, checked in the form so
     * the operator sees a message rather than the scope model's refusal: a
     * client's connection is scoped only to that client, no slot twice, and no
     * slot another connection already holds.
     */
    private static function offAmazonShippingScopesRule(Get $get, ?DataSource $record): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($get, $record): void {
            $ownClientId = filled($get('client_id')) ? (int) $get('client_id') : null;
            $amazonCarrierId = CarrierAccountScope::amazonCarrierId();
            $seen = [];

            foreach (is_array($value) ? $value : [] as $row) {
                $locationId = filled($row['location_id'] ?? null) ? (int) $row['location_id'] : null;
                $clientId = $ownClientId ?? (filled($row['client_id'] ?? null) ? (int) $row['client_id'] : null);
                $slot = $locationId.':'.$clientId;

                if (isset($seen[$slot])) {
                    $fail('Each assignment must cover a different location and client.');

                    return;
                }

                $seen[$slot] = true;

                if ($amazonCarrierId === null) {
                    continue;
                }

                $holder = CarrierAccountScope::query()
                    ->with('dataSource')
                    ->where('carrier_id', $amazonCarrierId)
                    ->where(fn (Builder $q) => $locationId === null ? $q->whereNull('location_id') : $q->where('location_id', $locationId))
                    ->where(fn (Builder $q) => $clientId === null ? $q->whereNull('client_id') : $q->where('client_id', $clientId))
                    ->where(fn (Builder $q) => $q->whereNull('data_source_id')->orWhere('data_source_id', '!=', $record?->id))
                    ->first();

                if ($holder) {
                    $fail("Another connection, \"{$holder->dataSource?->name}\", already ships orders for "
                        .($locationId ? Location::find($locationId)?->name : 'all locations').' and '
                        .($clientId ? Client::find($clientId)?->name : 'all clients').'.');

                    return;
                }
            }
        };
    }

    private static function renderOffAmazonShippingCheck(?DataSource $record): HtmlString
    {
        $status = $record?->off_amazon_shipping_status;

        if (! $status) {
            return new HtmlString('<span class="text-gray-400 dark:text-gray-500">Not checked yet</span>');
        }

        $class = match ($status) {
            OffAmazonShippingStatus::Enabled => 'text-success-600 dark:text-success-400',
            OffAmazonShippingStatus::NotSetUp => 'text-danger-600 dark:text-danger-400',
            OffAmazonShippingStatus::Unknown => 'text-warning-600 dark:text-warning-400',
        };

        $explanation = match ($status) {
            OffAmazonShippingStatus::Enabled => 'Amazon accepts this account for orders from other channels.',
            OffAmazonShippingStatus::NotSetUp => 'Amazon refused this account. Finish Amazon Shipping sign-up in Seller Central, then use Check Again.',
            OffAmazonShippingStatus::Unknown => 'Amazon did not answer, or the check could not run. Use Check Again.',
        };

        $checkedAt = $record->off_amazon_shipping_checked_at?->diffForHumans();

        return new HtmlString(
            '<span class="'.$class.' font-medium">'.e($status->label()).'</span>'
                .($checkedAt ? ' — checked '.e($checkedAt) : '')
                .'<br><span class="text-sm text-gray-500 dark:text-gray-400">'.e($explanation).'</span>'
        );
    }

    /**
     * Whether Shopify Shipping is on for this store in Demo, read from the
     * store's plan (`live-store-demo/02`). Shown in Demo only, so no other mode
     * asks Shopify.
     */
    private static function renderDemoDevelopmentStore(DataSource $record): HtmlString
    {
        if (app(StoreWriteGuard::class)->isDevelopmentStore($record)) {
            return new HtmlString(
                '<span class="text-success-600 dark:text-success-400 font-medium">Development store</span>'
                    .'<br><span class="text-sm text-gray-500 dark:text-gray-400">Shopify Shipping is available in demo mode.</span>'
            );
        }

        return new HtmlString(
            '<span class="text-danger-600 dark:text-danger-400 font-medium">Not a development store</span>'
                .'<br><span class="text-sm text-gray-500 dark:text-gray-400">Shopify Shipping is off in demo mode, because its labels would be real postage charged to the store. A store whose plan cannot be read counts as live.</span>'
        );
    }

    private static function multiClientEnabled(): bool
    {
        return (bool) app(SettingsService::class)->get('multi_client_enabled', false);
    }

    private static function multiLocationEnabled(): bool
    {
        return (bool) app(SettingsService::class)->get('multi_location_enabled', false);
    }

    /**
     * On a new connection, what creating it will do: send the operator to the
     * store to authorize it, or, with no broker, which credentials to enter.
     * Follows the same rule as the Create button and the redirect after it.
     *
     * @param  class-string  $sourceType
     * @param  string  $alternative  What to enter without the broker, as a full sentence.
     * @param  string  $afterwards  What happens once back, as a full sentence, if anything.
     */
    private static function connectNotice(string $name, string $sourceType, string $providerName, string $alternative, string $afterwards = ''): Placeholder
    {
        $oauth = app(OAuthService::class);

        return Placeholder::make($name)
            ->hiddenLabel()
            ->content(fn (Get $get): ?string => $oauth->providerForNewDataSource($sourceType, $get('settings') ?? []) !== null
                ? trim("After you create this connection you will be sent to {$providerName} to authorize it, and brought back here. {$afterwards}")
                : $oauth->brokerlessGuidance($alternative))
            ->visible(fn (Get $get, ?DataSource $record): bool => ! $record?->exists
                && (! $oauth->isBrokerConfigured() || $oauth->providerForNewDataSource($sourceType, $get('settings') ?? []) !== null))
            ->columnSpanFull();
    }

    /**
     * Shopify's and Amazon's own app credentials, and Amazon's refresh token: the
     * way in only without the broker, or in Dev.
     */
    private static function showsAppCredentials(): bool
    {
        return app(CredentialFieldVisibility::class)->showsConnectionAppCredentials();
    }

    /** @return array<string, string> */
    private static function shopifyLocationOptions(): array
    {
        if (self::multiLocationEnabled()) {
            return ['ignore' => 'Ignore this location'] + Location::active()
                ->orderBy('name')
                ->get()
                ->mapWithKeys(fn (Location $location): array => ["location:{$location->id}" => $location->name])
                ->all();
        }

        $default = Location::getDefault();

        return ['ignore' => 'Ignore this location'] + ($default?->active
            ? ["location:{$default->id}" => "Handled here — {$default->name}"]
            : []);
    }

    /**
     * A saved connection with something to authenticate with — an OAuth token
     * or its own app credentials, as {@see ShopifySource::validateConfiguration()}
     * accepts. A new one has nothing to list metafields with.
     */
    private static function canListShopifyMetafields(?DataSource $record): bool
    {
        if (! $record?->exists) {
            return false;
        }

        return filled($record->secret('oauth_access_token'))
            || (filled($record->secret('client_id')) && filled($record->secret('client_secret')));
    }

    /**
     * Loads a stored `{owner, namespace, key}` setting as the select's one-string
     * option value. Select's own cast would null the array before any
     * hydration hook saw it; saving converts back in `dehydrateStateUsing()`.
     */
    private static function shopifyMetafieldStateCast(): StateCast
    {
        return new class extends OptionStateCast
        {
            public function set(mixed $state): ?string
            {
                return is_array($state)
                    ? ShopifyMetafieldReference::fromSetting($state)?->optionValue()
                    : parent::set($state);
            }
        };
    }

    /**
     * The part-number metafield choices, cached briefly because the select
     * asks again every time it opens. A failure is shown as a notification
     * and offers nothing; typing a metafield still works.
     *
     * @return array<string, string>
     */
    private static function shopifyPartNumberMetafieldOptions(DataSource $record): array
    {
        $cacheKey = "shopify-part-number-metafields:{$record->id}";

        try {
            $choices = Cache::get($cacheKey);

            if (! is_array($choices)) {
                $source = app(DataSourceFactory::class)->make($record);
                $choices = $source instanceof ShopifySource ? $source->fetchPartNumberMetafieldChoices() : [];
                Cache::put($cacheKey, $choices, now()->addMinutes(5));
            }
        } catch (Throwable $e) {
            Notification::make()
                ->title('Could Not List Shopify Metafields')
                ->body($e->getMessage().' You can still type a metafield with the + button.')
                ->danger()
                ->send();

            return [];
        }

        return $choices;
    }

    /** @param array<string, mixed>|null $address */
    private static function formatShopifyAddress(?array $address): string
    {
        if ($address === null) {
            return '—';
        }

        return collect([
            $address['address1'] ?? null,
            $address['address2'] ?? null,
            trim(implode(' ', array_filter([
                $address['city'] ?? null,
                $address['provinceCode'] ?? $address['province'] ?? null,
                $address['zip'] ?? null,
            ]))),
            $address['countryCode'] ?? null,
        ])->filter()->implode(', ') ?: '—';
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function normalizeShopifyLocationMapping(array $data): array
    {
        $target = $data['mapping_target'] ?? null;
        unset($data['mapping_target']);

        if ($target === 'ignore') {
            $data['location_id'] = null;
            $data['ignored_at'] = now();
        } elseif (is_string($target) && str_starts_with($target, 'location:')) {
            $data['location_id'] = (int) str($target)->after('location:')->toString();
            $data['ignored_at'] = null;
        } else {
            $data['location_id'] = null;
            $data['ignored_at'] = null;
        }

        return $data;
    }

    /**
     * The preview built when the action was mounted, addressed by the random
     * token held in the mounted action's arguments. Previewed rows are customer
     * order data, so they stay server-side and only the token travels in the
     * Livewire snapshot; the key is scoped to the viewer as well, so a token
     * lifted from one session buys nothing in another.
     *
     * A modal left open past the TTL asks for a fresh click rather than quietly
     * running the operator's SQL again. Rebuilding here would put every later
     * render of that modal back on the source database — the same defect the
     * mount-time build exists to prevent, just deferred by the TTL.
     *
     * @return array<string, mixed>
     */
    private static function queryPreview(?string $token): array
    {
        $cached = filled($token) ? Cache::get(self::queryPreviewCacheKey($token)) : null;

        if (is_array($cached)) {
            return [...$cached, 'preview' => is_array($cached['preview']) ? QueryPreviewResult::fromArray($cached['preview']) : null];
        }

        return [
            'preview' => null,
            'writeChecks' => [],
            'connectionError' => null,
            'expired' => true,
            'previewRows' => self::QUERY_PREVIEW_ROWS,
        ];
    }

    private static function queryPreviewCacheKey(string $token): string
    {
        return 'data-source-query-preview:'.auth()->id().':'.$token;
    }

    /**
     * Execute the read queries against the connection described by the current
     * form state and build the preview modal's view data: a bounded sample of rows
     * with the field mapping applied, plus a parse check for the write queries.
     *
     * @return array<string, mixed>
     */
    private static function buildQueryPreview(Get $get, ?DataSource $record): array
    {
        $tunnel = null;
        $connName = null;

        try {
            ['pdo' => $pdo, 'tunnel' => $tunnel, 'conn_name' => $connName] = self::openTestConnection($get, $record);

            // openTestConnection only bounds how long connecting may take. These
            // queries then run inside the web request, so they need a bound of
            // their own — the operator's SQL is arbitrary, and a lock or a bad
            // plan would otherwise hold the worker until the proxy 504s.
            ImportConnectionConfig::applyStatementTimeout(
                $pdo,
                config("database.connections.{$connName}.driver"),
                self::QUERY_PREVIEW_TIMEOUT_SECONDS,
            );

            // The form exposes only a subset of the stored settings, so the saved
            // record supplies the rest — notably field_mapping, which has no form
            // field but decides what the mapped preview columns are.
            $settings = array_merge($record->settings ?? [], (array) ($get('settings') ?? []));

            $source = new DatabaseSource(
                DataSourceFactory::databaseConfigFor($settings, $connName, $record?->id),
            );

            return [
                'preview' => $source->preview(self::QUERY_PREVIEW_ROWS),
                'writeChecks' => self::checkWriteQueries($pdo, $get),
                'connectionError' => null,
                'expired' => false,
                'previewRows' => self::QUERY_PREVIEW_ROWS,
            ];
        } catch (Throwable $e) {
            return [
                'preview' => null,
                'writeChecks' => [],
                'connectionError' => $e->getMessage(),
                'expired' => false,
                'previewRows' => self::QUERY_PREVIEW_ROWS,
            ];
        } finally {
            $tunnel?->close();
            if ($connName) {
                DB::purge($connName);
            }
        }
    }

    /**
     * Parse-check the write queries. A preview must never write to a customer
     * database, so these are prepared and discarded rather than executed — which
     * only means something with emulated prepares off, hence the MySQL attribute.
     *
     * @return array<string, string|null> Query label => error message, or null when it parses.
     */
    private static function checkWriteQueries(\PDO $pdo, Get $get): array
    {
        if (($get('settings.db_driver') ?? 'mysql') === 'mysql') {
            $pdo->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
        }

        $queries = array_filter([
            'Mark Exported Query' => $get('settings.mark_exported_query'),
            'Export Query' => $get('settings.export_query'),
        ]);

        $results = [];

        foreach ($queries as $label => $sql) {
            try {
                $pdo->prepare(str_replace("\u{00A0}", ' ', $sql));
                $results[$label] = null;
            } catch (\PDOException $e) {
                $results[$label] = $e->getMessage();
            }
        }

        return $results;
    }

    /**
     * Open a temporary PDO connection from the current form state, including an
     * SSH tunnel if configured. Falls back to the saved record's password when
     * the form field is blank (edit page); on the create page the record is null
     * and the form state is all we have. Returns the PDO, optional tunnel, and
     * connection name. The caller is responsible for closing the tunnel and
     * purging the connection.
     *
     * @return array{pdo: \PDO, tunnel: ?SshTunnel, conn_name: string}
     */
    private static function openTestConnection(Get $get, ?DataSource $record): array
    {
        $connName = 'import_test_'.($record?->id ?? uniqid());
        $password = filled($get('settings.db_password'))
            ? $get('settings.db_password')
            : $record?->secret('db_password');

        $settings = [
            'db_driver' => $get('settings.db_driver') ?? 'mysql',
            'db_host' => $get('settings.db_host') ?? '127.0.0.1',
            'db_port' => $get('settings.db_port'),
            'db_database' => $get('settings.db_database'),
            'db_username' => $get('settings.db_username'),
            'db_schema' => $get('settings.db_schema'),
            'db_encrypt' => $get('settings.db_encrypt') ?? true,
            'db_trust_server_certificate' => $get('settings.db_trust_server_certificate') ?? false,
        ];

        config([
            // Keep the connect timeout well under the reverse proxy's read timeout
            // so a bad host/port fails with a catchable exception instead of
            // hanging until the proxy itself returns a 504.
            "database.connections.{$connName}" => ImportConnectionConfig::withConnectTimeout(
                ImportConnectionConfig::build($settings, $password),
                10,
            ),
        ]);
        DB::purge($connName);

        $tunnel = null;

        if ($get('settings.ssh_enabled')) {
            $keyPath = storage_path('app/private/ssh/id_ed25519');
            if (! file_exists($keyPath)) {
                throw new \RuntimeException('SSH key not found. Run `php artisan app:generate-ssh-key` first.');
            }

            $tunnel = SshTunnel::fromConfig([
                'ssh_host' => $get('settings.ssh_host') ?? '',
                'ssh_port' => (int) ($get('settings.ssh_port') ?? 22),
                'ssh_user' => $get('settings.ssh_user') ?? '',
                'ssh_key' => $keyPath,
                'remote_host' => $get('settings.ssh_remote_host') ?: ($get('settings.db_host') ?? '127.0.0.1'),
                'remote_port' => (int) ($get('settings.ssh_remote_port') ?: ($get('settings.db_port')
                    ?: ImportConnectionConfig::defaultPort($get('settings.db_driver') ?? 'mysql'))),
                'known_hosts_entry' => $get('settings.ssh_host_key') ?? '',
                'known_hosts_file' => storage_path('app/private/ssh/import_known_hosts'),
            ]);

            $localPort = $tunnel->open();
            config([
                "database.connections.{$connName}.host" => '127.0.0.1',
                "database.connections.{$connName}.port" => $localPort,
            ]);
            DB::purge($connName);
        }

        // PDO/mysqlnd's own connect timeout can't be relied on to bound how long a
        // bad host takes to fail — it's been observed to hang well past a minute,
        // long enough for the reverse proxy to give up first with an ugly 504. A
        // raw TCP probe with an explicit timeout fails fast and predictably instead.
        self::assertHostReachable(
            config("database.connections.{$connName}.driver"),
            config("database.connections.{$connName}.host"),
            config("database.connections.{$connName}.port"),
        );

        $pdo = DB::connection($connName)->getPdo();

        return ['pdo' => $pdo, 'tunnel' => $tunnel, 'conn_name' => $connName];
    }

    private static function assertHostReachable(?string $driver, ?string $host, mixed $port): void
    {
        if (! ImportConnectionConfig::usesHost($driver) || ! $host) {
            return;
        }

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            "tcp://{$host}:{$port}",
            $errno,
            $errstr,
            self::CONNECTION_TEST_TIMEOUT_SECONDS,
        );

        if (! $socket) {
            throw new \RuntimeException(sprintf(
                'Could not reach %s:%s within %ds.%s',
                $host,
                $port,
                self::CONNECTION_TEST_TIMEOUT_SECONDS,
                $errstr ? " ({$errstr})" : '',
            ));
        }

        fclose($socket);
    }

    private static function renderShopifyOAuthStatus(?DataSource $record): HtmlString
    {
        if (! $record?->exists) {
            return new HtmlString('');
        }

        $connected = app(OAuthService::class)->isDataSourceConnected($record);
        $connectedAt = $record->settings['oauth_connected_at'] ?? null;
        $scopes = $record->settings['oauth_scopes'] ?? null;

        return new HtmlString(
            view('filament.pages.settings.oauth-status', [
                'connected' => $connected,
                'time' => $connectedAt ? Carbon::parse($connectedAt)->diffForHumans() : null,
                'scopes' => $scopes,
            ])->render()
        );
    }

    private static function renderAmazonOAuthStatus(?DataSource $record): HtmlString
    {
        if (! $record?->exists) {
            return new HtmlString('');
        }

        $connected = app(OAuthService::class)->isDataSourceConnected($record);
        $connectedAt = $record->settings['oauth_connected_at'] ?? null;

        return new HtmlString(
            view('filament.pages.settings.oauth-status', [
                'connected' => $connected,
                'time' => $connectedAt ? Carbon::parse($connectedAt)->diffForHumans() : null,
                'scopes' => null,
            ])->render()
        );
    }

    /**
     * Whether the form chooses the Amazon marketplaces: always on an existing
     * connection, and on a new one that does not sign in through OAuth.
     */
    private static function choosesAmazonMarketplaces(Get $get, ?DataSource $record): bool
    {
        return $record?->exists
            || app(OAuthService::class)->providerForNewDataSource(AmazonSource::class, $get('settings') ?? []) === null;
    }

    /**
     * Refuses a connection made active, or a Shopify store domain entered,
     * when another active connection reads the same account
     * ({@see DataSource::conflictingConnection()}). Asked of the field the
     * conflict shows on: the store domain for Shopify, `active` for Amazon.
     *
     * @param  class-string  $sourceType  the driver this field's rule applies to
     */
    private static function accountIdentityRule(Get $get, ?DataSource $record, string $sourceType): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($get, $record, $sourceType): void {
            $submittedType = $record->source_type ?? $get('source_type');

            if ($submittedType !== $sourceType || ! $get('active')) {
                return;
            }

            $candidate = $record !== null ? clone $record : new DataSource;
            $settings = $record->settings ?? [];

            if ($sourceType === ShopifySource::class) {
                $settings['shop_domain'] = $get('settings.shop_domain');
            }

            $candidate->forceFill(['source_type' => $submittedType, 'settings' => $settings]);

            $other = $candidate->conflictingConnection();

            if ($other !== null) {
                $fail($candidate->accountConflictMessage($other));
            }
        };
    }

    /**
     * The marketplaces an Amazon connection may choose from: those discovery
     * reports for an OAuth connection's seller, else every supported one, as a
     * connection with its own refresh token has. A selected marketplace
     * discovery no longer reports stays, flagged.
     *
     * @return array<string, string>
     */
    private static function amazonMarketplaceOptions(?DataSource $record): array
    {
        $settings = $record->settings ?? [];
        $marketplaces = $settings['amazon_marketplaces'] ?? null;
        $usesDiscovery = ($settings['auth_mode'] ?? null) === 'authorization_code'
            && is_array($marketplaces)
            && $marketplaces !== [];

        $options = $usesDiscovery ? [] : AmazonMarketplace::options();

        if (is_array($marketplaces)) {
            foreach ($marketplaces as $marketplace) {
                if (! is_array($marketplace) || ! is_string($marketplace['id'] ?? null)) {
                    continue;
                }

                $knownMarketplace = AmazonMarketplace::tryFrom($marketplace['id']);
                $name = is_string($marketplace['name'] ?? null)
                    ? $marketplace['name']
                    : $knownMarketplace?->label();
                $countryCode = is_string($marketplace['country_code'] ?? null)
                    ? $marketplace['country_code']
                    : $knownMarketplace?->countryCode();

                if ($name === null || $countryCode === null) {
                    continue;
                }

                $label = "{$name} ({$countryCode})";

                if ((bool) ($marketplace['has_suspended_listings'] ?? false)) {
                    $label .= ' — Listings suspended';
                }

                $options[$marketplace['id']] = $label;
            }
        }

        foreach (DataSource::amazonMarketplaceIdsIn($settings) as $selectedMarketplaceId) {
            if (array_key_exists($selectedMarketplaceId, $options)) {
                continue;
            }

            $knownMarketplace = AmazonMarketplace::tryFrom($selectedMarketplaceId);

            $options[$selectedMarketplaceId] = $knownMarketplace === null
                ? "{$selectedMarketplaceId} (existing selection)"
                : "{$knownMarketplace->label()} ({$knownMarketplace->countryCode()}) — Not returned by Amazon";
        }

        return $options;
    }

    /**
     * The connection's last product catalog sync, or why it cannot run
     * (`product-catalog-sync/02`).
     */
    public static function describeProductCatalogSync(DataSource $record): string
    {
        if (! ProductCatalogSync::writesProducts()) {
            return 'Catalog sync is off: imports are set not to create or update Products (SHIPMENT_IMPORT_AUTO_UPDATE_PRODUCTS), so Products are kept outside PolyBag.';
        }

        $unavailable = match (true) {
            $record->productCatalogSetupMissing() !== null => $record->productCatalogSetupMissing().' ',
            ! $record->active => 'Activate this connection to sync its product catalog. ',
            default => null,
        };
        $run = $record->productCatalogSyncRun();

        if ($run === null) {
            return rtrim($unavailable ?? 'Not synced yet. Use “Sync Product Catalog” above to add this '.($record->isAmazon() ? 'seller account\'s listings' : 'store\'s products').' to Products.');
        }

        $timezone = Location::timezone();
        $parts = [
            $run->label(),
            ...($run->resumedFromPage !== null ? ["resumed at page {$run->resumedFromPage}"] : []),
            'started '.$run->startedAt->setTimezone($timezone)->format('M j, Y g:i A'),
        ];

        if ($run->finishedAt !== null) {
            $parts[] = 'finished '.$run->finishedAt->setTimezone($timezone)->format('M j, Y g:i A');
        }

        $pages = $run->pages === 1 ? '1 page' : "{$run->pages} pages";
        $summary = implode(', ', $parts).". {$pages}: {$run->created} created, {$run->updated} updated, {$run->unchanged} unchanged.";

        if ($run->stoppedAt !== null) {
            $summary .= $run->status === ProductCatalogSyncStatus::Incomplete
                ? " Not read: {$run->stoppedAt}."
                : " Stopped at {$run->stoppedAt}.";
        }

        if ($run->error !== null) {
            $summary .= " {$run->error}";
        }

        if ($run->canResume() && ! $run->isInterrupted()) {
            $summary .= ' The next sync carries on from page '.($run->pages + 1).'.';
        }

        if ($run->isInterrupted()) {
            $summary .= ' The sync stopped without finishing. Products it saved are kept; a new sync carries on from where it stopped.';
        }

        return ($unavailable ?? '').$summary;
    }
}
