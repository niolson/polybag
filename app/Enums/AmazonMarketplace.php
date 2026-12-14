<?php

namespace App\Enums;

use App\Services\AmazonPromiseDates;

enum AmazonMarketplace: string
{
    case UnitedStates = 'ATVPDKIKX0DER';
    case Canada = 'A2EUQ1WTGCTBG2';
    case Mexico = 'A1AM78C64UM0Y8';
    case Brazil = 'A2Q3Y263D00KWC';

    public function label(): string
    {
        return match ($this) {
            self::UnitedStates => 'Amazon.com',
            self::Canada => 'Amazon.ca',
            self::Mexico => 'Amazon.com.mx',
            self::Brazil => 'Amazon.com.br',
        };
    }

    public function countryCode(): string
    {
        return match ($this) {
            self::UnitedStates => 'US',
            self::Canada => 'CA',
            self::Mexico => 'MX',
            self::Brazil => 'BR',
        };
    }

    /**
     * The timezone whose calendar day Amazon's promises and order windows end
     * on (`carrier-aware-deadlines/03`). Amazon gives each as the last second
     * of a day in UTC with no offset, so the day can only be read in a zone
     * the code knows. Only the US is verified, by production probes; it held
     * whatever the ship-from or ship-to. Canada rests on one seller's report,
     * Mexico and Brazil are assumptions: {@see AmazonPromiseDates} logs a
     * timestamp that does not end the day here, which is how to find out.
     */
    public function timezone(): string
    {
        return match ($this) {
            self::UnitedStates, self::Canada, self::Mexico => 'America/Los_Angeles',
            self::Brazil => 'America/Sao_Paulo',
        };
    }

    /**
     * Whether a listing's price includes consumption tax, which a customs
     * value excludes (`manual-ship-contents/03`). Amazon.com and Amazon.ca
     * add sales tax, GST and HST at checkout; Mexico's IVA and Brazil's taxes
     * are in the price shown.
     */
    public function pricesIncludeTax(): bool
    {
        return match ($this) {
            self::UnitedStates, self::Canada => false,
            self::Mexico, self::Brazil => true,
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $marketplace) {
            $options[$marketplace->value] = "{$marketplace->label()} ({$marketplace->countryCode()})";
        }

        return $options;
    }

    /**
     * These marketplaces by label and country code, as the connection form
     * names them; an unsupported ID as itself.
     *
     * @param  list<string>  $marketplaceIds
     */
    public static function names(array $marketplaceIds): string
    {
        return implode(', ', array_map(
            fn (string $marketplaceId): string => ($marketplace = self::tryFrom($marketplaceId)) === null
                ? $marketplaceId
                : "{$marketplace->label()} ({$marketplace->countryCode()})",
            $marketplaceIds,
        ));
    }
}
