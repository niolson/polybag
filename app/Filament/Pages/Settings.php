<?php

namespace App\Filament\Pages;

use App\Enums\AddressAutoHoldPolicy;
use App\Enums\LabelReferenceSource;
use App\Enums\Role;
use App\Filament\Resources\Clients\Schemas\ClientForm;
use App\Filament\Resources\LocationResource;
use App\Filament\Support\AddressForm;
use App\Filament\Support\PickupClosureForm;
use App\Filament\Support\TimezoneOptions;
use App\Models\Carrier;
use App\Models\Client;
use App\Models\DataSource;
use App\Models\Location;
use App\Models\LocationClosure;
use App\Models\Setting;
use App\Services\AccountLockoutService;
use App\Services\AddressReferenceService;
use App\Services\LabelReferenceResolver;
use App\Services\PasswordPolicyService;
use App\Services\PhoneParserService;
use App\Services\SettingsService;
use App\Services\ShipmentImport\Sources\AmazonSource;
use App\Services\SsoLoginService;
use App\Support\SvgUploadSanitizer;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Concerns\HasUnsavedDataChangesAlert;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use UnitEnum;

/**
 * @property-read Schema $form
 */
class Settings extends Page
{
    use HasUnsavedDataChangesAlert;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-adjustments-horizontal';

    protected static ?string $navigationLabel = 'App Settings';

    protected static ?string $title = 'App Settings';

    protected static UnitEnum|string|null $navigationGroup = 'Admin';

    protected static ?int $navigationSort = 4;

    protected string $view = 'filament.pages.settings';

    /**
     * Shown beside pack slip branding while PolyBag does not print pack slips.
     */
    public const PACK_SLIPS_OFF_NOTE = 'PolyBag does not print pack slips (see Features), so this is not used. It is kept for when it does.';

