<?php

use App\Console\Commands\DemoProvision;
use App\Enums\Role;
use App\Enums\ShippingRuleBlockScope;
use App\Enums\ShippingRuleGroup;
use App\Enums\ShippingRuleSoldThrough;
use App\Enums\SpecialServiceMode;
use App\Models\Carrier;
use App\Models\CarrierAccount;
use App\Models\CarrierAccountScope;
use App\Models\Channel;
use App\Models\Client;
use App\Models\DataSource;
use App\Models\Location;
use App\Models\Package;
use App\Models\Shipment;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodAlias;
use App\Models\ShippingRule;
use App\Models\User;
use App\Services\PhoneParserService;
use App\Services\RuleEvaluator;
use App\Services\SettingsService;
use App\Services\ShipmentImport\Sources\AmazonSource;
use App\Services\ShipmentImport\Sources\DatabaseSource;
use App\Services\ShippingRules\Actions\AddSpecialServiceAction;
use App\Services\ShippingRules\Actions\AlsoRateShopAction;
use App\Services\ShippingRules\Actions\BlockAction;
use App\Services\ShippingRules\Actions\HoldForPersonAction;
use App\Services\ShippingRules\Actions\PreferAction;
use App\Services\ShippingRules\Actions\PriceLimitAction;
use App\Services\ShippingRules\Actions\RequireAction;
use Database\Seeders\StoreChannelSeeder;
use Illuminate\Support\Facades\DB;

/**
 * `live-store-demo/04`: `demo:provision` sets up a demo tenant from the
 * environment, so the only thing left to do in the call is connect the
 * prospect's store.
 */
function demoSandboxCredentials(): void
{
    config()->set('demo.carriers', [
        'usps' => ['client_id' => 'usps-id', 'client_secret' => 'usps-secret', 'crid' => '11111111', 'mid' => '222222', 'eps_account' => null],
        'ups' => ['client_id' => 'ups-id', 'client_secret' => 'ups-secret', 'account_number' => 'A1B2C3'],
        'fedex' => ['api_key' => 'fedex-key', 'api_secret' => 'fedex-secret', 'account_number' => '700000000'],
    ]);
    config()->set('demo.amazon_shipping', [
        'client_id' => 'amzn1.application-oa2-client.demo',
        'client_secret' => 'amazon-secret',
        'refresh_token' => 'Atzr|demo-refresh',
        'marketplace_id' => 'ATVPDKIKX0DER',
    ]);
}

function demoAccountFor(string $carrierName): ?CarrierAccount
{
    return CarrierAccount::query()
        ->whereHas('carrier', fn ($q) => $q->where('name', $carrierName))
        ->first();
}

beforeEach(function (): void {
    $this->app['env'] = 'demo';
});

it('refuses to run outside Demo', function (string $environment): void {
    $this->app['env'] = $environment;
    demoSandboxCredentials();

    $this->artisan('demo:provision')->assertFailed();

    expect(CarrierAccount::count())->toBe(0)
        ->and(User::count())->toBe(0);
})->with(['production', 'local']);

it('creates each sandbox carrier account from the environment, assigned globally', function (): void {
    demoSandboxCredentials();

    $this->artisan('demo:provision')->assertSuccessful();

    $usps = demoAccountFor(Carrier::USPS);
    $ups = demoAccountFor(Carrier::UPS);
    $fedex = demoAccountFor(Carrier::FEDEX);

    expect($usps->credentials)->toBe(['crid' => '11111111', 'mid' => '222222'])
        ->and($usps->secret('client_id'))->toBe('usps-id')
        ->and($usps->secret('client_secret'))->toBe('usps-secret')
        ->and($ups->credential('account_number'))->toBe('A1B2C3')
        ->and($ups->secret('client_secret'))->toBe('ups-secret')
        ->and($fedex->credential('sandbox_account_number'))->toBe('700000000')
        ->and($fedex->secret('sandbox_api_key'))->toBe('fedex-key')
        ->and($fedex->secret('sandbox_api_secret'))->toBe('fedex-secret');

    // Demo forces sandbox, so each one counts as set up.
    foreach ([$usps, $ups, $fedex] as $account) {
        expect($account->active)->toBeTrue()
            ->and($account->hasUsableCredentials())->toBeTrue()
            ->and($account->scopes()->whereNull('location_id')->whereNull('client_id')->count())->toBe(1);
    }
});

