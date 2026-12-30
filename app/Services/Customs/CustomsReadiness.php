<?php

namespace App\Services\Customs;

use App\DataTransferObjects\Customs\CustomsFinding;
use App\DataTransferObjects\Customs\ResolvedCustomsTerms;
use App\DataTransferObjects\Shipping\AddressData;
use App\DataTransferObjects\Shipping\BlindPurchaseOffer;
use App\DataTransferObjects\Shipping\CustomsItem;
use App\DataTransferObjects\Shipping\RateResponse;
use App\Enums\AmazonChannelType;
use App\Enums\CustomsFindingSeverity;
use App\Enums\DutiesTerms;
use App\Enums\PackageStatus;
use App\Enums\PostageSourceKind;
use App\Enums\TaxRegistrationRegime;
use App\Filament\Pages\Settings;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\ProductResource;
use App\Filament\Resources\ShipmentResource;
use App\Models\Carrier;
use App\Models\CarrierAlias;
use App\Models\Client;
use App\Models\Package;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShippingOffer;
use App\Services\ExchangeRates\ShipmentAmountConverter;
use App\Services\PostageSources\PostageSourceResolver;
use App\Services\SettingsService;
use App\Services\ShipDateService;
use App\Services\Shipping\DutiesTermsFilter;
use App\Support\FedexRecipientEmail;
use App\Support\UspsProductIdentifier;
use Illuminate\Database\Eloquent\Model;

/**
 * The one customs readiness check (ADR-0008 decision 7): everything that can
 * be known about a label's customs data before a rate is bought, as findings
 * that either block the purchase or warn.
 *
 * Authoritative at purchase, where `EloquentPackageShippingWorkflow` refuses on
 * any block for every path: the Ship page, batch ship and automation. The Ship
 * page runs it before rating as a preview. Rate-dependent rules stay in
 * {@see DutiesTermsFilter}.
 *
 * Source-decided purchases are held only to the rules that read our own
 * declaration. A blind purchase sends none of it, and an Amazon Buy Shipping
 * offer builds its own from Amazon's catalog: a Shipping v2 `Item` has no
 * HS-code, origin, ITN or tax ID field, so no product record or Shipment
 * field of ours could change that label, and blocking on them would refuse
 * what nothing can fix. Only the zero-value and product-identifier guards
 * keep their original gates, which the two static methods below carry over
 * unchanged from `ShipRequest`.
 */
class CustomsReadiness
{
    /** The customs value, in US dollars, a classification may total before EEI is required (15 CFR 30.37(a)). */
    public const float ITN_THRESHOLD = 2500.00;

    /** The USPS customs form cuts a description here. */
    public const int USPS_DESCRIPTION_LIMIT = 30;

    public function __construct(
        private readonly CustomsTermsResolver $resolver,
        private readonly CustomsReferenceData $referenceData,
        private readonly DutiesTermsFilter $dutiesTermsFilter,
        private readonly ShipmentAmountConverter $amounts,
        private readonly ShipDateService $shipDates,
        private readonly PostageSourceResolver $postageSourceResolver,
    ) {}

    /**
     * The customs items a label between these addresses would declare at no
     * value.
     *
     * Only asked where a declaration is actually sent: a label that stays
     * inside one customs zone carries no form — asked of the pair of
     * addresses, since a Canadian location shipping into Canada declares
     * nothing and one shipping into Pennsylvania declares everything — and a
     * blind purchase sends none of ours, the seller building its own from its
     * own catalog, so a zero here would be refused on an array nobody reads.
     * Everywhere else, a line at `$0.00` is either refused by the carrier after
     * the box is closed or printed as an understated declaration, so the answer
     * is checked before the purchase.
     *
     * @param  list<CustomsItem>  $items
     * @return list<CustomsItem>
     */
    public static function zeroValueLines(AddressData $from, AddressData $to, array $items, bool $blindPurchase = false): array
    {
        if ($blindPurchase || $from->sharesCustomsZoneWith($to)) {
            return [];
        }

        return array_values(array_filter(
            $items,
            fn (CustomsItem $item): bool => $item->unitValue <= 0,
        ));
    }

    /**
     * The customs items an EU consumer label would declare without the
     * merchant or manufacturer product identifier.
     *
     * EU customs holds a B2C parcel from 1 November 2026 when any line lacks
     * either, and the carriers' APIs accept the label regardless, so the
     * operator would hear of it from the customer. The standard identifier (a
     * GTIN) is never required: both carriers accept its absence.
     *
     * The same two gates as {@see zeroValueLines()} come first: a blind
     * purchase sends none of our declaration, and a label inside one customs
     * zone sends none at all. An Amazon Buy Shipping offer is exempt as well,
     * though it is quoted rather than blind and does send our item values:
     * a Shipping v2 `Item` has no field for either identifier, so Amazon
     * declares them, if at all, from its own catalog, and no product record
     * of ours could change that label. The offer is what says so, as the
     * channel its adapter quoted it on: Amazon Shipping sold to another
     * channel's order is quoted on the same API and bought on the same kind of
     * connection, but is a direct rate, and is not exempted here. The rule itself covers only goods entering the
     * EU, so an EU origin is exempt too: {@see AddressData::sharesCustomsZoneWith()}
     * compares countries outside the US and would call Germany to France a
     * border, refusing every intra-EU consumer label. A consignee with a
     * company name is a business, the only signal the app has
     * (`eu-product-identifiers` PRD), and is never refused here.
     *
     * @param  list<CustomsItem>  $items
     * @return list<CustomsItem>
     */
    public static function linesMissingProductIdentifiers(AddressData $from, AddressData $to, array $items, bool $blindPurchase = false, ?AmazonChannelType $offerChannel = null): array
    {
        if (! self::declaresEuConsumerIdentifiers($from, $to, $blindPurchase, $offerChannel)) {
            return [];
        }

        return array_values(array_filter(
            $items,
            fn (CustomsItem $item): bool => $item->merchantProductId === null || $item->manufacturerProductId === null,
        ));
    }