    public static function canAccess(): bool
    {
        return auth()->user()->role->isAtLeast(Role::Admin);
    }

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public function mount(): void
    {
        $settings = app(SettingsService::class);
        $multiClientEnabled = $settings->get('multi_client_enabled', false);
        $multiLocationEnabled = $settings->get('multi_location_enabled', false);

        $formData = [
            'company_name' => $settings->get('company_name', ''),
            'pack_slip_logo' => $settings->get('pack_slip_logo'),
            'packing_validation_enabled' => $settings->get('packing_validation_enabled', true),
            'scan_to_add_enabled' => $settings->get('scan_to_add_enabled', false),
            'amazon_features_enabled' => $settings->amazonFeaturesEnabled(),
            'transparency_enabled' => $settings->get('transparency_enabled', true),
            'batch_shipping_enabled' => $settings->get('batch_shipping_enabled', true),
            'manual_shipping_enabled' => $settings->get('manual_shipping_enabled', true),
            'manual_ship_items_enabled' => $settings->manualShipItemsEnabled(),
            'pack_slips_enabled' => $settings->packSlipsEnabled(),
            'picking_enabled' => $settings->get('picking_enabled', false),
            'pick_to_tote_enabled' => $settings->get('pick_to_tote_enabled', true),
            'pick_summary_show_bin' => $settings->get('pick_summary_show_bin', false),
            'pick_summary_show_sku' => $settings->get('pick_summary_show_sku', true),
            'pick_summary_show_barcode' => $settings->get('pick_summary_show_barcode', false),
            'label_reference_source' => $settings->get('label_reference_source', LabelReferenceResolver::DEFAULT_SOURCE->value),
            'carrier_api_timeout' => $settings->get('carrier_api_timeout', 15),
            'address_validation_google_enabled' => $settings->get('address_validation_google_enabled', false),
            'address_validation_gate_enabled' => $settings->addressValidationGateEnabled(),
            'address_validation_auto_hold' => $settings->addressAutoHoldPolicy()->value,
            'audit_log_retention_days' => $settings->get('audit_log_retention_days', 365),
            'rate_quote_retention_days' => $settings->get('rate_quote_retention_days', 60),
            'shipping_offer_retention_days' => $settings->get('shipping_offer_retention_days', 7),
            'pii_retention_days' => $settings->get('pii_retention_days', 90),
            'archiving_enabled' => $settings->get('archiving_enabled', false),
            'archive_retention_days' => $settings->get('archive_retention_days', 365),
            'password_min_length' => $settings->get('password_min_length', PasswordPolicyService::DEFAULT_MIN_LENGTH),
            'password_require_mixed_case' => $settings->get('password_require_mixed_case', PasswordPolicyService::DEFAULT_REQUIRE_MIXED_CASE),
            'password_require_numbers' => $settings->get('password_require_numbers', PasswordPolicyService::DEFAULT_REQUIRE_NUMBERS),
            'password_require_symbols' => $settings->get('password_require_symbols', PasswordPolicyService::DEFAULT_REQUIRE_SYMBOLS),
            'password_expiration_days' => $settings->get('password_expiration_days', PasswordPolicyService::DEFAULT_EXPIRATION_DAYS),
            'password_history_count' => $settings->get('password_history_count', PasswordPolicyService::DEFAULT_HISTORY_COUNT),
            'password_min_age_days' => $settings->get('password_min_age_days', PasswordPolicyService::DEFAULT_MIN_AGE_DAYS),
            'google_sso_enabled' => $settings->get('google_sso_enabled', false),
            'azure_sso_enabled' => $settings->get('azure_sso_enabled', false),
            'require_mfa' => $settings->get('require_mfa', false),
            'trust_idp_mfa' => $settings->get('trust_idp_mfa', false),
            'trusted_azure_tids' => $settings->get('trusted_azure_tids', []),
            'account_lockout_max_attempts' => $settings->get('account_lockout_max_attempts', AccountLockoutService::DEFAULT_MAX_ATTEMPTS),
            'account_lockout_minutes' => $settings->get('account_lockout_minutes', AccountLockoutService::DEFAULT_LOCKOUT_MINUTES),
        ];

        if (! $multiClientEnabled) {
            $client = Client::where('is_default', true)->first();
            if ($client) {
                $formData['client'] = [
                    'logo' => $client->logo,
                    'company_name' => $client->company_name,
                    'custom_message' => $client->custom_message,
                    'return_instructions' => $client->return_instructions,
                    'return_company' => $client->return_company,
                    'return_name' => $client->return_name,
                    'return_address1' => $client->return_address1,
                    'return_address2' => $client->return_address2,
                    'return_city' => $client->return_city,
                    'return_state_or_province' => $client->return_state_or_province,
                    'return_postal_code' => $client->return_postal_code,
                    'return_country' => $client->return_country,
                    'return_phone' => $client->return_phone,
                    // The client form's customs fields, for the one client there is.
                    ...ClientForm::fillDutiesPolicy(['duties_policy' => $client->duties_policy]),
                    ClientForm::TAX_REGISTRATIONS_FIELD => ClientForm::taxRegistrationRows($client),
                    'exporter_ein' => $client->exporter_ein,
                ];
            }
        }

        if (! $multiLocationEnabled) {
            $location = Location::where('is_default', true)->first();
            if ($location) {
                $formData['location'] = [
                    'name' => $location->name,
                    'timezone' => $location->timezone,
                    'fedex_hub_id' => $location->fedex_hub_id,
                    'company' => $location->company,
                    'first_name' => $location->first_name,
                    'last_name' => $location->last_name,
                    'address1' => $location->address1,
                    'address2' => $location->address2,
                    'city' => $location->city,
                    'state_or_province' => $location->state_or_province,
                    'postal_code' => $location->postal_code,
                    'country' => $location->country,
                    'phone' => $location->phone,
                    'carrierLocations' => $location->carrierLocations
                        ->map(fn ($cl): array => [
                            'carrier_id' => $cl->carrier_id,
                            'pickup_days' => $cl->pickup_days ?? [],
                        ])
                        ->toArray(),
                    'closures' => $location->closures()
                        ->orderBy('date')
                        ->get()
                        ->map(fn (LocationClosure $closure): array => [
                            'date' => $closure->date->toDateString(),
                            'name' => $closure->name,
                            'carrier_id' => $closure->carrier_id,
                        ])
                        ->toArray(),
                ];
            }
        }

        $this->form->fill($formData);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([
                    Tabs::make('Settings')
                        ->contained(false)
                        ->persistTabInQueryString()
                        ->tabs([
                            Tab::make('General')
                                ->icon('heroicon-o-cog-6-tooth')
                                ->schema([
                                    Section::make('Company Information')
                                        ->description('General company settings')
                                        ->schema([
                                            TextInput::make('company_name')
                                                ->label('Company Name')
                                                ->maxLength(255),
                                            FileUpload::make('pack_slip_logo')
                                                ->label('Pack Slip Logo')
                                                ->helperText(fn (Get $get): string => 'Logo printed on pack slips. Recommended: landscape image, PNG or JPG.'
                                                    .($get('pack_slips_enabled') ? '' : ' '.self::PACK_SLIPS_OFF_NOTE))
                                                ->disk('public')
                                                ->directory('logos')
                                                ->visibility('public')
                                                ->image()
                                                ->panelLayout('grid')
                                                ->itemPanelAspectRatio('0.6')
                                                ->maxSize(10240)
                                                ->acceptedFileTypes(['image/svg+xml', 'image/png', 'image/jpeg', 'image/gif', 'image/webp'])
                                                ->saveUploadedFileUsing(SvgUploadSanitizer::saveUsing())
                                                ->visible(fn (): bool => (bool) app(SettingsService::class)->get('multi_client_enabled', false)),
                                        ])
                                        ->columns(1),

                                    Section::make('Features')
                                        ->description('Enable or disable application features')
                                        ->schema([
                                            Toggle::make('packing_validation_enabled')
                                                ->label('Packing Validation')
                                                ->helperText('When enabled, all items must be scanned before shipping. When disabled, only weight and dimensions are required.')
                                                ->default(true),
                                            Toggle::make('scan_to_add_enabled')
                                                ->label('Scan-to-Add Mode')
                                                ->helperText('When enabled, shipments that arrive without line-item data can be packed by scanning products to record what was actually packed. Shipments with items always use the standard validate mode.')
                                                ->default(false),
                                            Toggle::make('batch_shipping_enabled')
                                                ->label('Batch Shipping')
                                                ->helperText('When enabled, admins can select multiple shipments and generate labels in bulk.')
                                                ->default(true),
                                            Toggle::make('manual_shipping_enabled')
                                                ->label('Manual Shipping')
                                                ->helperText('When enabled, the Manual Ship page is available for creating ad-hoc shipments.')
                                                ->default(true),
                                            Toggle::make('manual_ship_items_enabled')
                                                ->label('Manual Ship Items')
                                                ->helperText('When enabled, Manual Ship records what is in the parcel: items picked from the product catalog or typed in. They are the shipment\'s items, declared on customs forms and checked when packing. A typed-in item is added to the product catalog.')
                                                ->default(false),
                                            Toggle::make('pack_slips_enabled')
                                                ->label('PolyBag Prints Pack Slips')
                                                ->helperText('When enabled, pack slips print from the Print Pack Slips page, the Shipment page and pick batches. Turn this off if another system, such as your ERP, prints them: Scan & Pack still opens a Shipment when its barcode matches the Shipment Reference exactly.')
                                                ->default(true)
                                                ->live(),
                                            Toggle::make('picking_enabled')
                                                ->label('PolyBag Prints Pick Batches')
                                                ->helperText('When enabled, anyone can create pick batches and print picking summaries before packing.')
                                                ->default(false)
                                                ->live(),
                                            Toggle::make('amazon_features_enabled')
                                                ->label('Amazon Features')
                                                ->helperText(fn (): string => DataSource::hasActiveAmazonConnection()
                                                    ? 'On automatically while an Amazon connection is active.'
                                                    : 'Shows Amazon-specific screens and columns: Map Amazon Services, the Amazon column on Shipments, and the Amazon Program shipping rule condition. Turn this on if Amazon orders reach PolyBag through a Database connection. It turns on by itself while an Amazon connection is active.')
                                                ->default(false)
                                                ->disabled(fn (): bool => DataSource::hasActiveAmazonConnection())
                                                ->live(),
                                            Toggle::make('transparency_enabled')
                                                ->label('Amazon Transparency Program')
                                                ->helperText('When enabled, shipment items requiring transparency codes will prompt for code scanning during packing.')
                                                ->default(false)
                                                ->visible(fn (Get $get): bool => (bool) $get('amazon_features_enabled')),
                                        ])
                                        ->columns(1),
                                ]),

                            Tab::make('Warehouse')
                                ->icon('heroicon-o-building-storefront')
                                ->schema([
                                    Section::make('Ship-From Address')
                                        ->description('Managed under Admin → Locations. The default location is used as the warehouse address on labels.')
                                        ->visible(fn (): bool => (bool) app(SettingsService::class)->get('multi_location_enabled', false))
                                        ->schema([
                                            Placeholder::make('default_location')
                                                ->label('Default Location')
                                                ->content(fn () => Location::getDefault()?->name ?? 'No default location set'),
                                        ]),

                                    Section::make('Warehouse')
                                        ->description('Ship-from address and details for your warehouse.')
                                        ->visible(fn (): bool => ! (bool) app(SettingsService::class)->get('multi_location_enabled', false))
                                        ->schema([
                                            Grid::make(2)
                                                ->schema([
                                                    TextInput::make('location.name')
                                                        ->label('Location Name')
                                                        ->required()
                                                        ->maxLength(255),
                                                    Select::make('location.timezone')
                                                        ->label('Timezone')
                                                        ->options(fn (): array => TimezoneOptions::all())
                                                        ->searchable()
                                                        ->required(),
                                                    Select::make('location.fedex_hub_id')
                                                        ->label('FedEx Hub ID')
                                                        ->helperText('Used for FedEx Ground Economy / SmartPost shipments from this origin.')
                                                        ->options(config('fedex.ground_economy_hubs'))
                                                        ->searchable()
                                                        ->placeholder('Select a FedEx hub')
                                                        ->visible(fn (): bool => LocationResource::hasActiveFedexCarrier())
                                                        ->columnSpanFull(),
                                                ]),
                                            ...AddressForm::recipientAddressFields(
                                                prefix: 'location.',
                                                includeCompany: true,
                                                includePhone: true,
                                                requireNames: true,
                                                requirePostalCode: true,
                                                postalCodeMaxLength: 20,
                                                phoneMaxLength: 20,
                                            ),
                                        ])
                                        ->columns(1),

                                    Section::make('Carrier Pickup Schedule')
                                        ->description('Which days each carrier collects from your warehouse. A carrier you do not list here is picked up Monday-Friday.')
                                        ->visible(fn (): bool => ! (bool) app(SettingsService::class)->get('multi_location_enabled', false))
                                        ->collapsible()
                                        ->schema([
                                            Repeater::make('location.carrierLocations')
                                                ->hiddenLabel()
                                                ->schema([
                                                    Select::make('carrier_id')
                                                        ->label('Carrier')
                                                        ->options(fn () => Carrier::active()->pluck('name', 'id'))
                                                        ->required()
                                                        ->live()
                                                        ->disableOptionsWhenSelectedInSiblingRepeaterItems(),
                                                    CheckboxList::make('pickup_days')
                                                        ->label('Pickup Days')
                                                        ->helperText('Ship dates land only on these days. Removing a carrier from this list does not stop scheduling it — it returns that carrier to the Monday-Friday default.')
                                                        ->options([
                                                            0 => 'Sunday',
                                                            1 => 'Monday',
                                                            2 => 'Tuesday',
                                                            3 => 'Wednesday',
                                                            4 => 'Thursday',
                                                            5 => 'Friday',
                                                            6 => 'Saturday',
                                                        ])
                                                        ->default([1, 2, 3, 4, 5])
                                                        ->minItems(1)
                                                        ->columns(7),
                                                ])
                                                ->defaultItems(0)
                                                ->addActionLabel('Add Carrier')
                                                ->columnSpanFull(),
                                        ]),

                                    Section::make('Closures')
                                        ->description(PickupClosureForm::DESCRIPTION)
                                        ->visible(fn (): bool => ! (bool) app(SettingsService::class)->get('multi_location_enabled', false))
                                        ->collapsible()
                                        ->schema([
                                            Repeater::make('location.closures')
                                                ->hiddenLabel()
                                                ->schema(PickupClosureForm::fields())
                                                ->columns(3)
                                                ->defaultItems(0)
                                                ->addActionLabel('Add Closure')
                                                ->columnSpanFull(),
                                        ]),

                                    Section::make('Days Without Pickup')
                                        ->description('The next twelve months of holidays and closures at your warehouse, and which carriers have no pickup on each.')
                                        ->visible(fn (): bool => ! (bool) app(SettingsService::class)->get('multi_location_enabled', false))
                                        ->collapsible()
                                        ->schema([
                                            // Read fresh, not the request's memoized default, so a save that
                                            // changes the country redraws the right holidays.
                                            PickupClosureForm::calendar(fn (): ?Location => Location::query()->where('is_default', true)->first()),
                                        ]),
                                ]),

                            Tab::make('Shipping')
                                ->icon('heroicon-o-truck')
                                ->schema([
                                    Section::make('Return Address')
                                        ->description('Ship-from address shown on labels for outgoing shipments. Leave blank to use the warehouse address.')
                                        ->visible(fn (): bool => ! (bool) app(SettingsService::class)->get('multi_client_enabled', false))
                                        ->collapsible()
                                        ->schema([
                                            TextInput::make('client.return_company')
                                                ->label('Company')
                                                ->maxLength(255)
                                                ->columnSpanFull(),
                                            TextInput::make('client.return_name')
                                                ->label('Contact Name')
                                                ->maxLength(255)
                                                ->columnSpanFull(),
                                            TextInput::make('client.return_address1')
                                                ->label('Address')
                                                ->maxLength(255)
                                                ->columnSpanFull(),
                                            TextInput::make('client.return_address2')
                                                ->label('Apartment, suite, etc.')
                                                ->maxLength(255)
                                                ->columnSpanFull(),
                                            Grid::make(['default' => 1, 'md' => 3])
                                                ->schema([
                                                    TextInput::make('client.return_city')
                                                        ->label('City')
                                                        ->maxLength(255),
                                                    TextInput::make('client.return_state_or_province')
                                                        ->label('State / Province')
                                                        ->maxLength(100),
                                                    TextInput::make('client.return_postal_code')
                                                        ->label('Postal Code')
                                                        ->maxLength(20),
                                                ])
                                                ->columnSpanFull(),
                                            Select::make('client.return_country')
                                                ->label('Country')
                                                ->options(fn (): array => app(AddressReferenceService::class)->getCountryOptions())
                                                ->searchable()
                                                ->native(false)
                                                ->columnSpanFull(),
                                            TextInput::make('client.return_phone')
                                                ->label('Phone')
                                                ->tel()
                                                ->maxLength(50)
                                                ->columnSpanFull(),
                                        ])
                                        ->columns(1),

                                    Section::make('Customs')
                                        ->description('Who pays duties on international shipments, and the tax registrations that show import VAT was collected at checkout. An order that carries its own terms or registration uses those instead.')
                                        ->visible(fn (): bool => ! (bool) app(SettingsService::class)->get('multi_client_enabled', false))
                                        ->collapsible()
                                        ->schema(ClientForm::customsComponents('client'))
                                        ->columns(1),

                                    Section::make('Shipping Labels')
                                        ->description('What carriers print on the labels this instance buys')
                                        ->schema([
                                            Select::make('label_reference_source')
                                                ->label('Reference Printed on Labels')
                                                ->options(LabelReferenceSource::class)
                                                ->default(LabelReferenceResolver::DEFAULT_SOURCE->value)
                                                ->selectablePlaceholder(false)
                                                ->native(false)
                                                ->helperText('Printed in the carrier\'s reference field so a label can be matched back to its package. USPS and UPS print it as text; FedEx prints it after "REF:". Carriers cut it to their own length limits. Individual clients can override this.'),
                                        ])
                                        ->columns(1),

                                    Section::make('Carrier API')
                                        ->description('Settings for carrier API requests')
                                        ->schema([
                                            TextInput::make('carrier_api_timeout')
                                                ->label('Request Timeout (Seconds)')
                                                ->helperText('Maximum time to wait for a response from carrier APIs (USPS, FedEx, UPS). Default is 15 seconds.')
                                                ->numeric()
                                                ->minValue(5)
                                                ->maxValue(60)
                                                ->default(15)
                                                ->suffix('seconds'),
                                        ])
                                        ->columns(1),

                                    Section::make('Address Validation')
                                        ->description('How imported addresses are checked before orders reach the floor')
                                        ->schema([
                                            Toggle::make('address_validation_gate_enabled')
                                                ->label('Wait for address validation before releasing imported orders to picking and packing')
                                                ->helperText('A new or changed address is kept off pick batches, pack slips, packing and Batch Ship until a validator answers for it, usually within seconds of the import. If validators are down, a Manager can release it by hand.')
                                                ->default(false),
                                            Select::make('address_validation_auto_hold')
                                                ->label('Hold orders when address validation returns...')
                                                ->options(AddressAutoHoldPolicy::class)
                                                ->default(AddressAutoHoldPolicy::NotDeliverable->value)
                                                ->selectablePlaceholder(false)
                                                ->native(false)
                                                ->helperText('Checked once for each new or changed address. Validation never releases a hold: a person does.'),
                                            Toggle::make('address_validation_google_enabled')
                                                ->label('Enable Google Address Validation Fallback')
                                                ->helperText('When enabled, Google Address Validation is used for shipments USPS cannot validate (no US account/license, or non-US addresses). Billed to PolyBag, not this installation — leave off unless you want this fallback.')
                                                ->default(false),
                                        ])
                                        ->columns(1),
                                ]),

                            Tab::make('Pack Slips & Picking')
                                ->icon('heroicon-o-clipboard-document-list')
                                ->visible(fn (Get $get): bool => ! (bool) app(SettingsService::class)->get('multi_client_enabled', false) || (bool) $get('picking_enabled'))
                                ->schema([
                                    Section::make('Pack Slip')
                                        ->description(fn (Get $get): string => $get('pack_slips_enabled')
                                            ? 'Branding and messaging printed on pack slips.'
                                            : 'Inactive. '.self::PACK_SLIPS_OFF_NOTE)
                                        ->visible(fn (): bool => ! (bool) app(SettingsService::class)->get('multi_client_enabled', false))
                                        ->schema([
                                            FileUpload::make('client.logo')
                                                ->label('Logo')
                                                ->helperText('Logo printed on pack slips. Recommended: landscape image, PNG or JPG.')
                                                ->disk('public')
                                                ->directory('logos')
                                                ->visibility('public')
                                                ->image()
                                                ->panelLayout('grid')
                                                ->itemPanelAspectRatio('0.6')
                                                ->maxSize(10240)
                                                ->acceptedFileTypes(['image/svg+xml', 'image/png', 'image/jpeg', 'image/gif', 'image/webp'])
                                                ->saveUploadedFileUsing(SvgUploadSanitizer::saveUsing())
                                                ->columnSpanFull(),
                                            TextInput::make('client.company_name')
                                                ->label('Company Name')
                                                ->maxLength(255)
                                                ->helperText('Name shown in the return address on pack slips. Defaults to the company name on the Company tab if blank.')
                                                ->columnSpanFull(),
                                            Textarea::make('client.custom_message')
                                                ->label('Custom Message')
                                                ->rows(3)
                                                ->maxLength(500)
                                                ->helperText('Optional message printed at the bottom of each pack slip.')
                                                ->columnSpanFull(),
                                            Textarea::make('client.return_instructions')
                                                ->label('Return Instructions')
                                                ->rows(3)
                                                ->maxLength(500)
                                                ->helperText('Optional return instructions printed at the bottom of each pack slip.')
                                                ->columnSpanFull(),
                                        ])
                                        ->columns(1),

                                    Section::make('Pick Batches')
                                        ->description('How pickers work a batch and what its Picking Summary prints')
                                        ->visible(fn (Get $get): bool => (bool) $get('picking_enabled'))
                                        ->schema([
                                            Toggle::make('pick_to_tote_enabled')
                                                ->label('Pick to Totes')
                                                ->helperText('When enabled, each order in a new batch gets a numbered tote (T01, T02, …), printed on the Picking Summary and on its pack slip. Turn this off if pickers don\'t sort into labeled totes: the summary lists order references instead.')
                                                ->default(true),
                                            Toggle::make('pick_summary_show_bin')
                                                ->label('Bin Column')
                                                ->helperText('The product\'s bin location. Rows are sorted by bin either way.')
                                                ->default(false),
                                            Toggle::make('pick_summary_show_sku')
                                                ->label('SKU Column')
                                                ->default(true),
                                            Toggle::make('pick_summary_show_barcode')
                                                ->label('Barcode Column')
                                                ->default(false),
                                        ])
                                        ->columns(1),
                                ]),

                            Tab::make('Security')
                                ->icon('heroicon-o-shield-check')
                                ->schema([
                                    Section::make('Password Policy')
                                        ->description('Password requirements for local accounts')
                                        ->schema([
                                            TextInput::make('password_min_length')
                                                ->label('Minimum Length')
                                                ->numeric()
                                                ->minValue(8)
                                                ->maxValue(128)
                                                ->default(PasswordPolicyService::DEFAULT_MIN_LENGTH)
                                                ->suffix('characters'),
                                            Toggle::make('password_require_mixed_case')
                                                ->label('Require Mixed Case')
                                                ->helperText('Require at least one uppercase and one lowercase letter.')
                                                ->default(PasswordPolicyService::DEFAULT_REQUIRE_MIXED_CASE),
                                            Toggle::make('password_require_numbers')
                                                ->label('Require Numbers')
                                                ->helperText('Require at least one numeric character.')
                                                ->default(PasswordPolicyService::DEFAULT_REQUIRE_NUMBERS),
                                            Toggle::make('password_require_symbols')
                                                ->label('Require Symbols')
                                                ->helperText('Require at least one special character.')
                                                ->default(PasswordPolicyService::DEFAULT_REQUIRE_SYMBOLS),
                                            TextInput::make('password_expiration_days')
                                                ->label('Password Expiration')
                                                ->helperText('Force users to change passwords after this many days.')
                                                ->numeric()
                                                ->minValue(0)
                                                ->maxValue(3650)
                                                ->default(PasswordPolicyService::DEFAULT_EXPIRATION_DAYS)
                                                ->suffix('days'),
                                            TextInput::make('password_history_count')
                                                ->label('Password History')
                                                ->helperText('Number of most recent passwords (including the current one) a user may not reuse.')
                                                ->numeric()
                                                ->minValue(0)
                                                ->maxValue(24)
                                                ->default(PasswordPolicyService::DEFAULT_HISTORY_COUNT)
                                                ->suffix('passwords'),
                                            TextInput::make('password_min_age_days')
                                                ->label('Minimum Password Age')
                                                ->helperText('Block users from voluntarily changing their password again until this many days have passed. Prevents rapid password cycling used to bypass the history control above. Set to 0 to disable.')
                                                ->numeric()
                                                ->minValue(0)
                                                ->maxValue(30)
                                                ->default(PasswordPolicyService::DEFAULT_MIN_AGE_DAYS)
                                                ->suffix('days'),
                                        ])
                                        ->columns(2),

                                    Section::make('Authentication')
                                        ->description('Authentication settings for all users')
                                        ->schema([
                                            Toggle::make('require_mfa')
                                                ->label('Require Multi-Factor Authentication')
                                                ->helperText('When enabled, all users must set up MFA before accessing the app. Users with an email address may use email or authenticator app codes; users without an email must use an authenticator app. Required while an active Amazon SP-API connection exists, since it gives access to customer PII.')
                                                ->default(false),
                                            Toggle::make('google_sso_enabled')
                                                ->label('Google SSO')
                                                ->helperText('Show "Sign in with Google" button on the login page. Requires Google OAuth credentials in .env, or hosted sign-in.')
                                                ->default(false),
                                            Toggle::make('azure_sso_enabled')
                                                ->label('Azure / Microsoft Entra SSO')
                                                ->helperText('Show "Sign in with Microsoft" button on the login page. Requires Azure credentials in .env, or hosted sign-in.')
                                                ->live()
                                                ->default(false),
                                            TagsInput::make('trusted_azure_tids')
                                                ->label('Allowed Entra Tenant IDs')
                                                ->helperText(fn (): string => 'Only users from a Microsoft Entra tenant (directory) listed here can sign in with Microsoft. Add the GUID of your own tenant, found under Entra ID → Overview.'
                                                    .(SsoLoginService::configuredAzureTenant() ? ' The tenant in AZURE_TENANT_ID is always allowed.' : ''))
                                                ->placeholder('00000000-0000-0000-0000-000000000000')
                                                ->nestedRecursiveRules(['uuid'])
                                                ->required(fn (Get $get): bool => (bool) $get('azure_sso_enabled') && SsoLoginService::configuredAzureTenant() === null)
                                                ->visible(fn (Get $get): bool => (bool) $get('azure_sso_enabled'))
                                                ->columnSpanFull(),
                                            Toggle::make('trust_idp_mfa')
                                                ->label('Trust Entra MFA (Skip App Challenge)')
                                                ->helperText('When a user signs in via Microsoft Entra SSO and Entra asserts MFA was performed, skip this app\'s own MFA challenge instead of double-prompting. Only makes sense for tenants that enforce MFA (Conditional Access). Leave off otherwise — a login is never admitted on a missing assertion.')
                                                ->visible(fn (Get $get): bool => (bool) $get('azure_sso_enabled'))
                                                ->default(false),
                                            TextInput::make('account_lockout_max_attempts')
                                                ->label('Account Lockout Threshold')
                                                ->helperText('Lock an account after this many consecutive failed login attempts.')
                                                ->numeric()
                                                ->minValue(1)
                                                ->maxValue(10)
                                                ->default(AccountLockoutService::DEFAULT_MAX_ATTEMPTS)
                                                ->suffix('attempts'),
                                            TextInput::make('account_lockout_minutes')
                                                ->label('Account Lockout Duration')
                                                ->helperText('How long a locked account stays locked before it automatically unlocks.')
                                                ->numeric()
                                                ->minValue(1)
                                                ->maxValue(1440)
                                                ->default(AccountLockoutService::DEFAULT_LOCKOUT_MINUTES)
                                                ->suffix('minutes'),
                                        ])
                                        ->columns(1),
                                ]),

                            Tab::make('Data Retention')
                                ->icon('heroicon-o-archive-box')
                                ->schema([
                                    Section::make('Data Retention')
                                        ->description('Configure how long data is kept before automatic cleanup')
                                        ->schema([
                                            TextInput::make('audit_log_retention_days')
                                                ->label('Audit Log Retention')
                                                ->helperText('Audit log entries older than this will be automatically purged daily. Set to 0 to disable.')
                                                ->numeric()
                                                ->minValue(0)
                                                ->maxValue(3650)
                                                ->default(365)
                                                ->suffix('days'),
                                            TextInput::make('rate_quote_retention_days')
                                                ->label('Rate Quote Retention')
                                                ->helperText('Rate quotes older than this will be automatically purged daily. The selected rate is always preserved on the package. Set to 0 to disable.')
                                                ->numeric()
                                                ->minValue(0)
                                                ->maxValue(3650)
                                                ->default(60)
                                                ->suffix('days'),
                                            TextInput::make('shipping_offer_retention_days')
                                                ->label('Shipping Offer Retention')
                                                ->helperText('Purchase context behind a quoted rate is kept this long, then purged daily. Days rather than months: an offer is spent or abandoned within minutes. An offer that was spent without the carrier confirming a purchase is never purged, whatever this is set to. Set to 0 to disable.')
                                                ->numeric()
                                                ->minValue(0)
                                                ->maxValue(365)
                                                ->default(7)
                                                ->suffix('days'),
                                            TextInput::make('pii_retention_days')
                                                ->label('PII Retention (Default)')
                                                ->helperText('Days to keep recipient PII (name, address, phone, email, tax ID) after a shipment ships or is cancelled. Open shipments are never purged. Per-channel overrides can be set on each channel. Set to 0 to disable.')
                                                ->numeric()
                                                ->minValue(0)
                                                ->maxValue(3650)
                                                ->default(90)
                                                ->suffix('days'),
                                            Toggle::make('archiving_enabled')
                                                ->label('Shipment Archiving')
                                                ->helperText('When enabled, fully-shipped shipments older than the retention period are exported to CSV and removed from the database weekly. Historical stats are preserved.')
                                                ->default(false)
                                                ->live(),
                                            TextInput::make('archive_retention_days')
                                                ->label('Archive After')
                                                ->helperText('Shipped shipments older than this will be archived. Archives are saved to storage/app/archives/.')
                                                ->numeric()
                                                ->minValue(90)
                                                ->maxValue(3650)
                                                ->default(365)
                                                ->suffix('days')
                                                ->visible(fn (Get $get): bool => (bool) $get('archiving_enabled')),
                                        ])
                                        ->columns(2),
                                ]),
                        ]),
                ])
                    ->livewireSubmitHandler('save')
                    ->footer([
                        Actions::make([
                            Action::make('save')
                                ->label('Save Settings')
                                ->submit('save')
                                ->keyBindings(['mod+s']),
                        ]),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $data = $this->form->getState();

        // Validate location phone before saving anything
        if (! app(SettingsService::class)->get('multi_location_enabled', false) && isset($data['location'])) {
            $phone = filled($data['location']['phone'] ?? null) ? trim((string) $data['location']['phone']) : null;
            if ($phone !== null) {
                $country = (string) ($data['location']['country'] ?? 'US');
                $result = PhoneParserService::parse($phone, $country);
                if (! $result->isValid()) {
                    $countryName = \Locale::getDisplayRegion('-'.$country, 'en') ?: $country;
                    $message = "Enter a valid phone number for {$countryName}. If the phone number belongs to a different country, use international format, such as +14155550132.";
                    Notification::make()->title('Invalid Phone Number')->body($message)->danger()->send();
                    $this->addError('data.location.phone', $message);
                    $this->revealValidationError();

                    return;
                }
            }
        }

        // A Select backed by an enum hands back the enum case, not its value.
        $labelReferenceSource = $data['label_reference_source'] ?? null;
        $labelReferenceSource = $labelReferenceSource instanceof LabelReferenceSource
            ? $labelReferenceSource
            : LabelReferenceSource::tryFrom((string) $labelReferenceSource);

        $autoHoldPolicy = $data['address_validation_auto_hold'] ?? null;
        $autoHoldPolicy = $autoHoldPolicy instanceof AddressAutoHoldPolicy
            ? $autoHoldPolicy
            : AddressAutoHoldPolicy::tryFrom((string) $autoHoldPolicy);

        // Map form fields to setting keys
        $settings = [
            'company_name' => $data['company_name'] ?? '',
            'pack_slip_logo' => $data['pack_slip_logo'] ?? null,
            'packing_validation_enabled' => $data['packing_validation_enabled'] ?? true,
            'scan_to_add_enabled' => (bool) ($data['scan_to_add_enabled'] ?? false),
            // Only the stored value is kept while the toggle is locked on by a connection,
            // so the computed state is never written back; a hidden toggle submits nothing.
            'amazon_features_enabled' => DataSource::hasActiveAmazonConnection()
                ? (bool) app(SettingsService::class)->get('amazon_features_enabled', false)
                : (bool) ($data['amazon_features_enabled'] ?? false),
            'transparency_enabled' => $data['transparency_enabled'] ?? app(SettingsService::class)->get('transparency_enabled', true),
            'batch_shipping_enabled' => $data['batch_shipping_enabled'] ?? true,
            'manual_shipping_enabled' => $data['manual_shipping_enabled'] ?? true,
            'manual_ship_items_enabled' => (bool) ($data['manual_ship_items_enabled'] ?? false),
            'pack_slips_enabled' => (bool) ($data['pack_slips_enabled'] ?? true),
            'picking_enabled' => (bool) ($data['picking_enabled'] ?? false),
            'pick_to_tote_enabled' => (bool) ($data['pick_to_tote_enabled'] ?? true),
            'pick_summary_show_bin' => (bool) ($data['pick_summary_show_bin'] ?? false),
            'pick_summary_show_sku' => (bool) ($data['pick_summary_show_sku'] ?? true),
            'pick_summary_show_barcode' => (bool) ($data['pick_summary_show_barcode'] ?? false),
            'label_reference_source' => ($labelReferenceSource ?? LabelReferenceResolver::DEFAULT_SOURCE)->value,
            'carrier_api_timeout' => (int) ($data['carrier_api_timeout'] ?? 15),
            'address_validation_google_enabled' => (bool) ($data['address_validation_google_enabled'] ?? false),
            'address_validation_gate_enabled' => (bool) ($data['address_validation_gate_enabled'] ?? false),
            'address_validation_auto_hold' => ($autoHoldPolicy ?? AddressAutoHoldPolicy::NotDeliverable)->value,
            'audit_log_retention_days' => (int) ($data['audit_log_retention_days'] ?? 365),
            'rate_quote_retention_days' => (int) ($data['rate_quote_retention_days'] ?? 60),
            'shipping_offer_retention_days' => (int) ($data['shipping_offer_retention_days'] ?? 7),
            'pii_retention_days' => (int) ($data['pii_retention_days'] ?? 90),
            'archiving_enabled' => (bool) ($data['archiving_enabled'] ?? false),
            'archive_retention_days' => (int) ($data['archive_retention_days'] ?? 365),
            'password_min_length' => (int) ($data['password_min_length'] ?? PasswordPolicyService::DEFAULT_MIN_LENGTH),
            'password_require_mixed_case' => (bool) ($data['password_require_mixed_case'] ?? PasswordPolicyService::DEFAULT_REQUIRE_MIXED_CASE),
            'password_require_numbers' => (bool) ($data['password_require_numbers'] ?? PasswordPolicyService::DEFAULT_REQUIRE_NUMBERS),
            'password_require_symbols' => (bool) ($data['password_require_symbols'] ?? PasswordPolicyService::DEFAULT_REQUIRE_SYMBOLS),
            'password_expiration_days' => (int) ($data['password_expiration_days'] ?? PasswordPolicyService::DEFAULT_EXPIRATION_DAYS),
            'password_history_count' => (int) ($data['password_history_count'] ?? PasswordPolicyService::DEFAULT_HISTORY_COUNT),
            'password_min_age_days' => (int) ($data['password_min_age_days'] ?? PasswordPolicyService::DEFAULT_MIN_AGE_DAYS),
            'google_sso_enabled' => (bool) ($data['google_sso_enabled'] ?? false),
            'azure_sso_enabled' => (bool) ($data['azure_sso_enabled'] ?? false),
            'require_mfa' => (bool) ($data['require_mfa'] ?? false),
            'trust_idp_mfa' => (bool) ($data['trust_idp_mfa'] ?? false),
            'account_lockout_max_attempts' => (int) ($data['account_lockout_max_attempts'] ?? AccountLockoutService::DEFAULT_MAX_ATTEMPTS),
            'account_lockout_minutes' => (int) ($data['account_lockout_minutes'] ?? AccountLockoutService::DEFAULT_LOCKOUT_MINUTES),
        ];

        // The tenant logo is shown only in multi-client mode, and a hidden field is
        // left out of the form state, so saving without it must not clear it.
        if (! array_key_exists('pack_slip_logo', $data)) {
            unset($settings['pack_slip_logo']);
        }

        // The pick batch fields are hidden while picking is off; keep what was saved.
        foreach (['pick_to_tote_enabled', 'pick_summary_show_bin', 'pick_summary_show_sku', 'pick_summary_show_barcode'] as $key) {
            if (! array_key_exists($key, $data)) {
                unset($settings[$key]);
            }
        }

        if (! $settings['require_mfa'] && DataSource::where('source_type', AmazonSource::class)->where('active', true)->exists()) {
            $message = 'Multi-Factor Authentication cannot be disabled while an active Amazon SP-API connection exists — it gives access to customer PII. Deactivate the Amazon connection first (Integrations → Connections).';

            Notification::make()
                ->title('Cannot Disable Multi-Factor Authentication')
                ->body($message)
                ->danger()
                ->send();

            $this->addError('data.require_mfa', $message);
            $this->revealValidationError();

            return;
        }

        // Update each standard setting
        foreach ($settings as $key => $value) {
            $setting = Setting::find($key);

            if ($setting) {
                $setting->value = $value;
                $setting->save();
            } else {
                $type = is_bool($value) ? 'boolean' : (is_int($value) ? 'integer' : 'string');
                $group = str_contains($key, '.') ? explode('.', $key)[0] : 'general';

                Setting::create([
                    'key' => $key,
                    'value' => is_bool($value) ? ($value ? '1' : '0') : $value,
                    'type' => $type,
                    'group' => $group,
                ]);
            }
        }

        // Persist the allowed Entra tenant-id list as JSON (a list, not a
        // scalar), trimming blanks so an empty list reliably means "allow none".
        // Only rewrite it when the field was actually submitted — it's hidden
        // (and dehydrated out of state) while Azure SSO is off, and we don't
        // want toggling the feature off to silently wipe a configured allowlist.
        if (array_key_exists('trusted_azure_tids', $data)) {
            // Entra tenant ids are case-insensitive UUIDs; store them canonically
            // (lowercased, de-duplicated) so matching is casing-independent.
            $trustedTids = array_values(array_unique(array_filter(array_map(
                fn ($tid): string => strtolower(trim((string) $tid)),
                is_array($data['trusted_azure_tids']) ? $data['trusted_azure_tids'] : [],
            ))));
            app(SettingsService::class)->set('trusted_azure_tids', $trustedTids, type: 'json');
        }

        app(SettingsService::class)->clearCache();

        // Save default client fields in single-client mode
        if (! app(SettingsService::class)->get('multi_client_enabled', false) && isset($data['client'])) {
            $client = Client::where('is_default', true)->first();
            if ($client) {
                $client->update([
                    'logo' => $data['client']['logo'] ?? null,
                    'company_name' => $data['client']['company_name'] ?? null,
                    'custom_message' => $data['client']['custom_message'] ?? null,
                    'return_instructions' => $data['client']['return_instructions'] ?? null,
                    'return_company' => $data['client']['return_company'] ?? null,
                    'return_name' => $data['client']['return_name'] ?? null,
                    'return_address1' => $data['client']['return_address1'] ?? null,
                    'return_address2' => $data['client']['return_address2'] ?? null,
                    'return_city' => $data['client']['return_city'] ?? null,
                    'return_state_or_province' => $data['client']['return_state_or_province'] ?? null,
                    'return_postal_code' => $data['client']['return_postal_code'] ?? null,
                    'return_country' => $data['client']['return_country'] ?? null,
                    'return_phone' => $data['client']['return_phone'] ?? null,
                    'duties_policy' => ClientForm::saveDutiesPolicy($data['client'])['duties_policy'],
                    'exporter_ein' => $data['client']['exporter_ein'] ?? null,
                ]);

                ClientForm::syncTaxRegistrations($client, $data['client'][ClientForm::TAX_REGISTRATIONS_FIELD] ?? []);
            }
        }

        // Save default location fields in single-location mode
        if (! app(SettingsService::class)->get('multi_location_enabled', false) && isset($data['location'])) {
            $location = Location::where('is_default', true)->first();
            if ($location) {
                $locationFields = $data['location'];
                $carrierLocationsData = $locationFields['carrierLocations'] ?? [];
                $closuresData = $locationFields['closures'] ?? [];
                unset($locationFields['carrierLocations'], $locationFields['closures']);

                // One transaction, so a failure part-way through the replacement
                // of closures cannot leave the location with none.
                DB::transaction(function () use ($location, $locationFields, $carrierLocationsData, $closuresData): void {
                    $location->update($locationFields);
                    Location::clearDefaultCache();

                    // Sync carrier locations by carrier_id (preserves last_end_of_day_at)
                    $submittedCarrierIds = [];
                    foreach ($carrierLocationsData as $item) {
                        if (filled($item['carrier_id'] ?? null)) {
                            $location->carrierLocations()->updateOrCreate(
                                ['carrier_id' => $item['carrier_id']],
                                ['pickup_days' => $item['pickup_days'] ?? []],
                            );
                            $submittedCarrierIds[] = $item['carrier_id'];
                        }
                    }
                    $location->carrierLocations()->whereNotIn('carrier_id', $submittedCarrierIds)->delete();

                    // Closures carry no history worth keeping an id for: replace them.
                    $location->closures()->delete();
                    $location->closures()->createMany(collect($closuresData)
                        ->filter(fn (array $item): bool => filled($item['date'] ?? null) && filled($item['name'] ?? null))
                        ->map(fn (array $item): array => [
                            'date' => $item['date'],
                            'name' => $item['name'],
                            'carrier_id' => filled($item['carrier_id'] ?? null) ? $item['carrier_id'] : null,
                        ])
                        ->values()
                        ->all());
                });
            }
        }

        $this->rememberData();

        Notification::make()
            ->success()
            ->title('Settings Saved')
            ->send();
    }

    /**
     * Switch to the tab holding an error added outside form validation, as Filament
     * does for its own validation errors.
     */
    private function revealValidationError(): void
    {
        $this->dispatch('form-validation-error', livewireId: $this->getId());
    }
}