it('skips a carrier whose values are missing, rather than creating it empty', function (): void {
    demoSandboxCredentials();
    config()->set('demo.carriers.ups.client_secret', null);

    $this->artisan('demo:provision')
        ->expectsOutputToContain('DEMO_UPS_CLIENT_SECRET')
        ->assertSuccessful();

    expect(demoAccountFor(Carrier::UPS))->toBeNull()
        ->and(demoAccountFor(Carrier::USPS))->not->toBeNull();
});

it('leaves a global default someone else already holds', function (): void {
    demoSandboxCredentials();
    $this->artisan('app:sync-reference-data');
    $existing = CarrierAccount::factory()->create([
        'carrier_id' => Carrier::where('name', Carrier::UPS)->value('id'),
        'name' => 'Our UPS',
    ]);
    $existing->scopes()->create(['location_id' => null, 'client_id' => null]);

    $this->artisan('demo:provision')
        ->expectsOutputToContain('another account is the global default')
        ->assertSuccessful();

    expect(CarrierAccountScope::query()->whereNull('location_id')->whereNull('client_id')
        ->where('carrier_id', $existing->carrier_id)->value('carrier_account_id'))->toBe($existing->id);
});

it('sets up Amazon Shipping on our sandbox app, selling postage and importing nothing', function (): void {
    demoSandboxCredentials();

    $this->artisan('demo:provision')->assertSuccessful();

    $connection = DataSource::query()->where('source_type', AmazonSource::class)->sole();

    expect(DemoProvision::isDemoConnection($connection))->toBeTrue()
        ->and($connection->active)->toBeTrue()
        ->and($connection->import_enabled)->toBeFalse()
        ->and($connection->importsOrders())->toBeFalse()
        ->and($connection->global_export)->toBeFalse()
        ->and($connection->settings['export_enabled'])->toBeFalse()
        ->and($connection->settings['auth_mode'])->toBe('manual')
        ->and($connection->settings['marketplace_ids'])->toBe(['ATVPDKIKX0DER'])
        ->and($connection->secret('refresh_token'))->toBe('Atzr|demo-refresh')
        ->and($connection->offersOffAmazonShipping())->toBeTrue()
        ->and(DataSource::resolveOffAmazonShipping(null, $connection->client_id)?->is($connection))->toBeTrue();

    $standardGround = ShippingMethod::where('name', DemoProvision::AMAZON_SHIPPING_METHOD)->sole();

    expect($standardGround->carrierServices()->where('service_code', 'std-us-swa-mfn')->exists())->toBeTrue();
});

it('seeds an origin every carrier accepts', function (): void {
    // The global setup makes a default Location; a fresh tenant has none.
    Location::query()->delete();

    $this->artisan('demo:provision')->assertSuccessful();

    $location = Location::where('is_default', true)->sole();

    expect($location->address1)->toBe('17301 133rd Ave NE')
        ->and([$location->city, $location->state_or_province, $location->postal_code])->toBe(['Woodinville', 'WA', '98072'])
        ->and($location->timezone)->toBe('America/Los_Angeles')
        ->and($location->phone_e164)->toBe('+14255550100')
        ->and(PhoneParserService::parse($location->phone, $location->country)->isValid())->toBeTrue();
});

it('seeds a channel for each store type, without the test channel', function (): void {
    $this->artisan('demo:provision')->assertSuccessful();

    expect(Channel::query()->orderBy('name')->pluck('name')->all())
        ->toBe([StoreChannelSeeder::AMAZON, 'Manual', StoreChannelSeeder::SHOPIFY]);
});