    /**
     * Whether the label is an EU consumer label that declares our product
     * identifiers, by the gates described on
     * {@see linesMissingProductIdentifiers()}.
     */
    private static function declaresEuConsumerIdentifiers(AddressData $from, AddressData $to, bool $blindPurchase, ?AmazonChannelType $offerChannel): bool
    {
        if ($blindPurchase || $from->sharesCustomsZoneWith($to) || $offerChannel === AmazonChannelType::Amazon) {
            return false;
        }

        return ! $from->isInEuropeanUnion() && $to->isInEuropeanUnion() && blank($to->company);
    }

    /**
     * The findings for a Package's label.
     *
     * @param  ShippingOffer|null  $offer  The Offer being bought, when there is one
     * @param  RateResponse|null  $rate  The rate being bought; its carrier decides the carrier-specific warnings and whether the source sets the terms
     * @param  BlindPurchaseOffer|null  $blindOffer  The priceless offer being bought instead
     * @param  list<CustomsItem>|null  $lines  The customs lines the label declares, when the caller already holds them; in the order of the Package's items
     * @return list<CustomsFinding>
     */
    public function check(
        Package $package,
        ?ShippingOffer $offer = null,
        ?RateResponse $rate = null,
        ?BlindPurchaseOffer $blindOffer = null,
        ?AddressData $origin = null,
        ?AddressData $destination = null,
        ?array $lines = null,
    ): array {
        $package->loadMissing(['location', 'shipment.client.taxRegistrations', 'packageItems.product', 'packageItems.shipmentItem']);
        $shipment = $package->shipment;

        $origin ??= $package->location !== null
            ? AddressData::fromLocation($package->location)
            : AddressData::fromConfig();
        $destination ??= AddressData::fromShipment($shipment);
        $lines ??= $package->packageItems->map(CustomsItem::fromPackageItem(...))->values()->all();

        /** @var array<int, Product|null> $products */
        $products = $package->packageItems->values()->map(fn ($item): ?Product => $item->product)->all();

        $channel = $offer?->amazonChannelType();
        $terms = $this->resolver->resolve($shipment, $origin, $destination, $lines);

        $sourceDecided = $blindOffer !== null
            || ($rate !== null && $this->dutiesTermsFilter->isSourceDecided($rate, $offer))
            || $channel === AmazonChannelType::Amazon;

        if ($sourceDecided) {
            $terms = $terms->asSourceDecided();
        }

        $declaresNothingOfOurs = $blindOffer !== null || $channel === AmazonChannelType::Amazon;
        $shipmentLines = ! $declaresNothingOfOurs
            && $terms->applies
            && blank($shipment->export_itn)
            && strtoupper(trim($origin->country)) === 'US'
            && strtoupper(trim($destination->country)) !== 'CA'
            ? $this->shipmentExportLines($shipment, $package, $lines)
            : null;
        $isPreview = $offer === null && $rate === null && $blindOffer === null;
        $directRatesOnlyInPreview = $isPreview && $this->packageCanBuyAmazonBuyShipping($package);

        return $this->evaluate(
            $shipment,
            $lines,
            $products,
            $terms,
            $origin,
            $destination,
            blindPurchase: $blindOffer !== null,
            offerChannel: $channel,
            carrier: $rate?->carrier,
            declaresNothingOfOurs: $declaresNothingOfOurs,
            shipmentLines: $shipmentLines,
            directRatesOnlyInPreview: $directRatesOnlyInPreview,
        );
    }

    /**
     * Whether this Package can be quoted and bought through Amazon Buy
     * Shipping on its originating connection and shipping method. In the Ship
     * page preview, before a rate is chosen, Buy-Shipping-exempt blocks apply
     * to direct rates only and must not claim to block Buy Shipping.
     */
    private function packageCanBuyAmazonBuyShipping(Package $package): bool
    {
        $channel = $this->postageSourceResolver->channelSourceFor($package);

        if ($channel === null || ! $channel->isAmazon() || ! $channel->sellsPostage()) {
            return false;
        }

        $package->loadMissing('shipment.shippingMethod.postageSources');
        $method = $package->shipment?->shippingMethod;

        return $method !== null && $method->allowsSource(PostageSourceKind::Amazon);
    }

