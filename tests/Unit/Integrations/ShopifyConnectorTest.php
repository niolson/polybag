<?php

use App\Http\Integrations\Shopify\Requests\GraphQL;
use App\Http\Integrations\Shopify\ShopifyConnector;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\Response;

function shopifyRetryConnector(MockClient $mockClient): ShopifyConnector
{
    $connector = ShopifyConnector::fromSettings([
        'shop_domain' => 'test-shop.myshopify.com',
        'client_id' => 'test-client-id',
        'client_secret' => 'test-client-secret',
        'oauth_access_token' => 'shpat_test_token',
    ]);
    $connector->retryInterval = 0;
    $connector->withMockClient($mockClient);

    return $connector;
}

it('does not retry 4xx client errors', function (int $status): void {
    $attempts = 0;
    $connector = shopifyRetryConnector(new MockClient([
        GraphQL::class => function () use (&$attempts, $status): MockResponse {
            $attempts++;

            return MockResponse::make(['errors' => 'Client error'], $status);
        },
    ]));

    expect(fn (): Response => $connector->send(new GraphQL('{ shop { name } }')))
        ->toThrow(RequestException::class);

    expect($attempts)->toBe(1);
})->with([400, 401, 403, 404, 422]);

it('retries transient 429 and 5xx errors', function (int $status): void {
    $attempts = 0;
    $connector = shopifyRetryConnector(new MockClient([
        GraphQL::class => function () use (&$attempts, $status): MockResponse {
            $attempts++;

            if ($attempts < 3) {
                return MockResponse::make(['errors' => 'Transient error'], $status);
            }

            return MockResponse::make(['data' => ['shop' => ['name' => 'Test']]], 200);
        },
    ]));

    $response = $connector->send(new GraphQL('{ shop { name } }'));

    expect($response->status())->toBe(200)
        ->and($attempts)->toBe(3);
})->with([429, 500, 503]);