it('leaves the demo order database\'s shipping references for the presenter to map', function (): void {
    $this->artisan('demo:provision')->assertSuccessful();

    expect(ShippingMethodAlias::query()->count())->toBe(0);
});

it('lists a ground service from every carrier on Standard Ground', function (): void {
    demoSandboxCredentials();

    $this->artisan('demo:provision')->assertSuccessful();

    expect(ShippingMethod::where('name', 'Standard Ground')->sole()->carrierServices()->pluck('service_code')->sort()->values()->all())
        ->toBe(['03', 'FEDEX_GROUND', 'GROUND_HOME_DELIVERY', 'USPS_GROUND_ADVANTAGE', 'std-us-swa-mfn']);
});

it('lets automation buy on the demo Amazon connection, filed under the Amazon channel', function (): void {
    demoSandboxCredentials();

    $this->artisan('demo:provision')->assertSuccessful();

    $connection = DataSource::query()->where('source_type', AmazonSource::class)->sole();

    expect($connection->sells_postage)->toBeTrue()
        ->and($connection->settings['channel_name'])->toBe(Channel::where('name', StoreChannelSeeder::AMAZON)->value('id'));
});

it('skips Amazon Shipping when our sandbox app is not configured', function (): void {
    demoSandboxCredentials();
    config()->set('demo.amazon_shipping.refresh_token', null);

    $this->artisan('demo:provision')
        ->expectsOutputToContain('DEMO_AMAZON_REFRESH_TOKEN')
        ->assertSuccessful();

    expect(DataSource::count())->toBe(0);
});

it('creates a presenter and a customer, both Admins, and requires MFA', function (): void {
    $this->artisan('demo:provision', ['--client-name' => 'Acme Outfitters'])
        ->expectsOutputToContain('Shown once')
        ->assertSuccessful();

    expect(User::query()->orderBy('username')->pluck('role', 'username')->all())
        ->toBe(['customer' => Role::Admin, 'presenter' => Role::Admin])
        ->and(app(SettingsService::class)->get('require_mfa'))->toBeTruthy()
        ->and(app(SettingsService::class)->get('setup_complete'))->toBeTruthy()
        ->and(Client::where('is_default', true)->value('name'))->toBe('Acme Outfitters');
});

it('can run again without duplicating anything or changing a password', function (): void {
    demoSandboxCredentials();
    $this->artisan('demo:provision')->assertSuccessful();
    $passwordHash = User::where('username', 'customer')->value('password');
    $standardGroundServices = ShippingMethod::where('name', 'Standard Ground')->sole()->carrierServices()->count();
    Location::where('is_default', true)->update(['address1' => '1 Presenter Way']);

    $this->artisan('demo:provision')
        ->expectsOutputToContain('password unchanged')
        ->doesntExpectOutputToContain('Shown once')
        ->assertSuccessful();

    expect(CarrierAccount::count())->toBe(3)
        ->and(CarrierAccountScope::count())->toBe(4)
        ->and(DataSource::count())->toBe(1)
        ->and(User::count())->toBe(2)
        ->and(Channel::count())->toBe(3)
        ->and(Location::count())->toBe(1)
        ->and(Location::value('address1'))->toBe('1 Presenter Way')
        ->and(ShippingMethod::where('name', 'Standard Ground')->sole()->carrierServices()->count())->toBe($standardGroundServices)
        ->and(DataSource::sole()->settings['channel_name'])->toBe(Channel::where('name', StoreChannelSeeder::AMAZON)->value('id'))
        ->and(User::where('username', 'customer')->value('password'))->toBe($passwordHash);
});

function demoImportDatabase(array $overrides = []): void
{
    config()->set('demo.import_database', array_merge([
        'host' => 'shared-mysql',
        'port' => 3306,
        'database' => 'polybag_demo_import',
        'username' => 'demo_import_reader',
        'password' => 'reader-secret',
    ], $overrides));
}

function demoImportConnection(): ?DataSource
{
    return DataSource::query()
        ->where('source_type', DatabaseSource::class)
        ->get()
        ->first(fn (DataSource $source): bool => ($source->settings[DemoProvision::IMPORT_DATABASE_SETTING] ?? false) === true);
}