    /**
     * Run every rule over data the caller already holds.
     *
     * @param  list<CustomsItem>  $lines
     * @param  array<int, Product|null>  $products  The product behind each line, by the line's position
     * @param  string|null  $carrier  The carrier of the rate being bought, or null before one is chosen, when carrier-specific warnings are shown for every carrier they might concern
     * @param  bool  $declaresNothingOfOurs  The source builds its own declaration (blind purchase, Amazon Buy Shipping), so only the guards with their own gates apply
     * @param  list<CustomsItem>|null  $shipmentLines  Every customs line on the Shipment that could leave with this Package, for the $2,500 export filing (EEI) rule; defaults to `$lines` when omitted
     * @param  bool  $directRatesOnlyInPreview  Previewing an order that can buy Amazon Buy Shipping: Buy-Shipping-exempt blocks still apply to direct rates, so word them as direct rates only (never for `zero_value`, which Buy Shipping is not exempt from)
     * @return list<CustomsFinding>
     */
    public function evaluate(
        Shipment $shipment,
        array $lines,
        array $products,
        ResolvedCustomsTerms $terms,
        AddressData $origin,
        AddressData $destination,
        bool $blindPurchase = false,
        ?AmazonChannelType $offerChannel = null,
        ?string $carrier = null,
        bool $declaresNothingOfOurs = false,
        ?array $shipmentLines = null,
        bool $directRatesOnlyInPreview = false,
    ): array {
        $findings = [];

        // The two existing guards, first and with their original titles, so a
        // purchase refused by one of them says what it always said.
        if (($zeroValued = self::zeroValueLines($origin, $destination, $lines, $blindPurchase)) !== []) {
            $findings[] = $this->zeroValueFinding($zeroValued, $lines, $products);
        }

        if (($unidentified = self::linesMissingProductIdentifiers($origin, $destination, $lines, $blindPurchase, $offerChannel)) !== []) {
            $findings[] = $this->productIdentifierFinding($unidentified, $lines, $products, $directRatesOnlyInPreview);
        }

        if ($declaresNothingOfOurs || ! $terms->applies) {
            return $findings;
        }

        $otherFindings = [
            ...$this->exportFilingFindings($shipment, $shipmentLines ?? $lines, $origin, $destination),
            ...$this->recipientTaxIdFindings($shipment, $destination),
            ...$this->registrationFindings($terms, $destination),
        ];

        if ($directRatesOnlyInPreview) {
            $otherFindings = array_map(
                fn (CustomsFinding $finding): CustomsFinding => $finding->isBlock()
                    ? $this->asDirectRatesOnly($finding)
                    : $finding,
                $otherFindings,
            );
        }

        array_push(
            $findings,
            ...$this->termsFindings($terms, $destination, $directRatesOnlyInPreview),
            ...$this->lineFindings($lines, $products, $destination, $origin, $directRatesOnlyInPreview),
            ...$otherFindings,
            ...$this->carrierFindings($shipment, $lines, $products, $terms, $origin, $destination, $carrier),
        );

        return $findings;
    }

    /**
     * @param  list<CustomsFinding>  $findings
     * @return list<CustomsFinding>
     */
    public static function blocks(array $findings): array
    {
        return array_values(array_filter($findings, fn (CustomsFinding $finding): bool => $finding->isBlock()));
    }

    /**
     * @param  list<CustomsItem>  $zeroValued
     * @param  list<CustomsItem>  $lines
     * @param  array<int, Product|null>  $products
     */
    private function zeroValueFinding(array $zeroValued, array $lines, array $products): CustomsFinding
    {
        $names = array_map(fn (CustomsItem $item): string => $item->description, $zeroValued);

        return new CustomsFinding(
            CustomsFindingSeverity::Block,
            'zero_value',
            'Customs Value Required',
            sprintf(
                'This shipment needs a customs declaration, but %s no value: %s. '
                .'A customs form cannot declare an item at $0.00. Set the value on the shipment item, or on the packed line for an item added by scanning, then refresh rates.',
                count($names) === 1 ? 'one item has' : count($names).' items have',
                implode(', ', $names),
            ),
            $names,
        );
    }

    /**
     * @param  list<CustomsItem>  $unidentified
     * @param  list<CustomsItem>  $lines
     * @param  array<int, Product|null>  $products
     */
    private function productIdentifierFinding(array $unidentified, array $lines, array $products, bool $directRatesOnly = false): CustomsFinding
    {
        $describe = function (CustomsItem $item): string {
            $missing = array_keys(array_filter([
                'SKU' => $item->merchantProductId === null,
                'Manufacturer Part Number' => $item->manufacturerProductId === null,
            ]));

            return sprintf('%s (no %s)', $item->merchantProductId ?? $item->description, implode(' or ', $missing));
        };

        $itemsCount = count($unidentified) === 1 ? 'one item is' : count($unidentified).' items are';
        $itemsList = implode('; ', array_map($describe, $unidentified));

        $message = $directRatesOnly
            ? sprintf(
                'Direct rates only (Amazon Buy Shipping is unaffected): %s missing the product identifiers a direct-rate EU consumer label needs: %s. '
                .'Add them on the product form (SKU, and Manufacturer Part Number under Customs) to buy a direct rate, then refresh rates.',
                $itemsCount,
                $itemsList,
            )
            : sprintf(
                'EU customs will hold this parcel: %s missing the product identifiers an EU consumer shipment needs: %s. '
                .'Add them on the product form (SKU, and Manufacturer Part Number under Customs), then refresh rates.',
                $itemsCount,
                $itemsList,
            );

        return $this->withProductFix(new CustomsFinding(
            CustomsFindingSeverity::Block,
            'product_identifier_missing',
            'Product Identifier Required',
            $message,
            array_map(fn (CustomsItem $item): string => $item->merchantProductId ?? $item->description, $unidentified),
            directRatesOnly: $directRatesOnly,
        ), $unidentified, $lines, $products);
    }

    /**
     * The EU duties terms rule: an EU destination nobody chose terms for.
     *
     * @return list<CustomsFinding>
     */
    private function termsFindings(ResolvedCustomsTerms $terms, AddressData $destination, bool $directRatesOnly = false): array
    {
        if (! $terms->isUnresolved()) {
            return [];
        }

        $notice = $this->dutiesTermsFilter->unresolvedNotice(
            $terms,
            otherOffersRemain: $directRatesOnly,
            withoutLead: ! $directRatesOnly,
        );

        return [new CustomsFinding(
            CustomsFindingSeverity::Block,
            'duties_terms_unresolved',
            'Duties Terms Required',
            $notice->reason,
            fixUrl: $notice->fixUrl,
            fixLabel: $notice->fixLabel,
            directRatesOnly: $directRatesOnly,
        )];
    }

