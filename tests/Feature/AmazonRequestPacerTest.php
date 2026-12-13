<?php

use App\Http\Integrations\Amazon\AmazonRequestPacer;
use App\Http\Integrations\Amazon\AmazonSpApiConnector;
use App\Http\Integrations\Amazon\Requests\GetMarketplaceParticipations;
use App\Http\Integrations\Amazon\Requests\SearchCatalogItems;
use App\Http\Integrations\Amazon\Requests\SearchListingsItems;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

/**
 * A pacer whose requests each take `$latencyMilliseconds`, answered at
 * `$rateLimit` a second.
 */
function pacerWithLatency(int $latencyMilliseconds, string $rateLimit = '5.0'): AmazonRequestPacer
{
    Cache::put('amazon_sp_api_access_token_'.md5('synthetic-refresh-token'), 'synthetic-access-token', 3600);

    $answer = function () use ($latencyMilliseconds, $rateLimit): MockResponse {
        Carbon::setTestNow(now()->addMilliseconds($latencyMilliseconds));

        return MockResponse::make(['items' => []], 200, ['x-amzn-RateLimit-Limit' => $rateLimit]);
    };

    Saloon::fake([SearchListingsItems::class => $answer, SearchCatalogItems::class => $answer]);

    return new AmazonRequestPacer(AmazonSpApiConnector::fromSettings(['refresh_token' => 'synthetic-refresh-token']));
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-10-28 00:00:00.000');
    Sleep::fake();
});

it('sends the next request at once when the last one took longer than the interval', function (): void {
    $pacer = pacerWithLatency(300);

    $pacer->send(new SearchListingsItems('A0SYNTHSELLER1'), SearchListingsItems::DEFAULT_RATE_LIMIT);
    $pacer->send(new SearchListingsItems('A0SYNTHSELLER1'), SearchListingsItems::DEFAULT_RATE_LIMIT);

    Sleep::assertNeverSlept();
});

it('waits only what is left of the interval since the last request started', function (): void {
    $pacer = pacerWithLatency(50);

    $pacer->send(new SearchListingsItems('A0SYNTHSELLER1'), SearchListingsItems::DEFAULT_RATE_LIMIT);
    $pacer->send(new SearchListingsItems('A0SYNTHSELLER1'), SearchListingsItems::DEFAULT_RATE_LIMIT);

    Sleep::assertSequence([Sleep::for(150)->milliseconds()]);
});

it('paces each operation on its own', function (): void {
    $pacer = pacerWithLatency(0);

    $pacer->send(new SearchListingsItems('A0SYNTHSELLER1'), SearchListingsItems::DEFAULT_RATE_LIMIT);
    $pacer->send(new SearchCatalogItems, SearchCatalogItems::DEFAULT_RATE_LIMIT);

    Sleep::assertNeverSlept();
});

it('does not multiply connector 429 retries across pacer attempts for multi-try requests', function (): void {
    Cache::put('amazon_sp_api_access_token_'.md5('synthetic-refresh-token'), 'synthetic-access-token', 3600);

    $attempts = 0;

    Saloon::fake([
        GetMarketplaceParticipations::class => function () use (&$attempts): MockResponse {
            $attempts++;

            return MockResponse::make(['errors' => [['code' => 'QuotaExceeded']]], 429, ['x-amzn-RateLimit-Limit' => '2.0']);
        },
    ]);

    $connector = AmazonSpApiConnector::fromSettings(['refresh_token' => 'synthetic-refresh-token']);
    $connector->retryInterval = 0;

    $response = (new AmazonRequestPacer($connector))->send(new GetMarketplaceParticipations, 2.0);

    expect($response->status())->toBe(429)
        ->and($attempts)->toBe(AmazonRequestPacer::MAX_ATTEMPTS);
});

it('returns 4xx responses immediately without retrying through the pacer', function (): void {
    Cache::put('amazon_sp_api_access_token_'.md5('synthetic-refresh-token'), 'synthetic-access-token', 3600);

    $attempts = 0;

    Saloon::fake([
        GetMarketplaceParticipations::class => function () use (&$attempts): MockResponse {
            $attempts++;

            return MockResponse::make(['errors' => [['code' => 'Unauthorized']]], 403);
        },
    ]);

    $connector = AmazonSpApiConnector::fromSettings(['refresh_token' => 'synthetic-refresh-token']);
    $connector->retryInterval = 0;

    $response = (new AmazonRequestPacer($connector))->send(new GetMarketplaceParticipations, 2.0);

    expect($response->status())->toBe(403)
        ->and($attempts)->toBe(1);
});

it('returns the final 5xx response after connector retries without looping in the pacer', function (): void {
    Cache::put('amazon_sp_api_access_token_'.md5('synthetic-refresh-token'), 'synthetic-access-token', 3600);

    $attempts = 0;

    Saloon::fake([
        GetMarketplaceParticipations::class => function () use (&$attempts): MockResponse {
            $attempts++;

            return MockResponse::make(['errors' => [['code' => 'InternalFailure']]], 503);
        },
    ]);

    $connector = AmazonSpApiConnector::fromSettings(['refresh_token' => 'synthetic-refresh-token']);
    $connector->retryInterval = 0;

    $response = (new AmazonRequestPacer($connector))->send(new GetMarketplaceParticipations, 2.0);

    expect($response->status())->toBe(503)
        ->and($attempts)->toBe(3);
});