it('creates a manual-import Database connection to the demo order database when configured', function (): void {
    demoImportDatabase();

    $this->artisan('demo:provision')->assertSuccessful();

    $connection = demoImportConnection();

    expect($connection)->not->toBeNull()
        ->and($connection->active)->toBeTrue()
        ->and($connection->import_enabled)->toBeTrue()
        ->and($connection->schedule_interval)->toBeNull()
        ->and($connection->settings)->toMatchArray([
            'db_driver' => 'mysql',
            'db_host' => 'shared-mysql',
            'db_port' => 3306,
            'db_database' => 'polybag_demo_import',
            'db_username' => 'demo_import_reader',
            'shipments_table' => 'shipments',
            'shipment_items_table' => 'shipment_items',
            'on_existing' => 'update_if_changed',
            'export_enabled' => true,
            'export_query' => DemoProvision::IMPORT_DATABASE_EXPORT_QUERY,
        ])
        ->and($connection->settings)->not->toHaveKey('db_password')
        ->and($connection->secret_settings)->toBe(['db_password' => 'reader-secret']);
});

it('creates no Database connection on a demo without a demo order database', function (): void {
    demoImportDatabase(['host' => null]);

    $this->artisan('demo:provision')->assertSuccessful();

    expect(DataSource::where('source_type', DatabaseSource::class)->count())->toBe(0);
});

it('skips the Database connection, naming what is missing, when the config is partial', function (): void {
    demoImportDatabase(['password' => null]);

    $this->artisan('demo:provision')
        ->expectsOutputToContain('DEMO_IMPORT_DB_PASSWORD')
        ->assertSuccessful();

    expect(demoImportConnection())->toBeNull();
});

it('updates the one Database connection on a second run', function (): void {
    demoImportDatabase();
    $this->artisan('demo:provision')->assertSuccessful();

    demoImportDatabase(['password' => 'rotated-secret']);
    $this->artisan('demo:provision')->assertSuccessful();

    expect(DataSource::where('source_type', DatabaseSource::class)->count())->toBe(1)
        ->and(demoImportConnection()->secret_settings['db_password'])->toBe('rotated-secret');
});

it('signs the customer in with their email, so they can choose email codes', function (): void {
    $this->artisan('demo:provision', ['--customer-email' => 'buyer@acme.example'])
        ->expectsOutputToContain('buyer@acme.example')
        ->expectsOutputToContain('can choose email codes')
        ->assertSuccessful();

    $customer = User::where('email', 'buyer@acme.example')->sole();

    expect($customer->username)->toBeNull()
        ->and($customer->name)->toBe('Customer')
        ->and($customer->role)->toBe(Role::Admin)
        ->and(User::where('username', 'customer')->exists())->toBeFalse()
        ->and(app(SettingsService::class)->get('require_mfa'))->toBeTruthy();

    $this->artisan('demo:provision', ['--customer-email' => 'buyer@acme.example'])
        ->expectsOutputToContain('password unchanged')
        ->assertSuccessful();

    expect(User::count())->toBe(2);
});

it('refuses a customer email that is not one, before changing anything', function (): void {
    $this->artisan('demo:provision', ['--customer-email' => 'not-an-email'])
        ->expectsOutputToContain('not an email address')
        ->assertFailed();

    expect(User::count())->toBe(0);
});

it('turns MFA off and leaves out Amazon Shipping with --no-mfa', function (): void {
    demoSandboxCredentials();

    $this->artisan('demo:provision', ['--no-mfa' => true])
        ->expectsOutputToContain('MFA is off')
        ->assertSuccessful();

    expect(app(SettingsService::class)->get('require_mfa'))->toBeFalsy()
        ->and(DataSource::where('source_type', AmazonSource::class)->exists())->toBeFalse()
        ->and(CarrierAccount::count())->toBe(3);
});