    /**
     * Country of origin and HS code, line by line.
     *
     * @param  list<CustomsItem>  $lines
     * @param  array<int, Product|null>  $products
     * @return list<CustomsFinding>
     */
    private function lineFindings(array $lines, array $products, AddressData $destination, AddressData $origin, bool $directRatesOnly = false): array
    {
        $findings = [];
        $country = strtoupper(trim($destination->country));
        $needsFullHsCode = $destination->isInEuropeanUnion() || in_array($country, ['GB', 'NO'], true);

        $noOrigin = array_filter($lines, fn (CustomsItem $line): bool => blank($line->countryOfOrigin));

        if ($noOrigin !== []) {
            $itemsCount = count($noOrigin) === 1 ? 'one item has' : count($noOrigin).' items have';
            $message = $directRatesOnly
                ? sprintf(
                    'Direct rates only (Amazon Buy Shipping is unaffected): a direct international label must declare where the goods were made, and %s no country of origin: %s. '
                    .'Add it on the product form (Customs) to buy a direct rate, then refresh rates.',
                    $itemsCount,
                    $this->describeLines($noOrigin),
                )
                : sprintf(
                    'An international label must declare where the goods were made, and %s no country of origin: %s. '
                    .'Add it on the product form (Customs), then refresh rates.',
                    $itemsCount,
                    $this->describeLines($noOrigin),
                );

            $findings[] = $this->withProductFix(new CustomsFinding(
                CustomsFindingSeverity::Block,
                'origin_missing',
                'Country of Origin Required',
                $message,
                $this->lineNames($noOrigin),
                directRatesOnly: $directRatesOnly,
            ), $noOrigin, $lines, $products);
        }

        if ($needsFullHsCode) {
            $shortHs = array_filter($lines, fn (CustomsItem $line): bool => strlen(self::hsDigits($line)) < 6);

            if ($shortHs !== []) {
                $place = match ($country) {
                    'GB' => 'the UK',
                    'NO' => 'Norway',
                    default => 'the EU',
                };
                $itemsCount = count($shortHs) === 1 ? 'one item has none' : count($shortHs).' items have none';
                $message = $directRatesOnly
                    ? sprintf(
                        'Direct rates only (Amazon Buy Shipping is unaffected): a direct label to %s needs an HS code of at least 6 digits on every line, and %s: %s. '
                        .'Add it on the product form (Customs) to buy a direct rate, then refresh rates.',
                        $place,
                        $itemsCount,
                        $this->describeLines($shortHs),
                    )
                    : sprintf(
                        'Customs in %s needs an HS code of at least 6 digits on every line, and %s: %s. '
                        .'Add it on the product form (Customs), then refresh rates.',
                        $place,
                        $itemsCount,
                        $this->describeLines($shortHs),
                    );

                $findings[] = $this->withProductFix(new CustomsFinding(
                    CustomsFindingSeverity::Block,
                    'hs_code_missing',
                    'HS Code Required',
                    $message,
                    $this->lineNames($shortHs),
                    directRatesOnly: $directRatesOnly,
                ), $shortHs, $lines, $products);
            }

            return $findings;
        }

        $noHs = array_filter($lines, fn (CustomsItem $line): bool => self::hsDigits($line) === '');

        if ($noHs !== []) {
            $findings[] = $this->withProductFix(new CustomsFinding(
                CustomsFindingSeverity::Warn,
                'hs_code_missing_warning',
                'HS Code Missing',
                sprintf(
                    'No HS code on %s: %s. The label goes through, but customs may hold or reclassify the parcel. Add it on the product form (Customs).',
                    count($noHs) === 1 ? 'one item' : count($noHs).' items',
                    $this->describeLines($noHs),
                ),
                $this->lineNames($noHs),
            ), $noHs, $lines, $products);
        }

        return $findings;
    }

    /**
     * Every customs line on the Package's Shipment, for the $2,500 export
     * filing (EEI) threshold (`international-customs-terms/14`).
     *
     * 15 CFR 30.1 defines a shipment as all merchandise from one USPPI to one
     * consignee leaving on one exporting conveyance on the same day. PolyBag
     * records neither the conveyance nor the export day, so it totals each
     * classification over everything that could still leave with this Package:
     * its own lines, every other non-void Package on the Shipment that did not
     * ship on an earlier day, and any unpacked remainder of the Shipment's own
     * items. That errs toward requiring the ITN, as the rule already does for
     * unclassified lines.
     *
     * A Package whose ship date has passed is a separate export, so a
     * replacement or a late backorder is not held for what left before it. Its
     * items still count as packed, or they would return as unpacked remainder.
     *
     * @param  list<CustomsItem>  $currentPackageLines
     * @return list<CustomsItem>
     */
    private function shipmentExportLines(Shipment $shipment, Package $package, array $currentPackageLines): array
    {
        $shipment->loadMissing([
            'packages.packageItems.product',
            'packages.packageItems.shipmentItem',
            'shipmentItems.product',
        ]);

        $exportLines = $currentPackageLines;
        $today = $this->shipDates->today($package->location_id)->toDateString();

        /** @var array<int, int> $packedByShipmentItem */
        $packedByShipmentItem = [];

        foreach ($package->packageItems as $item) {
            if ($item->shipment_item_id !== null && $item->quantity > 0) {
                $packedByShipmentItem[$item->shipment_item_id] = ($packedByShipmentItem[$item->shipment_item_id] ?? 0) + (int) $item->quantity;
            }
        }

        foreach ($shipment->packages as $otherPackage) {
            if ($otherPackage->is($package) || $otherPackage === $package || $otherPackage->status === PackageStatus::Void) {
                continue;
            }

            $shippedEarlier = $otherPackage->status === PackageStatus::Shipped
                && $otherPackage->ship_date !== null
                && $otherPackage->ship_date->toDateString() < $today;

            foreach ($otherPackage->packageItems as $item) {
                if ($item->quantity <= 0) {
                    continue;
                }

                if (! $shippedEarlier) {
                    $exportLines[] = CustomsItem::fromPackageItem($item);
                }

                if ($item->shipment_item_id !== null) {
                    $packedByShipmentItem[$item->shipment_item_id] = ($packedByShipmentItem[$item->shipment_item_id] ?? 0) + (int) $item->quantity;
                }
            }
        }

        foreach ($shipment->shipmentItems as $shipmentItem) {
            $unpacked = (int) $shipmentItem->quantity - ($packedByShipmentItem[$shipmentItem->id] ?? 0);

            if ($unpacked <= 0 || $shipmentItem->product === null) {
                continue;
            }

            $exportLines[] = CustomsItem::fromShipmentItem($shipmentItem, $unpacked);
        }

        return $exportLines;
    }

