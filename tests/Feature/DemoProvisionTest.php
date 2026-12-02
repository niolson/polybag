<?php

use App\Console\Commands\DemoProvision;
use App\Enums\Role;
use App\Enums\ShippingRuleAction;
use App\Enums\ShippingRuleTargetKind;
use App\Models\Carrier;
use App\Models\CarrierAccount;
use App\Models\CarrierAccountScope;
use App\Models\Channel;
use App\Models\Client;
use App\Models\DataSource;
use App\Models\Location;
use App\Models\Shipment;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodAlias;
use App\Models\ShippingRule;
use App\Models\User;
use App\Services\PhoneParserService;
use App\Services\PostageSources\MethodSourceAllowance;
use App\Services\RuleEvaluator;
use App\Services\SettingsService;
use App\Services\ShipmentImport\Sources\AmazonSource;
use App\Services\ShipmentImport\Sources\DatabaseSource;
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
        ->toBe(['03', 'FEDEX_GROUND', 'GROUND_HOME_DELIVERY', 'PRIORITY_MAIL', 'USPS_GROUND_ADVANTAGE', 'std-us-swa-mfn']);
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
    return ShippingRule::query()->orderBy('priority')->get()->mapWithKeys(fn (ShippingRule $rule): array => [$rule->name => [
        'action' => $rule->action,
        'target_kind' => $rule->target_kind,
        'price_limit' => $rule->priceLimit(),
        'conditions' => $rule->conditionList(),
        'methods' => $rule->shippingMethods->pluck('name')->all(),
        'services' => $rule->targetServices->pluck('service_code')->all(),
        'targets' => DB::table('shipping_rule_targets')->where('shipping_rule_id', $rule->id)->count(),
    ]])->all();
}

function demoStandardGroundPriority(): ?object
{
    return DB::table('carrier_service_shipping_method')
        ->join('carrier_services', 'carrier_services.id', '=', 'carrier_service_shipping_method.carrier_service_id')
        ->where('carrier_service_shipping_method.shipping_method_id', ShippingMethod::where('name', 'Standard Ground')->value('id'))
        ->where('carrier_services.service_code', 'PRIORITY_MAIL')
        ->select('carrier_service_shipping_method.*')
        ->first();
}

it('seeds the three example rules, with synthetic values', function (): void {
    $this->artisan('demo:provision')->assertSuccessful();

    expect(demoRuleSnapshot())->toBe([
        DemoProvision::RULE_HAWAII_ALASKA => [
            'action' => ShippingRuleAction::Prefer,
            'target_kind' => ShippingRuleTargetKind::Services,
            'price_limit' => null,
            'conditions' => [['type' => 'destination', 'data' => ['operator' => 'in', 'preset' => 'countries', 'countries' => ['US'], 'regions' => ['US-AK', 'US-HI']]]],
            'methods' => ['Standard Ground'],
            'services' => ['PRIORITY_MAIL'],
            'targets' => 1,
        ],
        DemoProvision::RULE_INTERNATIONAL_REVIEW => [
            'action' => ShippingRuleAction::DontAutoBuy,
            'target_kind' => ShippingRuleTargetKind::Everything,
            'price_limit' => null,
            'conditions' => [['type' => 'destination', 'data' => ['operator' => 'in', 'preset' => 'international']]],
            'methods' => [DemoProvision::INTERNATIONAL_METHOD],
            'services' => [],
            'targets' => 0,
        ],
        DemoProvision::RULE_PRICE_LIMIT => [
            'action' => ShippingRuleAction::DontAutoBuy,
            'target_kind' => ShippingRuleTargetKind::Price,
            'price_limit' => 40.0,
            'conditions' => [],
            'methods' => [],
            'services' => [],
            'targets' => 0,
        ],
    ]);
});