it('switches off its own Amazon Shipping when a later run turns MFA off, and back on with MFA', function (): void {
    demoSandboxCredentials();
    $this->artisan('demo:provision')->assertSuccessful();

    $this->artisan('demo:provision', ['--no-mfa' => true])->assertSuccessful();

    expect(DataSource::where('source_type', AmazonSource::class)->sole()->active)->toBeFalse()
        ->and(app(SettingsService::class)->get('require_mfa'))->toBeFalsy();

    $this->artisan('demo:provision')->assertSuccessful();

    expect(DataSource::where('source_type', AmazonSource::class)->sole()->active)->toBeTrue()
        ->and(app(SettingsService::class)->get('require_mfa'))->toBeTruthy();
});

it('refuses --no-mfa while an Amazon connection the prospect made is active', function (): void {
    $this->artisan('demo:provision')->assertSuccessful();
    DataSource::create([
        'name' => 'Prospect Amazon',
        'source_type' => AmazonSource::class,
        'active' => true,
        'settings' => ['auth_mode' => 'authorization_code'],
    ]);

    $this->artisan('demo:provision', ['--no-mfa' => true])
        ->expectsOutputToContain('Disconnect it first')
        ->assertFailed();

    expect(app(SettingsService::class)->get('require_mfa'))->toBeTruthy();
});

/*
|--------------------------------------------------------------------------
| shipping-rules/07 — the PRD's example rules
|--------------------------------------------------------------------------
*/

/**
 * Each example rule as a comparable snapshot: what it does, where, and on
 * what, with no IDs that a second run could change.
 *
 * @return array<string, array<string, mixed>>
 */
function demoRuleSnapshot(): array
{
    return ShippingRule::query()
        ->with(['shippingMethods', 'clients', 'actions.targetServices', 'actions.targetCarriers', 'actions.targetSpecialServices'])
        ->orderBy('priority')
        ->get()
        ->mapWithKeys(fn (ShippingRule $rule): array => [$rule->name => [
            'group' => $rule->group,
            'conditions' => $rule->conditionList(),
            'methods' => $rule->shippingMethods->pluck('name')->all(),
            'clients' => $rule->clients->pluck('is_default')->all(),
            'actions' => $rule->actions->map(fn ($action): array => [
                'type' => $action->type,
                'config' => $action->config,
                'carriers' => $action->targetCarriers->pluck('name')->all(),
                'services' => $action->targetServices->pluck('service_code')->all(),
                'special_services' => $action->targetSpecialServices->pluck('code')->all(),
            ])->all(),
        ]])
        ->all();
}