    /**
     * The export ITN rules: EEI for any classification over $2,500 or any
     * destination that always needs it, and the client's EIN once there is
     * an ITN to file under.
     *
     * 15 CFR 30.37(a) exempts commodities classified under an individual
     * Schedule B number or HTSUSA code worth $2,500 or less, summed over every
     * line with that classification across the shipment (15 CFR 30.1),
     * "regardless of the total shipment value". So lines are grouped by their
     * full HS code as stored, digits only, and the group is what is measured.
     * A shorter code that prefixes a longer one cannot be told apart from it
     * and shares its group. A line with no code could belong to any group, so
     * when one exists and the shipment is over the limit the exemption cannot
     * be shown. A missed filing is a false exemption claim, so every doubt
     * resolves toward requiring the ITN.
     *
     * @param  list<CustomsItem>  $lines
     * @return list<CustomsFinding>
     */
    private function exportFilingFindings(Shipment $shipment, array $lines, AddressData $origin, AddressData $destination): array
    {
        $findings = [];
        $country = strtoupper(trim($destination->country));
        $hasItn = filled($shipment->export_itn);

        if (! $hasItn && strtoupper(trim($origin->country)) === 'US' && $country !== 'CA') {
            $findings = [...$findings, ...$this->itnRequiredFindings($shipment, $lines, $country)];
        }

        if ($hasItn) {
            $client = $shipment->client;

            if ($client === null || blank($client->exporter_ein)) {
                $findings[] = $this->withFix(new CustomsFinding(
                    CustomsFindingSeverity::Block,
                    'exporter_ein_missing',
                    'Exporter EIN Required',
                    'This shipment has an export ITN, and the carrier wants the exporter\'s EIN with it, but '
                    .($client === null ? 'it has no client' : "{$client->name} has no EIN")
                    .'. Enter the client\'s own EIN on the client form. A client without a US EIN needs its filer to supply the ITN; PolyBag has no field for another party ID.'
                    .($client === null ? '' : $this->managerNote(ClientResource::class, $client)),
                ), $client === null ? null : fn (): ?array => $this->clientFix($client));
            }
        }

        return $findings;
    }

    /**
     * The values are in the Shipment's currency, and the limit is in US
     * dollars (`order-currency/01`), so they are converted at the Shipment's
     * pinned ECB day. A currency no stored rate converts cannot show the
     * exemption, and is held.
     *
     * @param  list<CustomsItem>  $lines
     * @return list<CustomsFinding>
     */
    private function itnRequiredFindings(Shipment $shipment, array $lines, string $country): array
    {
        $always = in_array($country, $this->referenceData->alwaysFileDestinations(), true);
        $currency = ShipmentAmountConverter::currencyOf($shipment);
        $reason = null;

        if ($always) {
            $reason = "EEI must be filed for every shipment to {$country}, whatever its value.";
        } elseif (($dollarsPerUnit = $this->amounts->convert($shipment, 1.0, 'USD', 'the export filing (EEI) threshold')) === null) {
            $reason = "This order's values are in {$currency}, and no exchange rate from {$currency} to US dollars is stored for the day it was placed, so PolyBag cannot show it is exempt from an export filing (the exemption is up to \$2,500 per classification). Enter an ITN, or correct the order's currency.";
        } else {
            $rate = $dollarsPerUnit->amount;
            $total = round(array_sum(array_map(fn (CustomsItem $line): float => $line->unitValue * $line->quantity, $lines)), 2);
            $overLimit = $this->classificationsOverLimit($lines, $rate);
            $unclassified = array_filter(
                $lines,
                fn (CustomsItem $line): bool => $line->quantity > 0 && self::hsDigits($line) === '',
            );

            if ($overLimit !== []) {
                $reason = sprintf(
                    'This order needs an export filing (EEI, which gives an ITN) because the shipment totals more than $2,500 of one classification (15 CFR 30.37(a)): %s.',
                    implode('; ', array_map(
                        fn (array $group): string => sprintf('%s totals %s', implode('/', $group['codes']), $this->inDollars($group['value'], $currency, $rate)),
                        $overLimit,
                    )),
                );
            } elseif ($unclassified !== [] && $total * $rate > self::ITN_THRESHOLD) {
                $unclassifiedNames = array_values(array_unique($this->lineNames($unclassified)));

                $reason = sprintf(
                    'The shipment\'s customs total is %s and %s no HS code, so PolyBag cannot show the order is exempt from an export filing (the exemption is up to $2,500 per classification): %s. Add HS codes to the products, or enter an ITN.',
                    $this->inDollars($total, $currency, $rate),
                    count($unclassifiedNames) === 1 ? 'one line has' : count($unclassifiedNames).' lines have',
                    implode(', ', $unclassifiedNames),
                );
            }
        }

        if ($reason === null) {
            return [];
        }

        $invalidImport = str_contains((string) $shipment->validation_message, 'Export ITN not imported')
            ? ' The order was imported with an invalid ITN, which was dropped.'
            : '';

        return [$this->withFix(new CustomsFinding(
            CustomsFindingSeverity::Block,
            'export_itn_required',
            'Export ITN Required',
            "{$reason}{$invalidImport} File EEI in AESDirect and enter the ITN on the shipment.".$this->managerNote(ShipmentResource::class, $shipment),
        ), fn (): ?array => $this->shipmentFix($shipment, 'Enter the export ITN'))];
    }

