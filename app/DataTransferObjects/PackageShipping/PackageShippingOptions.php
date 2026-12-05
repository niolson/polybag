<?php

namespace App\DataTransferObjects\PackageShipping;

readonly class PackageShippingOptions
{
    /**
     * @param  array<int, array<string, mixed>>  $rateOptions
     * @param  array<int, string>  $rateOptionLabels
     * @param  array<int, string>  $rateOptionDescriptions
     * @param  array<int, array{carrier: string, reason: string}>  $exclusions
     * @param  array<int, array<string, mixed>>  $blindPurchaseOffers  Priceless offers, kept out of `$rateOptions` so nothing can rank them against a quote (ADR-0003 decision 6)
     * @param  list<array{carrier: string|null, reason: string, fixUrl: string|null, fixLabel: string|null}>  $droppedRates  Why quoted rates were dropped for the Shipment's customs terms, one per carrier and reason (ADR-0008 decision 4)
     * @param  bool  $allRatesDroppedForCustomsTerms  Rates were quoted and the customs terms dropped every one, rather than no source answering
     * @param  list<string>  $unratedSources  Sellers asked that returned no rate, so the page can say so
     * @param  string|null  $selectedBlindOfferId  The blind purchase automation would buy, pre-selected. The packer must still confirm it (ADR-0003 decision 6)
     * @param  array{title: string, message: string}|null  $automationDecline  Why automation would buy nothing, shown above the rates; nothing is highlighted then
     * @param  list<array{ruleId: int, ruleName: string, group?: string, action: string, outcome: string, conditionLabel: ?string, summary: string, sentence: ?string}>  $ruleTrace  What each shipping rule in scope did, for the page's panel
     * @param  array{count: int, quotedCount: int, blindCount: int, ruleNames: list<string>}|null  $hiddenOffers  Summary of offers hidden by hard Block (Everyone) rules
     * @param  list<array{code: string, name: string, mode: string, ruleId: ?int, ruleName: ?string}>  $specialServices  Special services requested for this package with rule attribution
     */
    public function __construct(
        public array $rateOptions,
        public array $rateOptionLabels,
        public array $rateOptionDescriptions,
        public ?string $deliverByDate,
        public bool $allRatesLate,
        public array $exclusions = [],
        public ?int $selectedRateIndex = null,
        public ?string $blockingError = null,
        public array $blindPurchaseOffers = [],
        public array $droppedRates = [],
        public bool $allRatesDroppedForCustomsTerms = false,
        public array $unratedSources = [],
        public ?string $selectedBlindOfferId = null,
        public ?array $automationDecline = null,
        public array $ruleTrace = [],
        public ?array $hiddenOffers = null,
        public array $specialServices = [],
    ) {}

    public static function blocked(string $message): self
    {
        return new self(
            rateOptions: [],
            rateOptionLabels: [],
            rateOptionDescriptions: [],
            deliverByDate: null,
            allRatesLate: false,
            blockingError: $message,
        );
    }
}