it('seeds the guardrail and service routing example rules, with synthetic values', function (): void {
    $this->artisan('demo:provision')->assertSuccessful();

    expect(demoRuleSnapshot())->toBe([
        DemoProvision::RULE_INTERNATIONAL_REVIEW => [
            'group' => ShippingRuleGroup::Guardrail,
            'conditions' => [['type' => 'destination', 'data' => ['operator' => 'in', 'preset' => 'international']]],
            'methods' => [DemoProvision::INTERNATIONAL_METHOD],
            'clients' => [],
            'actions' => [[
                'type' => HoldForPersonAction::KEY,
                'config' => [],
                'carriers' => [],
                'services' => [],
                'special_services' => [],
            ]],
        ],
        DemoProvision::RULE_PRICE_LIMIT => [
            'group' => ShippingRuleGroup::Guardrail,
            'conditions' => [],
            'methods' => [],
            'clients' => [],
            'actions' => [[
                'type' => PriceLimitAction::KEY,
                'config' => [
                    'price_limit' => 40,
                    'sold_through' => ShippingRuleSoldThrough::Any->value,
                ],
                'carriers' => [],
                'services' => [],
                'special_services' => [],
            ]],
        ],
        DemoProvision::RULE_CLIENT_CARRIER_BLOCK => [
            'group' => ShippingRuleGroup::Guardrail,
            'conditions' => [],
            'methods' => [],
            'clients' => [true],
            'actions' => [[
                'type' => BlockAction::KEY,
                'config' => [
                    'applies_to' => ShippingRuleBlockScope::Everyone->value,
                    'sold_through' => ShippingRuleSoldThrough::Any->value,
                ],
                'carriers' => [Carrier::ONTRAC],
                'services' => [],
                'special_services' => [],
            ]],
        ],
        DemoProvision::RULE_HIGH_VALUE_RESIDENTIAL => [
            'group' => ShippingRuleGroup::Guardrail,
            'conditions' => [
                ['type' => 'order_value', 'data' => ['operator' => '>=', 'value' => 300]],
                ['type' => 'address_type', 'data' => ['type' => 'residential']],
            ],
            'methods' => [],
            'clients' => [],
            'actions' => [
                [
                    'type' => AddSpecialServiceAction::KEY,
                    'config' => ['mode' => SpecialServiceMode::Required->value],
                    'carriers' => [],
                    'services' => [],
                    'special_services' => ['signature_required'],
                ],
                [
                    'type' => AddSpecialServiceAction::KEY,
                    'config' => ['mode' => SpecialServiceMode::Default->value],
                    'carriers' => [],
                    'services' => [],
                    'special_services' => ['declared_value'],
                ],
            ],
        ],
        DemoProvision::RULE_REMOTE_US_PRIORITY => [
            'group' => ShippingRuleGroup::Routing,
            'conditions' => [[
                'type' => 'destination',
                'data' => [
                    'operator' => 'in',
                    'preset' => 'countries',
                    'countries' => ['US', 'PR'],
                    'regions' => ['US-AK', 'US-HI'],
                ],
            ]],
            'methods' => [DemoProvision::AMAZON_SHIPPING_METHOD],
            'clients' => [],
            'actions' => [[
                'type' => PreferAction::KEY,
                'config' => [
                    'shopify_auto' => false,
                    'sold_through' => ShippingRuleSoldThrough::Any->value,
                ],
                'carriers' => [],
                'services' => ['PRIORITY_MAIL'],
                'special_services' => [],
            ]],
        ],
        DemoProvision::RULE_HEAVY_REQUIRE_UPS => [
            'group' => ShippingRuleGroup::Routing,
            'conditions' => [[
                'type' => 'weight',
                'data' => ['operator' => '>=', 'value' => 10],
            ]],
            'methods' => [DemoProvision::AMAZON_SHIPPING_METHOD],
            'clients' => [],
            'actions' => [[
                'type' => RequireAction::KEY,
                'config' => [
                    'shopify_auto' => false,
                    'sold_through' => ShippingRuleSoldThrough::Any->value,
                ],
                'carriers' => [],
                'services' => ['03'],
                'special_services' => [],
            ]],
        ],
        DemoProvision::RULE_MEDIUM_ALSO_UPS => [
            'group' => ShippingRuleGroup::Routing,
            'conditions' => [[
                'type' => 'weight',
                'data' => ['operator' => '>=', 'value' => 5],
            ]],
            'methods' => [DemoProvision::AMAZON_SHIPPING_METHOD],
            'clients' => [],
            'actions' => [[
                'type' => AlsoRateShopAction::KEY,
                'config' => [
                    'sold_through' => ShippingRuleSoldThrough::Any->value,
                ],
                'carriers' => [],
                'services' => ['03'],
                'special_services' => [],
            ]],
        ],
    ]);
});

