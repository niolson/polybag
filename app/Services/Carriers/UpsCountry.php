<?php

namespace App\Services\Carriers;

use App\Enums\DestinationZone;

/**
 * Translates a stored country into the country code UPS knows an address by.
 *
 * UPS treats each US territory as a country of its own. An address sent as
 * country `US` with state `PR`, `VI`, `GU`, `AS` or `MP` is refused with
 * "Invalid Destination Postal Code and City" (111539), while the same address
 * sent with the territory as its country rates, with or without the state.
 * Imports store a territory either way (country `PR`, or country `US` with
 * state `PR`), so the second form is translated here and the first passes
 * through.
 */
final class UpsCountry
{
    /**
     * The territory's code for a territory filed under US; the stored country
     * otherwise.
     */
    public static function code(?string $country, ?string $stateOrProvince): ?string
    {
        $state = strtoupper(trim((string) $stateOrProvince));

        if ($country === 'US' && in_array($state, DestinationZone::UsTerritories->states(), true)) {
            return $state;
        }

        return $country;
    }
}
