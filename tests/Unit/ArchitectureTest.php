<?php

use App\Http\Integrations\Amazon\AmazonSpApiConnector;
use App\Http\Integrations\Concerns\RetriesTransientErrors;
use App\Http\Integrations\Fedex\FedexConnector;
use App\Http\Integrations\Shopify\ShopifyConnector;
use App\Http\Integrations\Ups\UpsConnector;
use App\Http\Integrations\USPS\USPSConnector;
use App\Models\Client;
use App\Services\Customs\CustomsReadiness;
use App\Services\PostageSources\ObservedServiceMapper;
use App\Services\Shipping\DutiesTermsFilter;
use App\Support\Csv;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Pest\Arch\Repositories\ObjectsRepository;
use Saloon\Http\Connector;
use Symfony\Component\Finder\Finder;

afterAll(function (): void {
    // Pest Arch caches parsed PHP-Parser ASTs for every inspected namespace in
    // ObjectsRepository::$cachedObjectsPerPrefix (~500 MB on this codebase), and
    // each SingleArchExpectation's Blueprint retains a reference to that
    // repository instance for the lifetime of the PHPUnit worker. Empty the
    // cache array on the live instance before dropping the singleton so we
    // reclaim AST memory before the worker runs the rest of the suite.
    $instanceProperty = new ReflectionProperty(ObjectsRepository::class, 'instance');
    $repository = $instanceProperty->getValue();

    if ($repository instanceof ObjectsRepository) {
        $cacheProperty = new ReflectionProperty(ObjectsRepository::class, 'cachedObjectsPerPrefix');
        $cacheProperty->setValue($repository, []);
    }

    $instanceProperty->setValue(null, null);
    gc_collect_cycles();
    gc_mem_caches();
});

arch('debug helpers are never left in application code')
    ->expect(['dd', 'dump', 'ray', 'var_dump', 'print_r'])
    ->not->toBeUsed();

arch('CSV exports route through Csv helper for formula-injection neutralization')
    ->expect('fputcsv')
    ->not->toBeUsed()
    ->ignoring(Csv::class);

arch('contracts are interfaces')
    ->expect('App\Contracts')
    ->toBeInterfaces();

arch('enums are PHP enums')
    ->expect('App\Enums')
    ->toBeEnums();

arch('models extend Eloquent Model')
    ->expect('App\Models')
    ->toExtend(Model::class)
    ->ignoring('App\Models\Concerns');

arch('queued jobs implement ShouldQueue')
    ->expect('App\Jobs')
    ->toImplement(ShouldQueue::class)
    ->ignoring('App\Jobs\Middleware');

arch('DTOs do not depend on UI, HTTP controllers, console commands, or queued jobs')
    ->expect('App\DataTransferObjects')
    ->not->toUse([
        'App\Filament',
        'App\Http\Controllers',
        'App\Console',
        'App\Jobs',
    ]);

arch('API integrations do not depend on Filament UI or HTTP controllers')
    ->expect('App\Http\Integrations')
    ->not->toUse([
        'App\Filament',
        'App\Http\Controllers',
    ]);

arch('policies do not depend on Filament UI or HTTP controllers')
    ->expect('App\Policies')
    ->not->toUse([
        'App\Filament',
        'App\Http\Controllers',
    ]);

arch('models do not depend on HTTP controllers or Filament UI')
    ->expect('App\Models')
    ->not->toUse([
        'App\Http\Controllers',
        'App\Filament',
    ])
    ->ignoring([
        // Invalidates PrepaidDutiesReport's sidebar visibility cache when duties policy changes.
        Client::class,
    ]);

arch('services do not depend on HTTP controllers or Filament UI')
    ->expect('App\Services')
    ->not->toUse([
        'App\Http\Controllers',
        'App\Filament',
    ])
    ->ignoring([
        // These three build actionable Filament URLs for user-facing readiness/mapping notices.
        CustomsReadiness::class,
        DutiesTermsFilter::class,
        ObservedServiceMapper::class,
    ]);

arch('HTTP controllers do not bypass services to talk to Saloon integrations directly')
    ->expect('App\Http\Controllers')
    ->not->toUse('App\Http\Integrations');

arch('carrier and marketplace connectors guard retries with RetriesTransientErrors')
    ->expect([
        USPSConnector::class,
        UpsConnector::class,
        FedexConnector::class,
        AmazonSpApiConnector::class,
        ShopifyConnector::class,
    ])
    ->toUseTrait(RetriesTransientErrors::class);

test('every multi-try Saloon connector under app/Http/Integrations uses RetriesTransientErrors', function (): void {
    $unguarded = [];

    foreach (Finder::create()->files()->in(app_path('Http/Integrations'))->name('*Connector.php') as $file) {
        $relative = str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
        $class = 'App\\Http\\Integrations\\'.$relative;

        if (! class_exists($class) || ! is_subclass_of($class, Connector::class)) {
            continue;
        }

        $reflection = new ReflectionClass($class);
        $tries = $reflection->getDefaultProperties()['tries'] ?? 1;

        if (is_int($tries) && $tries > 1 && ! in_array(RetriesTransientErrors::class, class_uses_recursive($class), true)) {
            $unguarded[] = $class;
        }
    }

    expect($unguarded)->toBe([]);
});