    /**
     * An amount in the order's currency, as the dollars a limit is measured
     * in: `$2,600.00`, or `MXN 3,000.00 (US$163.20)`.
     */
    private function inDollars(float $amount, string $currency, float $dollarsPerUnit): string
    {
        if ($currency === 'USD') {
            return '$'.number_format($amount, 2);
        }

        return sprintf('%s %s (US$%s)', $currency, number_format($amount, 2), number_format($amount * $dollarsPerUnit, 2));
    }

    /**
     * The groups of lines that share a classification, over the limit. Each
     * group's value is in the order's currency; `$dollarsPerUnit` measures it.
     *
     * @param  list<CustomsItem>  $lines
     * @return list<array{codes: list<string>, value: float}>
     */
    private function classificationsOverLimit(array $lines, float $dollarsPerUnit): array
    {
        $codes = [];

        foreach ($lines as $line) {
            if ($line->quantity > 0 && ($digits = self::hsDigits($line)) !== '') {
                $codes[$digits] = ($codes[$digits] ?? 0.0) + $line->unitValue * $line->quantity;
            }
        }

        $groups = [];

        // Shortest first, so a code is merged into the group of any shorter
        // code that prefixes it, and into the earlier of two groups it joins.
        uksort($codes, fn (string $a, string $b): int => [strlen($a), $a] <=> [strlen($b), $b]);

        foreach ($codes as $code => $value) {
            $code = (string) $code;
            $joined = array_values(array_filter(
                array_keys($groups),
                fn (int $key): bool => array_any($groups[$key]['codes'], fn (string $member): bool => str_starts_with($code, $member) || str_starts_with($member, $code)),
            ));

            if ($joined === []) {
                $groups[] = ['codes' => [$code], 'value' => $value];

                continue;
            }

            $target = array_shift($joined);
            $groups[$target]['codes'][] = $code;
            $groups[$target]['value'] += $value;

            foreach ($joined as $key) {
                array_push($groups[$target]['codes'], ...$groups[$key]['codes']);
                $groups[$target]['value'] += $groups[$key]['value'];
                unset($groups[$key]);
            }
        }

        return array_values(array_filter(
            array_map(fn (array $group): array => ['codes' => $group['codes'], 'value' => round($group['value'], 2)], $groups),
            fn (array $group): bool => $group['value'] * $dollarsPerUnit > self::ITN_THRESHOLD,
        ));
    }

    /**
     * @return list<CustomsFinding>
     */
    private function recipientTaxIdFindings(Shipment $shipment, AddressData $destination): array
    {
        $rule = $this->referenceData->recipientTaxIdRule($destination->country);

        if ($rule === null || ($rule['consumersOnly'] && filled($destination->company))) {
            return [];
        }

        $type = $shipment->recipient_tax_id_type;

        if (filled($shipment->recipient_tax_id) && $type !== null && in_array($type, $rule['types'], true)) {
            return [];
        }

        $wanted = implode(' or ', array_map(fn ($type): string => strtoupper($type->value), $rule['types']));
        $invalidImport = str_contains((string) $shipment->validation_message, 'Recipient tax ID not imported')
            ? ' The order was imported with an invalid recipient tax ID, which was dropped.'
            : '';
        $isBlock = $rule['severity'] === CustomsFindingSeverity::Block;

        return [$this->withFix(new CustomsFinding(
            $rule['severity'],
            'recipient_tax_id_missing',
            'Recipient Tax ID Required',
            ($isBlock
                ? "{$destination->country} customs holds a parcel without the recipient's {$wanted}."
                : "{$destination->country} customs may ask for the recipient's {$wanted}; the label goes through without it.")
            ."{$invalidImport} Enter it on the shipment.".$this->managerNote(ShipmentResource::class, $shipment),
        ), fn (): ?array => $this->shipmentFix($shipment, 'Enter the recipient tax ID'))];
    }

