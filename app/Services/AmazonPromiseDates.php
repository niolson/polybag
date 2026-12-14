<?php

namespace App\Services;

use App\Enums\AmazonMarketplace;
use App\Http\Integrations\Amazon\AmazonSpApiEnvironment;
use Carbon\CarbonImmutable;
use Saloon\Http\Request;
use Throwable;

/**
 * Amazon's promises and order windows as calendar days (`carrier-aware-deadlines/03`).
 *
 * Amazon writes a rate's `promise.deliveryWindow.end`, an order's
 * `shipByWindow`/`deliverByWindow.latestDateTime` and a label's
 * `promisedDeliveryDate` as the last second of a day in UTC with no offset:
 * `…T06:59:59Z` is 23:59:59 Pacific the day before. The day is the
 * marketplace's, not the ship-from's, the ship-to's or the Location's, so
 * reading the UTC date, or the Location's, lands a day late.
 */
class AmazonPromiseDates
{
    /** For a marketplace ID this code does not know. */
    public const FALLBACK_TIMEZONE = 'America/Los_Angeles';

    public function __construct(private readonly AmazonSpApiEnvironment $environment) {}

    /**
     * The calendar day an Amazon timestamp ends, `Y-m-d`, or null for none.
     *
     * @param  class-string<Request>  $request  the SP-API request it came back from, so a canned sandbox time is not reported
     */
    public function dateOf(mixed $timestamp, ?string $marketplaceId, string $request): ?string
    {
        return $this->inMarketplaceTime($timestamp, $marketplaceId, $request)?->toDateString();
    }

    /**
     * The same timestamp, expressed in the marketplace's timezone, so anything
     * that shows its date shows Amazon's day.
     *
     * Every timestamp should end the day there. One that does not is logged,
     * not refused: it means a marketplace's timezone was guessed wrong, or
     * Amazon changed what it sends. The sandbox's times are canned and never
     * end a day, so they are not logged.
     *
     * @param  class-string<Request>  $request
     */
    public function inMarketplaceTime(mixed $timestamp, ?string $marketplaceId, string $request): ?CarbonImmutable
    {
        if (! is_string($timestamp) || trim($timestamp) === '') {
            return null;
        }

        try {
            $local = CarbonImmutable::parse($timestamp)->setTimezone(self::timezoneFor($marketplaceId));
        } catch (Throwable) {
            return null;
        }

        if ($local->format('H:i:s') !== '23:59:59' && ! $this->environment->usesSandbox($request)) {
            logger()->warning('Amazon timestamp does not end a day in its marketplace timezone', [
                'marketplace_id' => $marketplaceId,
                'timezone' => $local->timezoneName,
                'timestamp' => $timestamp,
            ]);
        }

        return $local;
    }

    public static function timezoneFor(?string $marketplaceId): string
    {
        return AmazonMarketplace::tryFrom((string) $marketplaceId)?->timezone() ?? self::FALLBACK_TIMEZONE;
    }
}
