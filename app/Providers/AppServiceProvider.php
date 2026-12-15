<?php

namespace App\Providers;

use App\Contracts\AddressValidationPlan;
use App\Contracts\PackageDraftWorkflow;
use App\Contracts\PackageLabelWorkflow;
use App\Contracts\PackageShippingWorkflow;
use App\Filament\Support\ValidationAttribute;
use App\Http\Integrations\Shopify\ShopifyOAuthProvider;
use App\Http\Integrations\Ups\UpsOAuthProvider;
use App\Http\Integrations\USPS\UspsOAuthProvider;
use App\Models\BoxSize;
use App\Models\Carrier;
use App\Models\CarrierAccount;
use App\Models\CarrierService;
use App\Models\DataSource;
use App\Models\Location;
use App\Models\Product;
use App\Models\Setting;
use App\Models\ShippingMethod;
use App\Models\ShippingRule;
use App\Models\User;
use App\Observers\AuditableObserver;
use App\Observers\SettingObserver;
use App\Services\AddressValidationService;
use App\Services\CacheService;
use App\Services\Carriers\CarrierRegistry;
use App\Services\Carriers\FakeCarrierAdapter;
use App\Services\Carriers\FakeCarrierLatency;
use App\Services\ClientContext;
use App\Services\FedexRegistrationService;
use App\Services\ManifestService;
use App\Services\OAuthProviderRegistry;
use App\Services\OAuthService;
use App\Services\PackageDrafts\EloquentPackageDraftWorkflow;
use App\Services\PackageLabels\EloquentPackageLabelWorkflow;
use App\Services\PackageShipping\EloquentPackageShippingWorkflow;
use App\Services\PickBatchService;
use App\Services\RateQuoteLogger;
use App\Services\RuleEvaluator;
use App\Services\SettingsService;
use App\Services\ShippingRateService;
use App\Services\ShippingRules\ShippingRuleActions;
use App\Services\ShippingRules\ShippingRuleConditions;
use App\Services\Validation\ShipmentValidationPlan;
use Filament\Forms\Components\Field;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use SocialiteProviders\Azure\Provider;
use SocialiteProviders\Manager\SocialiteWasCalled;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(SettingsService::class);
        $this->app->scoped(ClientContext::class);
        $this->app->singleton(CacheService::class);
        $this->app->singleton(RateQuoteLogger::class);
        $this->app->singleton(ShippingRuleConditions::class);
        $this->app->singleton(ShippingRuleActions::class);
        $this->app->singleton(RuleEvaluator::class);
        $this->app->singleton(CarrierRegistry::class);
        $this->app->scoped(FakeCarrierLatency::class, fn (): FakeCarrierLatency => FakeCarrierLatency::fromConfig());
        $this->app->singleton(ShippingRateService::class);
        $this->app->singleton(ManifestService::class);
        $this->app->singleton(PickBatchService::class);
        $this->app->singleton(OAuthProviderRegistry::class);
        $this->app->singleton(OAuthService::class);
        $this->app->singleton(FedexRegistrationService::class);
        $this->app->singleton(PackageDraftWorkflow::class, EloquentPackageDraftWorkflow::class);
        $this->app->singleton(PackageLabelWorkflow::class, EloquentPackageLabelWorkflow::class);
        $this->app->singleton(PackageShippingWorkflow::class, EloquentPackageShippingWorkflow::class);

        $this->app->singleton(AddressValidationPlan::class, ShipmentValidationPlan::class);
        $this->app->singleton(AddressValidationService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (str_starts_with(config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        // Workers keep singletons between jobs; settings saved meanwhile must
        // reach the next job (`ClientContext` is scoped, so the worker resets it).
        Queue::before(function (): void {
            $this->app->make(SettingsService::class)->forgetResolved();
        });

        Event::listen(function (SocialiteWasCalled $event): void {
            $event->extendSocialite('azure', Provider::class);
        });

        AuditableObserver::observe([
            User::class,
            Carrier::class,
            CarrierAccount::class,
            CarrierService::class,
            DataSource::class,
            Location::class,
            BoxSize::class,
            ShippingMethod::class,
            ShippingRule::class,
            Product::class,
        ]);
        Setting::observe(SettingObserver::class);

        Field::configureUsing(ValidationAttribute::configure(...));

        // Register OAuth providers
        app(OAuthProviderRegistry::class)->register(new ShopifyOAuthProvider);
        app(OAuthProviderRegistry::class)->register(new UpsOAuthProvider);
        app(OAuthProviderRegistry::class)->register(new UspsOAuthProvider);

        if (config('app.fake_carriers')) {
            $registry = app(CarrierRegistry::class);

            foreach ([Carrier::USPS, Carrier::FEDEX, Carrier::UPS] as $carrier) {
                $registry->registerInstance($carrier, new FakeCarrierAdapter($carrier));
            }
        }
    }
}