it('applies the example guardrail and routing rules to the shipments they describe', function (): void {
    $this->artisan('demo:provision')->assertSuccessful();

    $ground = ShippingMethod::where('name', 'Standard Ground')->sole();
    $international = ShippingMethod::where('name', DemoProvision::INTERNATIONAL_METHOD)->sole();
    $location = Location::where('is_default', true)->sole();
    $client = Client::where('is_default', true)->sole();
    $shipment = fn (ShippingMethod $method, array $address) => Shipment::factory()->create([
        ...$address,
        'shipping_method_id' => $method->id,
        'location_id' => $location->id,
        'client_id' => $client->id,
    ]);

    $toronto = app(RuleEvaluator::class)->planFor($shipment($international, ['country' => 'CA', 'state_or_province' => 'ON', 'postal_code' => 'M5H 2N2']));
    $ohioShipment = $shipment($ground, ['country' => 'US', 'state_or_province' => 'OH', 'postal_code' => '43004', 'value' => 50.00]);
    $ohioLight = Package::factory()->for($ohioShipment)->create(['weight' => 2.0]);
    $ohioPlan = app(RuleEvaluator::class)->planFor($ohioShipment, $ohioLight);

    $hawaiiShipment = $shipment($ground, ['country' => 'US', 'state_or_province' => 'HI', 'postal_code' => '96813', 'value' => 350.00, 'residential' => true]);
    $hawaiiHeavy = Package::factory()->for($hawaiiShipment)->create(['weight' => 12.0]);
    $hawaiiPlan = app(RuleEvaluator::class)->planFor($hawaiiShipment, $hawaiiHeavy);

    expect($toronto->holdingRuleNames())->toBe([DemoProvision::RULE_INTERNATIONAL_REVIEW])
        ->and(array_map(fn ($e): string => $e->ruleName, $toronto->priceLimits))->toBe([DemoProvision::RULE_PRICE_LIMIT])
        ->and(array_map(fn ($e): string => $e->ruleName, $toronto->hardBlocks))->toBe([DemoProvision::RULE_CLIENT_CARRIER_BLOCK])
        ->and($ohioPlan->isHeld())->toBeFalse()
        ->and($ohioPlan->routingRules)->toBeEmpty()
        ->and($ohioPlan->alsoRateShopRules)->toBeEmpty()
        ->and($ohioPlan->specialServices)->toBeEmpty()
        ->and(array_map(fn ($e): string => $e->ruleName, $ohioPlan->priceLimits))->toBe([DemoProvision::RULE_PRICE_LIMIT])
        ->and(array_map(fn ($e): string => $e->ruleName, $ohioPlan->hardBlocks))->toBe([DemoProvision::RULE_CLIENT_CARRIER_BLOCK])
        ->and(array_map(fn ($r): string => $r->ruleName, $hawaiiPlan->routingRules))
        ->toBe([DemoProvision::RULE_REMOTE_US_PRIORITY, DemoProvision::RULE_HEAVY_REQUIRE_UPS])
        ->and(array_map(fn ($r): string => $r->ruleName, $hawaiiPlan->alsoRateShopRules))
        ->toBe([DemoProvision::RULE_MEDIUM_ALSO_UPS])
        ->and($hawaiiPlan->specialServiceCodesByMode())
        ->toBe(['required' => ['signature_required'], 'default' => ['declared_value']])
        ->and([$toronto, $ohioPlan, $hawaiiPlan])->each(fn ($plan) => $plan->hasUnreadableRules()->toBeFalse());
});

it('leaves each example rule once, unchanged, when run again', function (): void {
    $this->artisan('demo:provision')->assertSuccessful();
    $first = demoRuleSnapshot();

    $this->artisan('demo:provision')
        ->expectsOutputToContain('exists, unchanged')
        ->assertSuccessful();

    expect(ShippingRule::count())->toBe(7)
        ->and(demoRuleSnapshot())->toBe($first)
        ->and(DB::table('shipping_method_shipping_rule')->count())->toBe(4)
        ->and(DB::table('client_shipping_rule')->count())->toBe(1);
});

it('keeps what the presenter changed on a second run', function (): void {
    $this->artisan('demo:provision')->assertSuccessful();

    $priceRule = ShippingRule::where('name', DemoProvision::RULE_PRICE_LIMIT)->sole();
    $priceRule->replaceActions([[
        'type' => PriceLimitAction::KEY,
        'config' => ['price_limit' => 75.0, 'sold_through' => ShippingRuleSoldThrough::Any->value],
    ]]);

    $this->artisan('demo:provision')->assertSuccessful();

    expect(ShippingRule::where('name', DemoProvision::RULE_PRICE_LIMIT)->sole()->actions()->sole()->priceLimit())->toBe(75.0);
});