    /**
     * Seller registrations: the per-item blocks, DDP without a registration,
     * a registration withheld over its threshold.
     *
     * @return list<CustomsFinding>
     */
    private function registrationFindings(ResolvedCustomsTerms $terms, AddressData $destination): array
    {
        $findings = [];
        $registration = $terms->registration;

        if ($registration !== null && $terms->linesOverLimit !== []) {
            $regime = $registration->regime;
            $names = array_map(
                fn ($line): string => sprintf('%s (%s %s)', $line->description, number_format($line->convertedUnitValue, 2), $line->currency),
                $terms->linesOverLimit,
            );

            if ($regime === TaxRegistrationRegime::Voec) {
                $findings[] = new CustomsFinding(
                    CustomsFindingSeverity::Block,
                    'voec_item_over_limit',
                    'Ship This Item Separately',
                    'A parcel declared under VOEC cannot hold an item of NOK 3,000 or more (Skatteetaten). Ship this item separately, in its own Shipment: '.implode(', ', $names).'.',
                    array_map(fn ($line): string => $line->description, $terms->linesOverLimit),
                );
            } elseif ($regime === TaxRegistrationRegime::Arn) {
                $findings[] = new CustomsFinding(
                    CustomsFindingSeverity::Block,
                    'arn_item_over_limit',
                    'Item Over AUD 1,000',
                    'This parcel has an ARN to declare and an item over AUD 1,000, and no carrier can yet mark items GST-paid one by one. Ship this item separately, in its own Shipment: '.implode(', ', $names).'.',
                    array_map(fn ($line): string => $line->description, $terms->linesOverLimit),
                );
            }
        }

        if ($terms->dutiesTerms === DutiesTerms::Ddp && $terms->applicableRegistration === null) {
            $regime = collect(TaxRegistrationRegime::cases())->first(fn (TaxRegistrationRegime $case): bool => $case->covers($destination));

            if ($regime !== null) {
                $findings[] = new CustomsFinding(
                    CustomsFindingSeverity::Warn,
                    'ddp_without_registration',
                    'No Seller Registration',
                    "These duties are prepaid (DDP) with no {$regime->getLabel()} registration for {$destination->country}, so import VAT is paid on arrival and billed to the carrier account. That is right when checkout charged import taxes. If the client reports this sale on the return of its own registration, add the registration to the client or the order, or the same VAT is paid twice.",
                );
            }
        }

        if ($terms->registrationWithheld()) {
            $applicable = $terms->applicableRegistration;
            $label = $applicable?->regime->getLabel() ?? 'seller';
            $message = match (true) {
                $terms->exchangeRateMissing => "No exchange rate from {$terms->currency} to {$terms->thresholdCurrency} is stored, so the order's value could not be tested against the {$label} threshold and the registration is not sent.",
                $terms->currency === $terms->thresholdCurrency => sprintf(
                    'The order is over the %s threshold (%s %s), so the registration is not sent: customs would ignore it and charge VAT on the whole consignment.',
                    $label,
                    number_format((float) $terms->threshold),
                    $terms->thresholdCurrency,
                ),
                default => sprintf(
                    'The order is over the %s threshold (%s %s, at the ECB rate of %s), so the registration is not sent: customs would ignore it and charge VAT on the whole consignment.',
                    $label,
                    number_format((float) $terms->threshold),
                    $terms->thresholdCurrency,
                    $terms->convertedValue?->rateDate->toDateString() ?? 'the day',
                ),
            };

            $findings[] = new CustomsFinding(CustomsFindingSeverity::Warn, 'registration_not_sent', 'Registration Not Sent', $message);
        }

        if ($registration?->regime === TaxRegistrationRegime::Ioss && filled($destination->company)) {
            $findings[] = new CustomsFinding(
                CustomsFindingSeverity::Warn,
                'ioss_with_company',
                'IOSS With a Company Name',
                'The recipient address has a company name, so customs is likely to treat the parcel as business-to-business and ignore the IOSS number.',
            );
        }

        return $findings;
    }

    /**
     * Findings that concern one carrier. Before a rate is chosen they show for
     * every carrier they might concern, and one that blocks that carrier's
     * label is only a warning until that carrier's rate is the one bought.
     *
     * @param  list<CustomsItem>  $lines
     * @param  array<int, Product|null>  $products
     * @return list<CustomsFinding>
     */
    private function carrierFindings(Shipment $shipment, array $lines, array $products, ResolvedCustomsTerms $terms, AddressData $origin, AddressData $destination, ?string $carrier): array
    {
        $findings = [];
        $key = $carrier === null ? null : CarrierAlias::lookupKey($carrier);

        if ($key === null || $key === CarrierAlias::lookupKey(Carrier::USPS)) {
            if (($unsendable = $this->linesUspsCannotIdentify($origin, $destination, $lines)) !== []) {
                $findings[] = new CustomsFinding(
                    $key === null ? CustomsFindingSeverity::Warn : CustomsFindingSeverity::Block,
                    'usps_product_identifier_unusable',
                    'USPS Cannot Send Identifier',
                    sprintf(
                        'USPS takes only letters and digits in an EU product identifier, and these have none, so USPS would refuse this EU consumer label: %s. '
                        .'Give the product a SKU or Manufacturer Part Number with letters or digits, or ship with another carrier.',
                        $this->describeLines($unsendable),
                    ),
                    $this->lineNames($unsendable),
                );
            }

            $long = array_filter($lines, fn (CustomsItem $line): bool => mb_strlen($line->description) > self::USPS_DESCRIPTION_LIMIT);

            if ($long !== []) {
                // The text and what it becomes, so the packer sees what customs
                // will read, and the product it comes from.
                $cuts = array_map(
                    fn (CustomsItem $line): string => sprintf(
                        '"%s" becomes "%s"',
                        $line->description,
                        mb_substr($line->description, 0, self::USPS_DESCRIPTION_LIMIT),
                    ),
                    $long,
                );

                $findings[] = $this->withProductFix(new CustomsFinding(
                    CustomsFindingSeverity::Warn,
                    'usps_description_cut',
                    'Customs Description Will Be Shortened',
                    sprintf(
                        'USPS keeps the first %d characters of a customs description: %s. The text is the product\'s description, or its name when it has none.',
                        self::USPS_DESCRIPTION_LIMIT,
                        implode('; ', $cuts),
                    ),
                    $this->lineNames($long),
                ), $long, $lines, $products);
            }
        }

        if (($key === null || $key === CarrierAlias::lookupKey(Carrier::FEDEX))
            && $terms->dutiesTerms === DutiesTerms::Ddu
            && FedexRecipientEmail::usable($destination->email) === null) {
            $tooLong = FedexRecipientEmail::isTooLong($destination->email);
            $findings[] = new CustomsFinding(
                CustomsFindingSeverity::Warn,
                'fedex_ddu_without_email',
                $tooLong ? 'Recipient Email Too Long' : 'No Recipient Email',
                $tooLong
                    ? sprintf('FedEx takes an email address of at most %d characters and this one is longer, so it is not sent. FedEx cannot collect duties from the recipient without it, and the charges fall back to the shipper. Shorten or replace the email on the shipment before buying this DDU label from FedEx.', FedexRecipientEmail::MAX_LENGTH)
                    : 'FedEx cannot collect duties from the recipient without an email address, and the charges fall back to the shipper. Add an email to the shipment before buying this DDU label from FedEx.',
            );
        }

        return $findings;
    }

