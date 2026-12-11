<?php

use App\Http\Integrations\Fedex\FedexConnector;
use App\Http\Integrations\Ups\UpsConnector;
use App\Http\Integrations\USPS\USPSConnector;
use App\Jobs\RefreshPackageTrackingJob;

it('outlasts one carrier request retrying to its limit', function (USPSConnector|UpsConnector|FedexConnector $connector): void {
    $tries = $connector->tries;
    $backoffMilliseconds = 0;

    for ($retry = 1; $retry < $tries; $retry++) {
        $backoffMilliseconds += $connector->useExponentialBackoff
            ? $connector->retryInterval * (2 ** ($retry - 1))
            : $connector->retryInterval;
    }

    $retryBudgetSeconds = $tries * $connector->getRequestTimeout() + $backoffMilliseconds / 1000;

    expect((new RefreshPackageTrackingJob(1))->timeout)->toBeGreaterThan($retryBudgetSeconds);
})->with([
    'USPS' => fn (): USPSConnector => new USPSConnector,
    'UPS' => fn (): UpsConnector => new UpsConnector,
    'FedEx' => fn (): FedexConnector => new FedexConnector,
]);

it('finishes before the queue hands the job out again', function (): void {
    expect((new RefreshPackageTrackingJob(1))->timeout)
        ->toBeLessThan(config('queue.connections.redis.retry_after'));
});
