<?php

use App\Enums\AmazonMarketplace;
use App\Http\Integrations\Amazon\Requests\GetShippingRates;
use App\Models\Setting;
use App\Services\AmazonPromiseDates;
use App\Services\SettingsService;
use Illuminate\Support\Facades\Log;

/*
 * Amazon writes a promise as the last second of the marketplace's day, in UTC
 * (`carrier-aware-deadlines/03`).
 */

it('reads a US promise as the Pacific day before its UTC date', function (string $timestamp, string $date): void {
    expect(app(AmazonPromiseDates::class)->dateOf($timestamp, AmazonMarketplace::UnitedStates->value, GetShippingRates::class))
        ->toBe($date);
})->with([
    'daylight saving time' => ['2026-09-16T06:59:59Z', '2026-09-15'],
    'standard time' => ['2026-12-16T07:59:59Z', '2026-12-15'],
]);

it('reads each marketplace in its own timezone', function (AmazonMarketplace $marketplace, string $timestamp, string $date): void {
    expect(app(AmazonPromiseDates::class)->dateOf($timestamp, $marketplace->value, GetShippingRates::class))->toBe($date);
})->with([
    'Canada, Pacific' => [AmazonMarketplace::Canada, '2026-12-16T07:59:59Z', '2026-12-15'],
    'Mexico, Pacific' => [AmazonMarketplace::Mexico, '2026-12-16T07:59:59Z', '2026-12-15'],
    // 23:59:59 in São Paulo (UTC−3, no daylight saving time).
    'Brazil, São Paulo' => [AmazonMarketplace::Brazil, '2026-12-16T02:59:59Z', '2026-12-15'],
]);

it('falls back to Pacific for a marketplace it does not know, or none', function (?string $marketplaceId): void {
    expect(app(AmazonPromiseDates::class)->dateOf('2026-12-16T07:59:59Z', $marketplaceId, GetShippingRates::class))
        ->toBe('2026-12-15');
})->with(['an unknown ID' => ['A1F83G8C2ARO7P'], 'none' => [null]]);

it('gives no date for no timestamp, or one that is not a time', function (mixed $timestamp): void {
    expect(app(AmazonPromiseDates::class)->dateOf($timestamp, AmazonMarketplace::UnitedStates->value, GetShippingRates::class))
        ->toBeNull();
})->with([[null], [''], ['not a time'], [42]]);

it('expresses the timestamp in the marketplace timezone, so its date is the day', function (): void {
    $local = app(AmazonPromiseDates::class)->inMarketplaceTime('2026-09-08T06:59:59Z', AmazonMarketplace::UnitedStates->value, GetShippingRates::class);

    expect($local?->toIso8601String())->toBe('2026-09-07T23:59:59-07:00');
});

it('warns about a timestamp that does not end a day in its marketplace, and still gives its date', function (): void {
    Log::spy();

    $date = app(AmazonPromiseDates::class)->dateOf('2026-12-16T04:59:59Z', AmazonMarketplace::Canada->value, GetShippingRates::class);

    expect($date)->toBe('2026-12-15');
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => str_contains($message, 'does not end a day')
        && $context['marketplace_id'] === AmazonMarketplace::Canada->value
        && $context['timezone'] === 'America/Los_Angeles'
        && $context['timestamp'] === '2026-12-16T04:59:59Z');
});

it('does not warn about a timestamp that ends the day', function (): void {
    Log::spy();

    app(AmazonPromiseDates::class)->dateOf('2026-12-16T07:59:59Z', AmazonMarketplace::UnitedStates->value, GetShippingRates::class);

    Log::shouldNotHaveReceived('warning');
});

it('does not warn about the sandbox, whose times are canned', function (): void {
    Setting::create(['key' => 'sandbox_mode', 'value' => '1', 'type' => 'boolean', 'group' => 'testing']);
    app(SettingsService::class)->clearCache();
    Log::spy();

    $date = app(AmazonPromiseDates::class)->dateOf('2026-09-12T20:00:43.966Z', AmazonMarketplace::UnitedStates->value, GetShippingRates::class);

    expect($date)->toBe('2026-09-12');
    Log::shouldNotHaveReceived('warning');
});