    /**
     * The EU consumer lines that have both identifiers, and so pass
     * {@see linesMissingProductIdentifiers()}, but lose one to USPS's
     * letters-and-digits rule, so the adapter would send the line with no
     * `europeanUnionProductID` block.
     *
     * @param  list<CustomsItem>  $lines
     * @return list<CustomsItem>
     */
    private function linesUspsCannotIdentify(AddressData $origin, AddressData $destination, array $lines): array
    {
        if (! self::declaresEuConsumerIdentifiers($origin, $destination, blindPurchase: false, offerChannel: null)) {
            return [];
        }

        return array_values(array_filter(
            $lines,
            fn (CustomsItem $line): bool => $line->merchantProductId !== null
                && $line->manufacturerProductId !== null
                && (UspsProductIdentifier::merchant($line->merchantProductId) === null
                    || UspsProductIdentifier::manufacturer($line->manufacturerProductId) === null),
        ));
    }

    /**
     * The HS code as digits only.
     */
    private static function hsDigits(CustomsItem $line): string
    {
        return preg_replace('/\D/', '', (string) $line->hsTariffNumber) ?? '';
    }

    /**
     * @param  iterable<CustomsItem>  $lines
     */
    private function describeLines(iterable $lines): string
    {
        return implode(', ', $this->lineNames($lines));
    }

    /**
     * @param  iterable<CustomsItem>  $lines
     * @return list<string>
     */
    private function lineNames(iterable $lines): array
    {
        $names = [];

        foreach ($lines as $line) {
            $names[] = $line->merchantProductId ?? $line->description;
        }

        return $names;
    }

    /**
     * Link the finding to the product form of the first offending line the
     * user may edit.
     *
     * @param  iterable<CustomsItem>  $offending
     * @param  list<CustomsItem>  $lines
     * @param  array<int, Product|null>  $products
     */
    private function withProductFix(CustomsFinding $finding, iterable $offending, array $lines, array $products): CustomsFinding
    {
        foreach ($offending as $line) {
            $index = array_search($line, $lines, true);
            $product = $index === false ? null : ($products[$index] ?? null);

            if ($product === null || ! $this->mayEdit(ProductResource::class, $product)) {
                continue;
            }

            return $this->withFix($finding, fn (): array => [
                ProductResource::getUrl('edit', ['record' => $product]),
                'Edit '.($product->sku ?: $product->name),
            ]);
        }

        return $finding;
    }

    /**
     * Says what PolyBag refuses, not what the order owes: an export filing or
     * a recipient's tax ID can be required whoever sells the label, and
     * PolyBag does not see what Amazon declares.
     */
    private function asDirectRatesOnly(CustomsFinding $finding): CustomsFinding
    {
        return new CustomsFinding(
            $finding->severity,
            $finding->code,
            $finding->title,
            'PolyBag blocks only direct rates for this and does not check what Amazon Buy Shipping declares. '.$finding->message,
            $finding->lines,
            $finding->fixUrl,
            $finding->fixLabel,
            directRatesOnly: true,
        );
    }

    /**
     * @param  (\Closure(): (array{0: string, 1: string}|null))|null  $fix
     */
    private function withFix(CustomsFinding $finding, ?\Closure $fix): CustomsFinding
    {
        $resolved = $fix?->__invoke();

        if ($resolved === null) {
            return $finding;
        }

        return new CustomsFinding(
            $finding->severity,
            $finding->code,
            $finding->title,
            $finding->message,
            $finding->lines,
            $resolved[0],
            $resolved[1],
            $finding->directRatesOnly,
        );
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function shipmentFix(Shipment $shipment, string $label): ?array
    {
        return $this->mayEdit(ShipmentResource::class, $shipment)
            ? [ShipmentResource::getUrl('edit', ['record' => $shipment]), $label]
            : null;
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function clientFix(Client $client): ?array
    {
        if (! $this->mayEdit(ClientResource::class, $client)) {
            return null;
        }

        // The Clients page is not in a single-client install's navigation; the
        // default client's customs settings live in Settings.
        return (bool) app(SettingsService::class)->get('multi_client_enabled', false)
            ? [ClientResource::getUrl('edit', ['record' => $client]), "Enter the EIN for {$client->name}"]
            : [Settings::getUrl(), 'Enter the EIN in Settings'];
    }

    /**
     * A sentence sending a user who cannot edit the record to someone who can,
     * so a floor user on Manual Ship, who cannot edit the Shipment it created,
     * is told who can rather than shown a link they cannot follow.
     *
     * @param  class-string  $resource
     */
    private function managerNote(string $resource, Model $record): string
    {
        return $this->mayEdit($resource, $record) ? '' : ' A manager must add it.';
    }

    /**
     * Whether the signed-in user may edit the record. With nobody signed in, as
     * in a queued batch, the answer is yes: the finding is recorded, and the
     * link is for whoever reads it.
     *
     * @param  class-string  $resource
     */
    private function mayEdit(string $resource, Model $record): bool
    {
        return auth()->guest() || $resource::canEdit($record);
    }
}