it('lists Priority Mail on Standard Ground and excludes it from rate shopping, so only the rule buys it', function (): void {
    $this->artisan('demo:provision')->assertSuccessful();

    $standardGround = ShippingMethod::where('name', 'Standard Ground')->sole();
    $rule = ShippingRule::where('name', DemoProvision::RULE_HAWAII_ALASKA)->sole();

    expect((bool) demoStandardGroundPriority()?->excluded_from_rate_shopping)->toBeTrue()
        ->and(app(MethodSourceAllowance::class)->unpermittedPreferTargets($rule, $standardGround))->toBeEmpty()
        ->and(app(MethodSourceAllowance::class)->servicesNoPreferRuleBuys($standardGround))->toBe([]);
});

it('applies the example rules to the shipments they describe', function (): void {
    $this->artisan('demo:provision')->assertSuccessful();

    $ground = ShippingMethod::where('name', 'Standard Ground')->sole();
    $international = ShippingMethod::where('name', DemoProvision::INTERNATIONAL_METHOD)->sole();
    $location = Location::where('is_default', true)->sole();
    $shipment = fn (ShippingMethod $method, array $address) => Shipment::factory()->create([...$address, 'shipping_method_id' => $method->id, 'location_id' => $location->id]);

    $hawaii = app(RuleEvaluator::class)->evaluate($shipment($ground, ['country' => 'US', 'state_or_province' => 'HI', 'postal_code' => '96813']));
    $toronto = app(RuleEvaluator::class)->evaluate($shipment($international, ['country' => 'CA', 'state_or_province' => 'ON', 'postal_code' => 'M5H 2N2']));
    $ohio = app(RuleEvaluator::class)->evaluate($shipment($ground, ['country' => 'US', 'state_or_province' => 'OH', 'postal_code' => '43004']));

    $withholding = fn ($result): array => array_map(fn ($exclusion): string => $exclusion->ruleName, $result->automationExclusions);

    expect($hawaii->preference?->ruleName)->toBe(DemoProvision::RULE_HAWAII_ALASKA)
        ->and($withholding($hawaii))->toBe([DemoProvision::RULE_PRICE_LIMIT])
        ->and($toronto->hasPreference())->toBeFalse()
        ->and($withholding($toronto))->toBe([DemoProvision::RULE_INTERNATIONAL_REVIEW, DemoProvision::RULE_PRICE_LIMIT])
        ->and($ohio->hasPreference())->toBeFalse()
        ->and($withholding($ohio))->toBe([DemoProvision::RULE_PRICE_LIMIT])
        ->and([$hawaii, $toronto, $ohio])->each(fn ($result) => $result->hasUnreadableRules()->toBeFalse());
});

it('leaves each example rule once, unchanged, when run again', function (): void {
    $this->artisan('demo:provision')->assertSuccessful();
    $first = demoRuleSnapshot();

    $this->artisan('demo:provision')
        ->expectsOutputToContain('exists, unchanged')
        ->assertSuccessful();

    expect(ShippingRule::count())->toBe(3)
        ->and(demoRuleSnapshot())->toBe($first)
        ->and(DB::table('shipping_method_shipping_rule')->count())->toBe(2)
        ->and(DB::table('carrier_service_shipping_method')
            ->where('shipping_method_id', ShippingMethod::where('name', 'Standard Ground')->value('id'))
            ->where('carrier_service_id', demoStandardGroundPriority()->carrier_service_id)
            ->count())->toBe(1);
});

it('keeps what the presenter changed on a second run', function (): void {
    $this->artisan('demo:provision')->assertSuccessful();

    $priority = demoStandardGroundPriority();
    DB::table('carrier_service_shipping_method')
        ->where('shipping_method_id', $priority->shipping_method_id)
        ->where('carrier_service_id', $priority->carrier_service_id)
        ->update(['excluded_from_rate_shopping' => false]);
    ShippingRule::where('name', DemoProvision::RULE_PRICE_LIMIT)->sole()->update(['price_limit' => 75]);

    $this->artisan('demo:provision')->assertSuccessful();

    expect((bool) demoStandardGroundPriority()->excluded_from_rate_shopping)->toBeFalse()
        ->and(ShippingRule::where('name', DemoProvision::RULE_PRICE_LIMIT)->sole()->priceLimit())->toBe(75.0);
});
