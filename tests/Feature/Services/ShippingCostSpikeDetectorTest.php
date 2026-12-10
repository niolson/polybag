<?php

use App\Models\DailyShippingStat;
use App\Models\Location;
use App\Services\ShippingCostSpikeDetector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
});

it('flags a spike when recent 7-day average cost rises at least 20% and $1 above the prior 30-day baseline', function (): void {
    $today = now(Location::timezone())->startOfDay();

    DailyShippingStat::create([
        'date' => $today->copy()->subDays(15)->toDateString(),
        'package_count' => 25,
        'costed_package_count' => 25,
        'total_cost' => '250.00', // $10.00 avg
        'total_weight' => '25.00',
    ]);

    DailyShippingStat::create([
        'date' => $today->copy()->subDays(2)->toDateString(),
        'package_count' => 12,
        'costed_package_count' => 12,
        'total_cost' => '156.00', // $13.00 avg (+30%, +$3.00)
        'total_weight' => '12.00',
    ]);

    $summary = app(ShippingCostSpikeDetector::class)->summary();

    expect($summary->isSpike)->toBeTrue()
        ->and($summary->recentAverage)->toBe(13.0)
        ->and($summary->baselineAverage)->toBe(10.0)
        ->and($summary->percentChange)->toBe(30.0)
        ->and($summary->absoluteChange)->toBe(3.0);
});

it('does not flag small increases or low-volume periods', function (): void {
    $today = now(Location::timezone())->startOfDay();

    // Small dollar rise (+25% on $2.00 is only +$0.50, below $1.00 floor).
    DailyShippingStat::create([
        'date' => $today->copy()->subDays(15)->toDateString(),
        'package_count' => 30,
        'costed_package_count' => 30,
        'total_cost' => '60.00',
        'total_weight' => '30.00',
    ]);
    DailyShippingStat::create([
        'date' => $today->copy()->subDays(2)->toDateString(),
        'package_count' => 15,
        'costed_package_count' => 15,
        'total_cost' => '37.50',
        'total_weight' => '15.00',
    ]);

    expect(app(ShippingCostSpikeDetector::class)->summary()->isSpike)->toBeFalse();

    // Too few recent packages (below 10).
    DailyShippingStat::query()->delete();
    Cache::flush();

    DailyShippingStat::create([
        'date' => $today->copy()->subDays(15)->toDateString(),
        'package_count' => 30,
        'costed_package_count' => 30,
        'total_cost' => '300.00',
        'total_weight' => '30.00',
    ]);
    DailyShippingStat::create([
        'date' => $today->copy()->subDays(2)->toDateString(),
        'package_count' => 5,
        'costed_package_count' => 5,
        'total_cost' => '100.00',
        'total_weight' => '5.00',
    ]);

    expect(app(ShippingCostSpikeDetector::class)->summary()->isSpike)->toBeFalse();
});

it('excludes today and unpriced packages from the averages', function (): void {
    $today = now(Location::timezone())->startOfDay();

    DailyShippingStat::create([
        'date' => $today->copy()->subDays(15)->toDateString(),
        'package_count' => 20,
        'costed_package_count' => 20,
        'total_cost' => '200.00', // $10.00
        'total_weight' => '20.00',
    ]);

    // 10 costed packages at $10.00 + 20 unpriced packages — average must remain $10.00, not $3.33.
    DailyShippingStat::create([
        'date' => $today->copy()->subDays(2)->toDateString(),
        'package_count' => 30,
        'costed_package_count' => 10,
        'total_cost' => '100.00',
        'total_weight' => '30.00',
    ]);

    // Expensive partial day today must not count yet.
    DailyShippingStat::create([
        'date' => $today->toDateString(),
        'package_count' => 15,
        'costed_package_count' => 15,
        'total_cost' => '750.00',
        'total_weight' => '15.00',
    ]);

    $summary = app(ShippingCostSpikeDetector::class)->summary();

    expect($summary->isSpike)->toBeFalse()
        ->and($summary->recentAverage)->toBe(10.0)
        ->and($summary->recentUncostedCount)->toBe(20);
});

it('reads back cleanly from a cache with serializable_classes disabled', function (): void {
    config()->set('cache.serializable_classes', false);
    config()->set('cache.stores.array.serialize', true);
    Cache::forgetDriver('array');

    $today = now(Location::timezone())->startOfDay();
    DailyShippingStat::create([
        'date' => $today->copy()->subDays(2)->toDateString(),
        'package_count' => 10,
        'costed_package_count' => 10,
        'total_cost' => '95.00',
        'total_weight' => '10.00',
    ]);

    $fresh = app(ShippingCostSpikeDetector::class)->summary();
    $cached = app(ShippingCostSpikeDetector::class)->summary();

    expect($cached)->toEqual($fresh)
        ->and($cached->recentAverage)->toBe(9.5);
});
