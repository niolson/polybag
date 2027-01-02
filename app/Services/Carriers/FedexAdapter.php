<?php

namespace App\Services\Carriers;

use App\Contracts\DirectCarrierAdapter;
use App\Contracts\LimitsAddressFieldLengths;
use App\Contracts\SendsCustomsTerms;
use App\Contracts\UsesCarrierAccount;
use App\DataTransferObjects\Customs\CustomsDeclaration;
use App\DataTransferObjects\Customs\DeclaredCustomsTerms;
use App\DataTransferObjects\Customs\RecipientTaxId;
use App\DataTransferObjects\Customs\SellerTaxRegistration;
use App\DataTransferObjects\Shipping\AddressData;
use App\DataTransferObjects\Shipping\AddressFieldTooLong;
use App\DataTransferObjects\Shipping\CancelResponse;
use App\DataTransferObjects\Shipping\CustomsItem;
use App\DataTransferObjects\Shipping\PackageData;
use App\DataTransferObjects\Shipping\PackagingRequirement;
use App\DataTransferObjects\Shipping\PreparedRateRequest;
use App\DataTransferObjects\Shipping\RateRequest;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\ShipRequest;
use App\DataTransferObjects\Shipping\ShipResponse;
use App\DataTransferObjects\Tracking\TrackingEventData;
use App\DataTransferObjects\Tracking\TrackShipmentResponse;
use App\Enums\CarrierPackaging;
use App\Enums\CustomsDocumentDelivery;
use App\Enums\DutiesTerms;
use App\Enums\FedexPackageType;
use App\Enums\RecipientTaxIdType;
use App\Enums\ServiceCapability;
use App\Enums\TaxRegistrationRegime;
use App\Enums\TrackingStatus;
use App\Exceptions\Carriers\CarrierException;
use App\Exceptions\Carriers\CarrierRateFetchException;
use App\Http\Integrations\Fedex\FedexConnector;
use App\Http\Integrations\Fedex\FedexRegistrationProxyConnector;
use App\Http\Integrations\Fedex\Requests\CancelShipment as CancelShipmentRequest;
use App\Http\Integrations\Fedex\Requests\CreateShipment;
use App\Http\Integrations\Fedex\Requests\Rates;
use App\Http\Integrations\Fedex\Requests\TrackShipment;
use App\Models\Carrier;
use App\Models\CarrierAccount;
use App\Models\Location;
use App\Models\Package;
use App\Services\Carriers\Concerns\BuildsCustomerReferences;
use App\Services\Carriers\Concerns\ConsultsCarrierPolicyForOffers;
use App\Services\Carriers\Concerns\DecodesJsonResponses;
use App\Services\Carriers\Concerns\HasDefaultServiceCapabilities;
use App\Services\Carriers\Concerns\HasSaturdayDelivery;
use App\Services\Carriers\Concerns\IdentifiesCatalogServices;
use App\Services\Carriers\Concerns\ResolvesCarrierAccount;
use App\Services\Carriers\Concerns\ResolvesDeliveredAt;
use App\Services\SettingsService;
use App\Support\BillableWeight;
use App\Support\FedexRecipientEmail;
use App\Support\LabelText;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Exceptions\Request\Statuses\GatewayTimeoutException;
use Saloon\Exceptions\Request\Statuses\RequestTimeOutException;
use Saloon\Http\Response;

class FedexAdapter implements DirectCarrierAdapter, LimitsAddressFieldLengths, SendsCustomsTerms, UsesCarrierAccount
{
    use BuildsCustomerReferences;
    use ConsultsCarrierPolicyForOffers;
    use DecodesJsonResponses;
    use HasDefaultServiceCapabilities;
    use HasSaturdayDelivery;
    use IdentifiesCatalogServices;
    use ResolvesCarrierAccount;
    use ResolvesDeliveredAt;

    /** The longest street line FedEx's Ship API allows. */
    private const STREET_LINE_LENGTH = 35;

    /** The longest city FedEx's Ship API allows. */
    private const CITY_LENGTH = 35;

    /**
     * What the packer reads when FedEx never answered the label request.
     * Nothing was bought that FedEx will bill, so the remedy is a retry.
     */
    public const NO_ANSWER_MESSAGE = 'FedEx did not answer the label request. Nothing was bought — try again.';

    /**
     * The `tinType` FedEx's customs data reads as an IOSS number.
     *
     * UNCONFIRMED. FedEx's `tinType` enum has no IOSS value, its IOSS guide
     * says only "enter your IOSS number in the TIN field", and FedEx support
     * has not answered which type customs reads as IOSS. `BUSINESS_UNION` is
     * the best reading (one integrator reports it; the sandbox prints it as
     * "ex-EORI"), so it is built with it. If FedEx names another type, this
     * constant is the one line to change
     * (`international-customs-terms/07`, Comments).
     */
    public const string IOSS_TIN_TYPE = 'BUSINESS_UNION';

    /**
     * The `tinType` a seller registration regime is sent as.
     *
     * Only IOSS is the unconfirmed guess above. For the others the sandbox
     * (`international-customs-terms/02`) accepted `BUSINESS_NATIONAL` and
     * printed it as the shipper's tax ID on the invoice; FedEx has not said
     * that customs reads it as a VAT, VOEC or ARN registration.
     */
    private function tinTypeFor(TaxRegistrationRegime $regime): string
    {
        return match ($regime) {
            TaxRegistrationRegime::Ioss => self::IOSS_TIN_TYPE,
            TaxRegistrationRegime::UkVat, TaxRegistrationRegime::Voec, TaxRegistrationRegime::Arn => 'BUSINESS_NATIONAL',
        };
    }

    /**
     * The `tinType` of the client's EIN, sent beside an export ITN.
     * FEDERAL is in FedEx's enum but not in its documented options;
     * BUSINESS_NATIONAL is.
     */
    private const string EIN_TIN_TYPE = 'BUSINESS_NATIONAL';

    /**
     * The longest `tins[].number` FedEx accepts. A longer ID is left out
     * rather than cut, because a truncated tax ID is a wrong one.
     */
    private const int MAX_TIN_LENGTH = 18;

    /**
     * FedEx takes an ITN as `AES` and the filing number AES returned.
     */
    private const string ITN_PREFIX = 'AES';

    private function resolveConnector(?CarrierAccount $account): FedexConnector
    {
        return FedexConnector::getAuthenticatedConnector($account);
    }

    private function resolveAccountNumber(?CarrierAccount $account): ?string
    {
        return $account?->fedexAccountNumber();
    }

    public function serviceCapability(string $serviceCode): ServiceCapability
    {
        return match ($serviceCode) {
            'saturday_delivery' => ServiceCapability::Supported,
            'signature_required' => ServiceCapability::Supported,
            'adult_signature_required' => ServiceCapability::Supported,
            'declared_value' => ServiceCapability::Supported,
            'alcohol' => ServiceCapability::Supported,
            'lithium_battery_in_equipment' => ServiceCapability::Supported,
            // Production availability probe (2026-07-09): STANDALONE_BATTERY is
            // not offered on any FedEx service for US lanes — standalone lithium
            // is full dangerous-goods territory, which is out of scope.
            'lithium_battery_standalone' => ServiceCapability::NotImplemented,
            'lithium_battery_ground_only' => ServiceCapability::Supported,
            // FedEx does not accept cremated remains (service guide prohibition)
            'cremated_remains' => ServiceCapability::Prohibited,
            default => ServiceCapability::NotImplemented,
        };
    }

    /**
     * FedEx accepts up to $50,000 declared value for customer packaging.
     */
    public function declaredValueCap(): ?float
    {
        return 50000.0;
    }

    /**
     * FedEx ground-network service codes. The BATTERY special service +
     * batteryDetails shape is an Express (air/IATA Section II) construct —
     * the production availability API surfaces ground batteries only as a
     * DANGEROUS_GOODS subtype. Ground shipments carry no battery API fields
     * (excepted batteries need package marks, not a declaration).
     */
    private const GROUND_NETWORK_SERVICES = ['FEDEX_GROUND', 'GROUND_HOME_DELIVERY', 'SMART_POST'];

    /**
     * Sent as `standardManufacturerProductId` when a product has no GTIN. The
     * Ship API documentation for `regulatoryDetails` says "NA"; the FedEx
     * Compatible notice of 2026-09-17 says "NO", but summarizes the EU rule
     * rather than the field. `eu-product-identifiers/05` confirms it with the
     * Compatible integrator mailbox — change it here, and record who said so.
     */
    private const NO_STANDARD_PRODUCT_ID = 'NA';

    /**
     * Build the per-line-item packageSpecialServices and declaredValue fields
     * for the wired package-level special services (shared by the Rate and
     * Ship APIs, which use the same requestedPackageLineItems shape).
     *
     * @param  array<int, string>  $codes
     * @param  array<string, array<string, mixed>>  $config
     * @param  array<int, string>  $serviceCodes  FedEx service codes the request targets; battery fields are omitted when they are all ground-network
     * @return array{lineItemFields: array<string, mixed>, appliedCodes: array<int, string>}
     */
    private function buildPackageSpecialServices(array $codes, array $config, array $serviceCodes = []): array
    {
        $specialServiceTypes = [];
        $detail = [];
        $appliedCodes = [];
        $lineItemFields = [];

        if (in_array('adult_signature_required', $codes, true)) {
            $specialServiceTypes[] = 'SIGNATURE_OPTION';
            $detail['signatureOptionType'] = 'ADULT';
            $appliedCodes[] = 'adult_signature_required';
        } elseif (in_array('signature_required', $codes, true)) {
            $specialServiceTypes[] = 'SIGNATURE_OPTION';
            $detail['signatureOptionType'] = 'DIRECT';
            $appliedCodes[] = 'signature_required';
        }

        if (in_array('alcohol', $codes, true)) {
            $specialServiceTypes[] = 'ALCOHOL';
            // Direct-to-consumer is the common 3PL case; LICENSEE shipping
            // would need per-client config before it can be offered.
            $detail['alcoholDetail'] = ['alcoholRecipientType' => 'CONSUMER'];
            $appliedCodes[] = 'alcohol';
        }

        // Battery declaration is Express-only (IATA Section II); material is
        // assumed lithium-ion — the consumer-goods default, and the exact
        // combination the availability API enumerates (UN3481, PI967). Ground
        // requests carry no battery fields, and mixed rate requests omit them
        // too so a ground rate is never poisoned by an air-only construct
        // (express quotes then miss the small battery surcharge — accepted).
        $expressOnly = $serviceCodes !== []
            && array_intersect($serviceCodes, self::GROUND_NETWORK_SERVICES) === [];
        $batteryCode = in_array('lithium_battery_in_equipment', $codes, true)
            ? 'lithium_battery_in_equipment'
            : (in_array('lithium_battery_ground_only', $codes, true) ? 'lithium_battery_ground_only' : null);

        if ($batteryCode !== null && $expressOnly) {
            $specialServiceTypes[] = 'BATTERY';
            $detail['batteryDetails'] = [[
                'batteryPackingType' => 'CONTAINED_IN_EQUIPMENT',
                'batteryMaterialType' => 'LITHIUM_ION',
            ]];
            $appliedCodes[] = $batteryCode;
        }

        if ($specialServiceTypes !== []) {
            $lineItemFields['packageSpecialServices'] = [
                'specialServiceTypes' => $specialServiceTypes,
                ...$detail,
            ];
        }

        $declaredAmount = (float) ($config['declared_value']['amount'] ?? 0);

        if (in_array('declared_value', $codes, true) && $declaredAmount > 0) {
            $lineItemFields['declaredValue'] = [
                'amount' => round($declaredAmount, 2),
                'currency' => 'USD',
            ];
            $appliedCodes[] = 'declared_value';
        }

        return ['lineItemFields' => $lineItemFields, 'appliedCodes' => $appliedCodes];
    }

    /**
     * Service codes eligible for FedEx One Rate pricing.
     */
    private const ONE_RATE_ELIGIBLE_SERVICES = [
        'FIRST_OVERNIGHT',
        'PRIORITY_OVERNIGHT',
        'STANDARD_OVERNIGHT',
        'FEDEX_2_DAY_AM',
        'FEDEX_2_DAY',
        'EXPRESS_SAVER',
    ];

    /**
     * Map FedEx service codes to the day of week when Saturday delivery applies.
     * dayOfWeek values: 3=Wednesday, 4=Thursday, 5=Friday
     */
    private const SATURDAY_DELIVERY_DAY_MAP = [
        'FIRST_OVERNIGHT' => 5,      // Friday → Saturday (1-day)
        'PRIORITY_OVERNIGHT' => 5,   // Friday → Saturday (1-day)
        'STANDARD_OVERNIGHT' => 5,   // Friday → Saturday (1-day)
        'FEDEX_2_DAY_AM' => 4,       // Thursday → Saturday (2-day)
        'FEDEX_2_DAY' => 4,          // Thursday → Saturday (2-day)
        'EXPRESS_SAVER' => 3,        // Wednesday → Saturday (3-day)
    ];

    /**
     * @return array<int|string, int>
     */
    protected function saturdayDeliveryDayMap(): array
    {
        return self::SATURDAY_DELIVERY_DAY_MAP;
    }

    private const SMART_POST_SERVICE_CODE = 'SMART_POST';

    private const SMART_POST_LIGHTWEIGHT_INDICIA = 'PRESORTED_STANDARD';

    private const SMART_POST_HEAVYWEIGHT_INDICIA = 'PARCEL_SELECT';

    private const SMART_POST_LIGHTWEIGHT_ENDORSEMENT = 'ADDRESS_CORRECTION';

    public function getCarrierName(): string
    {
        return Carrier::FEDEX;
    }

    public function supportsTracking(): bool
    {
        return true;
    }

    public function getRates(RateRequest $request, array $serviceCodes): Collection
    {
        if ($this->isSandbox()) {
            return $this->sandboxRates($request, $serviceCodes);
        }

        $prepared = $this->prepareRateRequest($request, $serviceCodes);

        if (! $prepared) {
            return collect();
        }

        $account = $this->ratingAccount($request);
        $connector = $this->resolveConnector($account);
        $apiRequest = $this->buildRateApiRequest($this->adjustRequestForSaturday($request, $serviceCodes), $serviceCodes, $account);

        try {
            $response = $connector->send($apiRequest);
        } catch (RequestException $e) {
            // Saloon throws on 4xx/5xx when retries are exhausted. Pass the response
            // to parseRateResponse so the Saturday delivery retry logic can handle it.
            $response = $e->getResponse();
        }

        // Pass original $request so parseRateResponse knows Saturday was requested
        return $this->parseRateResponse($response, $request, $serviceCodes);
    }

    public function prepareRateRequest(RateRequest $request, array $serviceCodes): ?PreparedRateRequest
    {
        if (empty($request->packages)) {
            return null;
        }

        // Declining to prepare a request sends the caller back to getRates(),
        // which answers a sandbox quote without an API call.
        if ($this->isSandbox()) {
            return null;
        }

        $account = $this->ratingAccount($request);
        $connector = $this->resolveConnector($account);
        $apiRequest = $this->buildRateApiRequest($this->adjustRequestForSaturday($request, $serviceCodes), $serviceCodes, $account);
        $pendingRequest = $connector->createPendingRequest($apiRequest);

        return new PreparedRateRequest(
            pendingRequest: $pendingRequest,
            carrierName: Carrier::FEDEX,
        );
    }

    public function parseRateResponse(Response $response, RateRequest $request, array $serviceCodes): Collection
    {
        $account = $this->ratingAccount($request);

        if (! $response->successful()) {
            // If Saturday delivery was requested, retry without it
            if ($request->hasSpecialService('saturday_delivery')) {
                $errors = $response->json('errors', []);
                $isSaturdayError = collect($errors)->contains(
                    fn ($e): bool => ($e['code'] ?? '') === 'SERVICE.PACKAGECOMBINATION.INVALID'
                );

                if ($isSaturdayError) {
                    logger()->info('FedEx Saturday delivery not available for this destination, retrying without');
                    $requestWithout = $this->withoutSaturdayDelivery($request);
                    $connector = $this->resolveConnector($account);
                    $apiRequest = $this->buildRateApiRequest($requestWithout, $serviceCodes, $account);
                    $retryResponse = $connector->send($apiRequest);

                    return $this->parseRateResponse($retryResponse, $requestWithout, $serviceCodes);
                }
            }

            $errors = $response->json('errors', []);
            Log::channel('fedex-validation')->error('FedEx API Error', [
                'status' => $response->status(),
                'errors' => $errors,
                'body' => $response->json(),
            ]);

            // Said beside the rates, so a fixable cause such as a ship-from
            // location with no phone number is not just FedEx going missing.
            throw new CarrierRateFetchException(
                Carrier::FEDEX,
                reason: 'FedEx could not rate this package: '.FedexErrorMessage::from(is_array($errors) ? $errors : []),
            );
        }

        Log::channel('fedex-validation')->debug('RATE RESPONSE', [
            'status' => $response->status(),
            'body' => $response->json(),
        ]);

        $results = $this->extractRateDetails($response, $request, $serviceCodes, $account?->id);

        // Mixed Saturday: initial request was sent without Saturday, now send
        // a follow-up with Saturday for eligible services and merge results
        if ($request->hasSpecialService('saturday_delivery') && $this->classifySaturdayEligibility($serviceCodes, $request) === 'mixed') {
            try {
                $connector = $this->resolveConnector($account);
                $saturdayApiRequest = $this->buildRateApiRequest($request, $serviceCodes, $account);
                $saturdayResponse = $connector->send($saturdayApiRequest);

                if ($saturdayResponse->successful()) {
                    $saturdayRates = $this->extractRateDetails($saturdayResponse, $request, $serviceCodes, $account?->id);

                    if ($saturdayRates->isNotEmpty()) {
                        $saturdayServiceCodes = $saturdayRates->pluck('serviceCode')->unique()->all();
                        $results = $results->reject(
                            fn ($rate): bool => in_array($rate->serviceCode, $saturdayServiceCodes)
                                && empty($rate->metadata['isOneRate'])
                        );
                        $results = $results->merge($saturdayRates);
                    }
                } else {
                    Log::channel('fedex-validation')->warning('FedEx Saturday delivery rate request failed', [
                        'status' => $saturdayResponse->status(),
                        'errors' => $saturdayResponse->json('errors', []),
                    ]);
                }
            } catch (\Exception $e) {
                logger()->warning('FedEx Saturday delivery rate request error', ['error' => $e->getMessage()]);
            }
        }

        // Fetch One Rate prices if eligible and merge them in
        if ($this->isOneRateEligible($request)) {
            $oneRateResults = $this->fetchOneRateRates($request, $serviceCodes, $account);
            $results = $results->merge($oneRateResults);
        }

        return $this->withCatalogIdentity($results);
    }

    /**
     * Build the FedEx rate API request. Never sent in sandbox mode, where
     * {@see FedexSandboxRates} quotes instead.
     */
    private function buildRateApiRequest(RateRequest $request, array $serviceCodes, ?CarrierAccount $account): Rates
    {
        $package = $request->packages[0];
        $smartPostInfoDetail = $this->buildSmartPostInfoDetail($request, $serviceCodes);
        $lineItemFields = $this->buildPackageSpecialServices(
            $request->specialServiceCodes,
            $request->specialServiceConfig,
            $serviceCodes,
        )['lineItemFields'];

        $apiRequest = new Rates;

        $apiRequest->body()->set([
            'accountNumber' => [
                'value' => $this->resolveAccountNumber($account),
            ],
            'rateRequestControlParameters' => [
                'returnTransitTimes' => true,
            ],
            'requestedShipment' => [
                'shipper' => [
                    'address' => [
                        'postalCode' => $request->originPostalCode,
                        'countryCode' => $request->originCountry,
                    ],
                ],
                'recipient' => [
                    'address' => $this->buildRateDestinationAddress($request),
                ],
                'pickupType' => 'USE_SCHEDULED_PICKUP',
                'rateRequestType' => ['ACCOUNT'],
                'packagingType' => $this->packagingTypeFor($package->carrierPackaging)->value,
                ...($smartPostInfoDetail ? [
                    'serviceType' => self::SMART_POST_SERVICE_CODE,
                ] : []),
                'requestedPackageLineItems' => [
                    [
                        'weight' => [
                            'units' => 'LB',
                            'value' => $package->weight,
                        ],
                        'dimensions' => $this->buildDimensions($package),
                        ...$lineItemFields,
                    ],
                ],
                ...($smartPostInfoDetail ? [
                    'smartPostInfoDetail' => $smartPostInfoDetail,
                ] : []),
                ...($request->shipDate ? [
                    'shipDateStamp' => $request->shipDate->format('Y-m-d'),
                ] : []),
                ...($request->hasSpecialService('saturday_delivery') ? [
                    'shipmentSpecialServices' => [
                        'specialServiceTypes' => ['SATURDAY_DELIVERY'],
                    ],
                ] : []),
                ...($this->isInternational($request) ? [
                    'customsClearanceDetail' => [
                        // FedEx's Rate API accepts only SENDER here
                        // (RATE.PAYMENTTYPE.NOTALLOWED otherwise). A quote
                        // bills no one, and totalNetCharge excludes duties;
                        // the ship request is what bills them to the recipient.
                        'dutiesPayment' => [
                            'paymentType' => 'SENDER',
                        ],
                        'commodities' => [
                            [
                                'description' => 'Merchandise',
                                'quantity' => 1,
                                'quantityUnits' => 'PCS',
                                'weight' => [
                                    'units' => 'LB',
                                    'value' => $package->weight,
                                ],
                                'customsValue' => [
                                    'amount' => '1.00',
                                    'currency' => 'USD',
                                ],
                            ],
                        ],
                    ],
                ] : []),
            ],
        ]);

        Log::channel('fedex-validation')->info('RATE REQUEST', ['payload' => $apiRequest->body()->all()]);

        return $apiRequest;
    }

    /**
     * @param  array<int, string>  $serviceCodes
     * @return array<string, string>|null
     */
    private function buildSmartPostInfoDetail(RateRequest $request, array $serviceCodes): ?array
    {
        if (! in_array(self::SMART_POST_SERVICE_CODE, $serviceCodes, true)) {
            return null;
        }

        $hubId = $this->resolveFedexHubId($request->locationId);
        if (! filled($hubId)) {
            logger()->warning('FedEx SmartPost requested but no hub ID is configured for the origin location', [
                'location_id' => $request->locationId,
            ]);

            return null;
        }

        $weight = (float) ($request->packages[0]->weight ?? 0);
        if ($weight < 1.0) {
            return [
                'hubId' => $hubId,
                'indicia' => self::SMART_POST_LIGHTWEIGHT_INDICIA,
                'ancillaryEndorsement' => self::SMART_POST_LIGHTWEIGHT_ENDORSEMENT,
            ];
        }

        return [
            'hubId' => $hubId,
            'indicia' => self::SMART_POST_HEAVYWEIGHT_INDICIA,
        ];
    }

    private function resolveFedexHubId(?int $locationId): ?string
    {
        $location = $locationId
            ? Location::query()->find($locationId)
            : Location::getDefault();

        return filled($location?->fedex_hub_id) ? (string) $location->fedex_hub_id : null;
    }

    /**
     * @return array<string, string>|null
     */
    private function buildShipmentSmartPostInfoDetail(ShipRequest $request): ?array
    {
        $hubId = $this->resolveFedexHubId($request->locationId);
        if (! filled($hubId)) {
            logger()->warning('FedEx SmartPost shipment requested but no hub ID is configured for the origin location', [
                'location_id' => $request->locationId,
            ]);

            return null;
        }

        $weight = (float) $request->packageData->weight;
        if ($weight < 1.0) {
            return [
                'hubId' => $hubId,
                'indicia' => self::SMART_POST_LIGHTWEIGHT_INDICIA,
                'ancillaryEndorsement' => self::SMART_POST_LIGHTWEIGHT_ENDORSEMENT,
            ];
        }

        return [
            'hubId' => $hubId,
            'indicia' => self::SMART_POST_HEAVYWEIGHT_INDICIA,
        ];
    }

    public function createShipment(ShipRequest $request): ShipResponse
    {
        $account = $this->resolveAccount($request->locationId, $request->clientId);

        try {
            $connector = $this->resolveConnector($account);

            $packageLevelServices = $this->buildPackageSpecialServices(
                $request->specialServiceCodes,
                $request->specialServiceConfig,
                [$request->selectedRate->metadata['serviceType'] ?? $request->selectedRate->serviceCode],
            );

            $requestedShipment = [
                'shipper' => $this->buildContact($request->fromAddress),
                'recipients' => [
                    // Standing in the shipper's phone keeps FedEx from rejecting a
                    // domestic shipment outright over a missing recipient number.
                    // Not done once customs is involved: the recipient contact then
                    // feeds a customs declaration, and naming the warehouse there
                    // would misstate who receives the goods.
                    $this->buildContact(
                        $request->toAddress,
                        $request->toAddress->requiresCustomsDeclaration() ? null : $request->fromAddress->phone,
                        includeResidentialClassification: true,
                        includeEmail: true,
                    ),
                ],
                ...($request->shipDate ? [
                    'shipDateStamp' => $request->shipDate->format('Y-m-d'),
                ] : []),
                'pickupType' => 'USE_SCHEDULED_PICKUP',
                'serviceType' => $request->selectedRate->metadata['serviceType'],
                // The packaging the rate request named, so the label declares
                // what is in the packer's hand — a weight-based rate quoted for
                // a Pak ships as a Pak. Rates quoted before that key existed
                // were all quoted as the shipper's own packaging.
                'packagingType' => $request->selectedRate->metadata['packagingType'] ?? FedexPackageType::YOUR_PACKAGING->value,
                'shippingChargesPayment' => [
                    'paymentType' => 'SENDER',
                    'payor' => [
                        'responsibleParty' => [
                            'accountNumber' => [
                                'value' => $this->resolveAccountNumber($account),
                            ],
                        ],
                    ],
                ],
                'labelSpecification' => array_filter([
                    'labelFormatType' => 'COMMON2D',
                    'imageType' => $request->labelFormat === 'zpl' ? 'ZPLII' : 'PDF',
                    'labelStockType' => 'STOCK_4X6',
                    'resolution' => $request->labelFormat === 'zpl' ? ($request->labelDpi === 300 ? 300 : 200) : null,
                ], fn ($v): bool => $v !== null),
                'requestedPackageLineItems' => [
                    [
                        'weight' => [
                            'units' => 'LB',
                            'value' => $request->packageData->weight,
                        ],
                        'dimensions' => $this->buildDimensions($request->packageData),
                        ...$this->buildCustomerReferences($request),
                        ...$packageLevelServices['lineItemFields'],
                    ],
                ],
            ];

            if (($request->selectedRate->metadata['serviceType'] ?? null) === self::SMART_POST_SERVICE_CODE) {
                $smartPostInfoDetail = $this->buildShipmentSmartPostInfoDetail($request);

                if ($smartPostInfoDetail) {
                    $requestedShipment['smartPostInfoDetail'] = $smartPostInfoDetail;
                }
            }

            // Comparing the two country codes misses destinations that cross a
            // customs boundary while still reading as US — Puerto Rico and the
            // other territories come through as country US, and FedEx rejects
            // those labels with TOTALCUSTOMSVALUE.REQUIRED. Ask the addresses
            // whether they share a customs area rather than deciding it here.
            if (! $request->toAddress->sharesCustomsZoneWith($request->fromAddress)) {
                if (empty($request->customsItems)) {
                    return ShipResponse::failure(
                        'FedEx requires a customs declaration for this destination, but the package has no items to declare.'
                    );
                }

                $requestedShipment['customsClearanceDetail'] = $this->buildCustomsClearanceDetail($request, $account);

                if (($shipperTins = $this->shipperTins($request)) !== []) {
                    $requestedShipment['shipper']['tins'] = $shipperTins;
                }

                if (($recipientTin = $this->recipientTin($request)) !== null) {
                    $requestedShipment['recipients'][0]['tins'] = [$recipientTin];
                }
            }

            // Build special service types
            $specialServiceTypes = [];
            if (! empty($request->selectedRate->metadata['isOneRate'])) {
                $specialServiceTypes[] = 'FEDEX_ONE_RATE';
            }
            $saturdayRequested = $request->hasSpecialService('saturday_delivery');
            if ($saturdayRequested) {
                $specialServiceTypes[] = 'SATURDAY_DELIVERY';
            }
            if (! empty($specialServiceTypes)) {
                $requestedShipment['shipmentSpecialServices'] = [
                    'specialServiceTypes' => $specialServiceTypes,
                ];
            }

            Log::channel('fedex-validation')->debug('LABEL REQUEST', [
                'payload' => $requestedShipment,
            ]);

            $response = $this->sendCreateShipment($connector, $requestedShipment, $account);
            $responseData = $response->json();

            // If Saturday delivery was rejected, retry without it
            $saturdayApplied = $saturdayRequested;
            if ($saturdayRequested && ! $response->successful()) {
                $errors = $responseData['errors'] ?? [];
                $isSaturdayError = collect($errors)->contains(function ($e): bool {
                    $code = $e['code'] ?? '';
                    $message = strtolower($e['message'] ?? '');
                    // Check message or code for Saturday references
                    if (str_contains($message, 'saturday') || str_contains(strtolower($code), 'saturday')) {
                        return true;
                    }
                    // Errors that reference SATURDAY_DELIVERY in parameterList
                    $saturdayInParams = collect($e['parameterList'] ?? [])->contains(
                        fn ($p): bool => ($p['value'] ?? '') === 'SATURDAY_DELIVERY'
                    );
                    if ($saturdayInParams) {
                        return true;
                    }
                    // Generic special-service rejection codes when Saturday was the only service requested
                    if (in_array($code, ['SHIPMENT.SPECIALSERVICETYPE.NOTALLOWED', 'ORGORDEST.SPECIALSERVICES.NOTALLOWED'])) {
                        return true;
                    }

                    return false;
                });

                if ($isSaturdayError) {
                    Log::channel('fedex-validation')->info('FedEx Saturday delivery rejected, retrying without', [
                        'errors' => $this->scrubCustomsIds($errors, $request),
                    ]);
                    $saturdayApplied = false;
                    // Remove only SATURDAY_DELIVERY, preserve other special services (e.g. FEDEX_ONE_RATE)
                    $existingTypes = $requestedShipment['shipmentSpecialServices']['specialServiceTypes'] ?? [];
                    $remainingTypes = array_values(array_filter($existingTypes, fn ($t): bool => $t !== 'SATURDAY_DELIVERY'));
                    if (empty($remainingTypes)) {
                        unset($requestedShipment['shipmentSpecialServices']);
                    } else {
                        $requestedShipment['shipmentSpecialServices']['specialServiceTypes'] = $remainingTypes;
                    }
                    $response = $this->sendCreateShipment($connector, $requestedShipment, $account);
                    $responseData = $response->json();
                }
            }

            // Build the list of our service codes that were actually applied
            $appliedServices = $packageLevelServices['appliedCodes'];
            if ($saturdayApplied) {
                $appliedServices[] = 'saturday_delivery';
            }

            if (! $response->successful()) {
                $errors = $responseData['errors'] ?? [];
                $errorMessage = $this->scrubCustomsIds(FedexErrorMessage::from(is_array($errors) ? $errors : []), $request);
                Log::channel('fedex-validation')->error('FedEx createShipment API error', [
                    'status' => $response->status(),
                    'errors' => $this->scrubCustomsIds($errors, $request),
                    'body' => $this->scrubCustomsIds($responseData, $request),
                ]);

                return ShipResponse::failure($errorMessage);
            }

            Log::channel('fedex-validation')->debug('LABEL RESPONSE', [
                'body' => $this->scrubCustomsIds($responseData, $request),
            ]);

            $shipmentData = $responseData['output']['transactionShipments'][0] ?? null;

            if (! $shipmentData) {
                Log::channel('fedex-validation')->error('FedEx createShipment missing shipment data', [
                    'output' => $this->scrubCustomsIds($responseData['output'] ?? null, $request),
                ]);

                return ShipResponse::failure('FedEx answered, but the label could not be read. Check FedEx for a label before trying again.');
            }

            $trackingNumber = $shipmentData['masterTrackingNumber']
                ?? $shipmentData['pieceResponses'][0]['trackingNumber']
                ?? null;

            if (empty($trackingNumber)) {
                Log::channel('fedex-validation')->error('FedEx createShipment missing tracking number', [
                    'shipmentData' => $this->scrubCustomsIds($shipmentData, $request),
                ]);

                return ShipResponse::failure('FedEx answered, but the label could not be read. Check FedEx for a label before trying again.');
            }

            $labelData = $shipmentData['pieceResponses'][0]['packageDocuments'][0]['encodedLabel'] ?? null;

            if (empty($labelData)) {
                Log::channel('fedex-validation')->error('FedEx createShipment missing label data', [
                    'pieceResponses' => $this->scrubCustomsIds($shipmentData['pieceResponses'] ?? null, $request),
                ]);

                return ShipResponse::failure('FedEx answered, but the label could not be read. Check FedEx for a label before trying again.');
            }

            // A stand-in rate's price is the cost: the sandbox label charges
            // what FedEx's sandbox engine would have quoted, which the
            // stand-in cannot match (`carrier-sandbox-stand-ins/01`).
            $totalCharge = ! empty($request->selectedRate->metadata['isSandboxStub'])
                ? $request->selectedRate->price
                : $shipmentData['completedShipmentDetail']['shipmentRating']['shipmentRateDetails'][0]['totalNetCharge']
                    ?? $request->selectedRate->price;

            return ShipResponse::success(
                trackingNumber: $trackingNumber,
                cost: (float) $totalCharge,
                carrier: Carrier::FEDEX,
                service: $request->selectedRate->serviceName,
                labelData: $labelData,
                labelFormat: $request->labelFormat,
                labelDpi: $request->labelDpi,
                shipDate: $request->shipDate,
                appliedServices: $appliedServices,
                carrierAccountId: $account?->id,
            );
        } catch (FatalRequestException|RequestTimeOutException|GatewayTimeoutException $e) {
            // Deliberately a decline, unlike USPS and UPS: FedEx bills a label
            // when it is tendered, never for one that was created and never
            // printed, and the Ship API has no lookup to ask by. So a reply
            // that never arrived costs nothing, the offer is settled, and the
            // packer is told to try again — not sent to a portal to look for
            // a label that will never be billed. `postage-source-split/18`.
            Log::channel('fedex-validation')->warning('FedEx createShipment got no answer', [
                'exception' => $e::class,
                'error' => $this->scrubCustomsIds($e->getMessage(), $request),
            ]);

            return ShipResponse::failure(self::NO_ANSWER_MESSAGE);
        } catch (\Exception $e) {
            Log::channel('fedex-validation')->error('FedEx createShipment error', [
                'exception' => $e::class,
                'error' => $this->scrubCustomsIds($e->getMessage(), $request),
                'trace' => $this->scrubCustomsIds($e->getTraceAsString(), $request),
            ]);

            return ShipResponse::failure($e instanceof CarrierException
                ? $this->scrubCustomsIds($e->getMessage(), $request)
                : 'FedEx could not buy the label. Try again in a moment.');
        }
    }

    public function cancelShipment(string $trackingNumber, Package $package): CancelResponse
    {
        try {
            // The account that bought the label — see labelAccount().
            $account = $this->labelAccount($package);
            $connector = $this->resolveConnector($account);

            $apiRequest = new CancelShipmentRequest;
            $apiRequest->body()->set([
                'accountNumber' => [
                    'value' => $this->resolveAccountNumber($account),
                ],
                'trackingNumber' => $trackingNumber,
            ]);

            $response = $connector->send($apiRequest);

            if (! $response->successful()) {
                return CancelResponse::failure('FedEx did not void the label (error '.$response->status().'). Try again, or void it on the FedEx site.');
            }

            return $this->readCancelReply($response, $trackingNumber);
        } catch (RequestException $e) {
            logger()->error('FedEx cancelShipment refused', [
                'status' => $e->getResponse()->status(),
                'error' => $e->getMessage(),
                'tracking_number' => $trackingNumber,
            ]);

            return CancelResponse::failure('FedEx did not void the label (error '.$e->getResponse()->status().'). Try again, or void it on the FedEx site.');
        } catch (FatalRequestException $e) {
            logger()->error('FedEx cancelShipment unreachable', [
                'error' => $e->getMessage(),
                'tracking_number' => $trackingNumber,
            ]);

            return CancelResponse::failure('Could not reach FedEx. Try again in a moment.');
        } catch (\Exception $e) {
            logger()->error('FedEx cancelShipment error', [
                'exception' => $e::class,
                'error' => $e->getMessage(),
                'tracking_number' => $trackingNumber,
            ]);

            return CancelResponse::failure($e->getMessage());
        }
    }

    /**
     * A 2xx is not FedEx's answer: `output.cancelledShipment` is. Only `true`
     * voids the label; `false` is a refusal explained by the alerts, and any
     * other body cannot be read.
     */
    private function readCancelReply(Response $response, string $trackingNumber): CancelResponse
    {
        $body = $this->decodeJsonSafely($response);
        $cancelled = data_get($body, 'output.cancelledShipment');
        $alert = data_get($body, 'output.alerts.0.message');

        if ($cancelled === true) {
            return CancelResponse::success('FedEx voided the label.');
        }

        if ($cancelled === false) {
            return CancelResponse::failure(is_string($alert) && $alert !== ''
                ? 'FedEx did not void the label: '.$alert
                : 'FedEx did not void the label.');
        }

        Log::channel('fedex-validation')->error('FedEx cancelShipment reply could not be read', [
            'status' => $response->status(),
            'tracking_number' => $trackingNumber,
            'body' => $response->body(),
        ]);

        return CancelResponse::unreadable('FedEx');
    }

    public function trackShipment(Package $package): TrackShipmentResponse
    {
        try {
            if (config('services.oauth.broker_url')) {
                // Tracking through the broker uses no carrier account, so the
                // account that bought the label is neither needed nor checked.
                $connector = new FedexRegistrationProxyConnector;
            } else {
                // The account that bought the label — see labelAccount().
                $connector = $this->resolveConnector($this->labelAccount($package));
            }

            $trackRequest = new TrackShipment($package->tracking_number);
            $response = $connector->send($trackRequest);

            Log::channel('fedex-validation')->info('TRACK REQUEST', ['tracking_number' => $package->tracking_number]);
            Log::channel('fedex-validation')->info('TRACK RESPONSE', ['status' => $response->status(), 'body' => $response->json()]);

            if (! $response->successful()) {
                return TrackShipmentResponse::failure(
                    'FedEx could not return tracking right now. Try again in a moment.',
                    ['raw' => $response->json()],
                );
            }

            $trackResult = $response->json('output.completeTrackResults.0.trackResults.0');

            if (! is_array($trackResult)) {
                return TrackShipmentResponse::failure('FedEx returned an unexpected tracking response.', [
                    'raw' => $response->json(),
                ]);
            }

            $statusCode = (string) data_get($trackResult, 'latestStatusDetail.code', '');
            $statusLabel = data_get($trackResult, 'latestStatusDetail.description')
                ?? data_get($trackResult, 'latestStatusDetail.statusByLocale')
                ?? $statusCode;

            $events = collect(data_get($trackResult, 'scanEvents', []))
                ->filter(fn ($event): bool => is_array($event))
                ->map(fn (array $event): TrackingEventData => $this->mapTrackingEvent($event))
                ->sortByDesc(fn (TrackingEventData $event): int => $event->timestamp?->getTimestamp() ?? 0)
                ->values()
                ->all();

            $estimatedDeliveryAt = $this->parseFedexDate(data_get($trackResult, 'estimatedDeliveryTimeWindow.window.ends'))
                ?? $this->fedexDateOfType($trackResult, 'ESTIMATED_DELIVERY')
                ?? $this->parseFedexDate(data_get($trackResult, 'estimatedDeliveryTimestamp'));

            $deliveredAt = $this->resolveDeliveredAt($events, $trackResult);
            $status = $this->mapTrackingStatus($statusCode, (string) $statusLabel);

            return TrackShipmentResponse::success(
                status: $status,
                events: $events,
                estimatedDeliveryAt: $estimatedDeliveryAt,
                deliveredAt: $deliveredAt,
                statusLabel: $statusLabel,
                details: [
                    'raw' => $response->json(),
                ],
            );
        } catch (CarrierException $e) {
            // The account that bought the label is gone — see labelAccount().
            Log::channel('fedex-validation')->warning('FedEx trackShipment refused', [
                'tracking_number' => $package->tracking_number,
                'error' => $e->getMessage(),
            ]);

            return TrackShipmentResponse::failure($e->getMessage());
        } catch (RequestException $e) {
            $rawResponse = $this->decodeJsonSafely($e->getResponse());

            Log::channel('fedex-validation')->info('TRACK RESPONSE', [
                'status' => $e->getResponse()->status(),
                'body' => $rawResponse,
            ]);

            return TrackShipmentResponse::failure(
                'FedEx could not return tracking right now. Try again in a moment.',
                ['raw' => $rawResponse],
            );
        } catch (\Throwable $e) {
            Log::channel('fedex-validation')->error('FedEx trackShipment error', [
                'tracking_number' => $package->tracking_number,
                'error' => $e->getMessage(),
            ]);

            return TrackShipmentResponse::failure('Could not reach FedEx. Try again in a moment.');
        }
    }

    /**
     * FedEx's status codes, matched exactly. Delivered is terminal — a
     * delivered Package is never tracked again — so only `DL` reaches it.
     */
    private const TRACKING_STATUS_CODES = [
        'DL' => TrackingStatus::Delivered,
        'OD' => TrackingStatus::OutForDelivery,
        'RS' => TrackingStatus::Returned,
        'DE' => TrackingStatus::Exception,
        'SE' => TrackingStatus::Exception,
        'HL' => TrackingStatus::Exception,
        'HP' => TrackingStatus::Exception,
        'CA' => TrackingStatus::Exception,
        'DD' => TrackingStatus::Exception,
        'DY' => TrackingStatus::Exception,
        'PD' => TrackingStatus::Exception,
        'CD' => TrackingStatus::Exception,
        'OC' => TrackingStatus::PreTransit,
        'IN' => TrackingStatus::PreTransit,
        'PU' => TrackingStatus::InTransit,
        'PX' => TrackingStatus::InTransit,
        'IT' => TrackingStatus::InTransit,
        'IX' => TrackingStatus::InTransit,
        'AR' => TrackingStatus::InTransit,
        'AF' => TrackingStatus::InTransit,
        'DP' => TrackingStatus::InTransit,
        'FD' => TrackingStatus::InTransit,
        'OF' => TrackingStatus::InTransit,
        'LO' => TrackingStatus::InTransit,
        'AA' => TrackingStatus::InTransit,
        'AD' => TrackingStatus::InTransit,
        'EA' => TrackingStatus::InTransit,
        'ED' => TrackingStatus::InTransit,
        'EO' => TrackingStatus::InTransit,
        'PF' => TrackingStatus::InTransit,
        'PL' => TrackingStatus::InTransit,
        'PM' => TrackingStatus::InTransit,
        'SF' => TrackingStatus::InTransit,
        'TR' => TrackingStatus::InTransit,
        'CC' => TrackingStatus::InTransit,
        'CP' => TrackingStatus::InTransit,
        'CH' => TrackingStatus::InTransit,
    ];

    /**
     * Read FedEx's status code first; its description only when the code is
     * one we don't know, and then by whole phrases. The stem "DELIVER" is in
     * "On FedEx vehicle for delivery" and "Delivery exception", neither of
     * which is a delivery (`project-review/12`).
     */
    private function mapTrackingStatus(string $statusCode, string $statusLabel): TrackingStatus
    {
        $known = self::TRACKING_STATUS_CODES[strtoupper(trim($statusCode))] ?? null;

        if ($known !== null) {
            return $known;
        }

        $label = strtoupper($statusLabel);

        return match (true) {
            str_contains($label, 'FOR DELIVERY') => TrackingStatus::OutForDelivery,
            str_contains($label, 'EXCEPTION')
                || str_contains($label, 'DELAY')
                || str_contains($label, 'HOLD')
                || str_contains($label, 'READY FOR PICKUP') => TrackingStatus::Exception,
            str_contains($label, 'RETURN') => TrackingStatus::Returned,
            preg_match('/(?<!UN)DELIVERED\b/', $label) === 1 => TrackingStatus::Delivered,
            str_contains($label, 'TRANSIT') || str_contains($label, 'PICKED UP') => TrackingStatus::InTransit,
            default => TrackingStatus::PreTransit,
        };
    }

    /**
     * The `dateAndTimes` entry of one type. FedEx lists pickup, tender,
     * estimated and actual delivery in no promised order, so position means
     * nothing.
     *
     * @param  array<string, mixed>  $summary
     */
    private function fedexDateOfType(array $summary, string $type): ?CarbonImmutable
    {
        $entry = collect(data_get($summary, 'dateAndTimes', []))
            ->first(fn (mixed $entry): bool => is_array($entry) && ($entry['type'] ?? null) === $type);

        return $this->parseFedexDate($entry['dateTime'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function mapTrackingEvent(array $event): TrackingEventData
    {
        $locationParts = array_filter([
            data_get($event, 'scanLocation.city'),
            data_get($event, 'scanLocation.stateOrProvinceCode'),
            data_get($event, 'scanLocation.countryCode'),
        ]);

        return new TrackingEventData(
            timestamp: $this->parseFedexDate((string) ($event['date'] ?? '')),
            location: empty($locationParts) ? null : implode(', ', $locationParts),
            description: (string) (data_get($event, 'eventDescription') ?: data_get($event, 'exceptionDescription') ?: 'Tracking update'),
            statusCode: data_get($event, 'derivedStatusCode'),
            status: data_get($event, 'derivedStatus'),
            raw: $event,
        );
    }

    protected function isDeliveredEvent(TrackingEventData $event): bool
    {
        return $event->statusCode === 'DL';
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    protected function deliveredAtFallback(array $summary): ?CarbonImmutable
    {
        $statusCode = (string) data_get($summary, 'latestStatusDetail.code', '');

        if ($this->mapTrackingStatus($statusCode, (string) data_get($summary, 'latestStatusDetail.description', '')) !== TrackingStatus::Delivered) {
            return null;
        }

        return $this->fedexDateOfType($summary, 'ACTUAL_DELIVERY')
            ?? $this->parseFedexDate(data_get($summary, 'actualDeliveryTimestamp'));
    }

    private function parseFedexDate(?string $value): ?CarbonImmutable
    {
        if (! filled($value)) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    public function supportsMultiPackage(): bool
    {
        return true;
    }

    public function supportsCarrierManifest(): bool
    {
        return false;
    }

    public function packagingRequirementFor(RateResponse $rate): PackagingRequirement
    {
        return $this->classifyPackaging($rate->metadata);
    }

    /**
     * FedEx returns no separate document because none is requested: no ship
     * request sends `shippingDocumentSpecification` and nothing sends ETD, so
     * the commercial invoice FedEx's own `documentRequirements` lists comes
     * back as nothing at all. What does come back — pages 2–4 of the 4×6
     * label — is the air waybill pouch copies, not a declaration.
     *
     * {@see CustomsDocumentDelivery::NotRequested} rather than fused, so this
     * row reads as stale the day either mechanism lands and the invoice
     * starts arriving in `shipmentDocuments` (`shopify-shipping-carrier/23`).
     */
    public function customsDocumentDelivery(AddressData $from, AddressData $to, ?RateResponse $rate = null): CustomsDocumentDelivery
    {
        return $from->sharesCustomsZoneWith($to)
            ? CustomsDocumentDelivery::None
            : CustomsDocumentDelivery::NotRequested;
    }

    /**
     * Which packaging a FedEx rate is valid in — ADR-0005 decision 3: the
     * adapter stamps the packaging it sent. Every rate request, ordinary,
     * Saturday and One Rate, names a `packagingType`, and the ship body sends
     * the same one back, so the rate's requirement is read off that key: a
     * FedEx code is `exactly(…)` the packaging it stands for, and
     * `YOUR_PACKAGING` is the shipper's own.
     *
     * Weight-based rates are quoted in FedEx packaging too, and priced the
     * same as in the shipper's own; classifying them by the code sent rather
     * than by `isOneRate` is what keeps them for a Package in a Pak.
     *
     * @param  array<string, mixed>  $metadata
     */
    private function classifyPackaging(array $metadata): PackagingRequirement
    {
        $sent = FedexPackageType::tryFrom((string) ($metadata['packagingType'] ?? ''));

        if ($sent === null || $sent === FedexPackageType::YOUR_PACKAGING) {
            return PackagingRequirement::shipperPackaging();
        }

        $packaging = array_find(
            CarrierPackaging::cases(),
            fn (CarrierPackaging $candidate): bool => $this->packagingTypeFor($candidate) === $sent,
        );

        return $packaging === null
            ? PackagingRequirement::shipperPackaging()
            : PackagingRequirement::exactly($packaging);
    }

    /**
     * A rate's commit as the calendar day it delivers, `Y-m-d`
     * (`carrier-aware-deadlines/03`). `dayFormat` is a local date-time with no
     * offset (`2023-07-28T23:59:00`), so its date is the day. A reply with
     * only a weekday name (`FRIDAY`) is read as the next such day, as it was
     * read before rates carried a date.
     *
     * @param  array<string, mixed>  $dateDetail
     */
    private function commitDate(array $dateDetail): ?string
    {
        $dayFormat = $dateDetail['dayFormat'] ?? null;

        if (is_string($dayFormat) && preg_match('/^\d{4}-\d{2}-\d{2}/', $dayFormat) === 1) {
            return substr($dayFormat, 0, 10);
        }

        $day = $dayFormat ?? $dateDetail['dayOfWeek'] ?? null;

        try {
            return is_string($day) && $day !== '' ? CarbonImmutable::parse($day)->toDateString() : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The `packagingType` FedEx is sent for a Package's carrier packaging —
     * the one place `CarrierPackaging` meets FedEx's wire enum.
     *
     * Another carrier's packaging — a USPS flat-rate box — is `YOUR_PACKAGING`:
     * FedEx rates the parcel as customer packaging, every rate that comes back
     * is stamped `shipperPackaging()`, and the shared filter drops all of them
     * for a Package that says it is in USPS packaging. That is the right
     * outcome — FedEx cannot carry a USPS flat-rate box at a USPS flat rate —
     * and it needs no special case here.
     */
    private function packagingTypeFor(?CarrierPackaging $packaging): FedexPackageType
    {
        return match ($packaging) {
            CarrierPackaging::FedexEnvelope => FedexPackageType::FEDEX_ENVELOPE,
            CarrierPackaging::FedexPak => FedexPackageType::FEDEX_PAK,
            CarrierPackaging::FedexTube => FedexPackageType::FEDEX_TUBE,
            CarrierPackaging::FedexBox => FedexPackageType::FEDEX_BOX,
            CarrierPackaging::FedexExtraSmallBox => FedexPackageType::FEDEX_EXTRA_SMALL_BOX,
            CarrierPackaging::FedexSmallBox => FedexPackageType::FEDEX_SMALL_BOX,
            CarrierPackaging::FedexMediumBox => FedexPackageType::FEDEX_MEDIUM_BOX,
            CarrierPackaging::FedexLargeBox => FedexPackageType::FEDEX_LARGE_BOX,
            CarrierPackaging::FedexExtraLargeBox => FedexPackageType::FEDEX_EXTRA_LARGE_BOX,
            CarrierPackaging::Fedex10kgBox => FedexPackageType::FEDEX_10KG_BOX,
            CarrierPackaging::Fedex25kgBox => FedexPackageType::FEDEX_25KG_BOX,
            null,
            CarrierPackaging::UspsFlatRateEnvelope,
            CarrierPackaging::UspsLegalFlatRateEnvelope,
            CarrierPackaging::UspsPaddedFlatRateEnvelope,
            CarrierPackaging::UspsSmallFlatRateBox,
            CarrierPackaging::UspsMediumFlatRateBox,
            CarrierPackaging::UspsLargeFlatRateBox,
            CarrierPackaging::UspsExpressFlatRateEnvelope,
            CarrierPackaging::UspsExpressLegalFlatRateEnvelope,
            CarrierPackaging::UspsExpressPaddedFlatRateEnvelope,
            CarrierPackaging::UpsLetter,
            CarrierPackaging::UpsPak,
            CarrierPackaging::UpsTube,
            CarrierPackaging::UpsExpressBox,
            CarrierPackaging::UpsExpressBoxSmall,
            CarrierPackaging::UpsExpressBoxMedium,
            CarrierPackaging::UpsExpressBoxLarge => FedexPackageType::YOUR_PACKAGING,
        };
    }

    /**
     * @return array{length: int, width: int, height: int, units: string}
     */
    private function buildDimensions(PackageData $package): array
    {
        return [
            ...$package->dimensionsInWholeInches(),
            'units' => 'IN',
        ];
    }

    /**
     * Build FedEx contact/address structure from AddressData DTO.
     *
     * @return array<string, mixed>
     */
    /**
     * Extract rate details from a successful FedEx rate response.
     * Core parsing loop used by parseRateResponse and mixed Saturday handling.
     */
    private function extractRateDetails(Response $response, RateRequest $request, array $serviceCodes, ?int $carrierAccountId = null): Collection
    {
        $rateReplyDetails = $response->json('output.rateReplyDetails', []);

        if (! is_array($rateReplyDetails)) {
            Log::channel('fedex-validation')->warning('FedEx API returned invalid rateReplyDetails', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return collect();
        }

        $returnedServiceTypes = array_map(fn (array $d): mixed => $d['serviceType'] ?? 'unknown', $rateReplyDetails);
        logger()->debug('FedEx rate response filtering', [
            'returned_services' => $returnedServiceTypes,
            'requested_codes' => $serviceCodes,
        ]);

        $results = collect();

        foreach ($rateReplyDetails as $detail) {
            if (! empty($serviceCodes) && ! in_array($detail['serviceType'] ?? '', $serviceCodes)) {
                continue;
            }

            $ratedShipmentDetails = $detail['ratedShipmentDetails'][0] ?? null;

            if (! $ratedShipmentDetails) {
                continue;
            }

            $transitDays = $detail['commit']['transitDays'] ?? null;
            $transitTime = is_string($transitDays) ? $transitDays : ($transitDays['minimumTransitTime'] ?? null);
            $deliveryDate = $this->commitDate($detail['commit']['dateDetail'] ?? []);

            $metadata = [
                'serviceType' => $detail['serviceType'],
                'packagingType' => $this->packagingTypeFor($request->packages[0]->carrierPackaging)->value,
            ];

            $results->push(new RateResponse(
                carrier: Carrier::FEDEX,
                serviceCode: $detail['serviceType'],
                serviceName: $detail['serviceName'] ?? $detail['serviceType'],
                price: (float) ($ratedShipmentDetails['totalNetCharge'] ?? 0),
                deliveryDate: $deliveryDate,
                transitTime: $transitTime,
                metadata: $metadata,
                packagingRequirement: $this->classifyPackaging($metadata),
                carrierAccountId: $carrierAccountId,
                billableWeight: $this->extractBillableWeight($ratedShipmentDetails),
            ));
        }

        return $results;
    }

    /**
     * Classify Saturday delivery eligibility for the requested service codes.
     * Returns 'all', 'none', or 'mixed' based on today's day of week.
     */
    /**
     * Check if the request is eligible for FedEx One Rate pricing.
     * Requires: FedEx-branded packaging, domestic US, weight ≤ 50 lbs.
     *
     * A USPS or UPS packaging is not FedEx-branded: it maps to
     * `YOUR_PACKAGING`, and One Rate is not asked for.
     */
    private function isOneRateEligible(RateRequest $request): bool
    {
        $package = $request->packages[0] ?? null;

        if (! $package) {
            return false;
        }

        if ($this->packagingTypeFor($package->carrierPackaging) === FedexPackageType::YOUR_PACKAGING) {
            return false;
        }

        if ($request->destinationCountry !== 'US' || $request->originCountry !== 'US') {
            return false;
        }

        if ($package->weight > 50) {
            return false;
        }

        return true;
    }

    /**
     * Fetch One Rate rates from FedEx API.
     * Returns empty collection on failure (non-fatal).
     */
    private function fetchOneRateRates(RateRequest $request, array $serviceCodes, ?CarrierAccount $account): Collection
    {
        try {
            $connector = $this->resolveConnector($account);
            $apiRequest = $this->buildOneRateApiRequest($request, $account);
            $response = $connector->send($apiRequest);

            if (! $response->successful()) {
                Log::channel('fedex-validation')->warning('FedEx One Rate request failed', [
                    'status' => $response->status(),
                    'errors' => $response->json('errors', []),
                ]);

                return collect();
            }

            Log::channel('fedex-validation')->debug('RATE RESPONSE (One Rate)', [
                'status' => $response->status(),
                'body' => $response->json(),
            ]);

            return $this->parseOneRateResponse($response, $request, $serviceCodes, $account?->id);
        } catch (\Exception $e) {
            logger()->warning('FedEx One Rate request error', ['error' => $e->getMessage()]);

            return collect();
        }
    }

    /**
     * Build the FedEx One Rate API request.
     */
    private function buildOneRateApiRequest(RateRequest $request, ?CarrierAccount $account): Rates
    {
        $package = $request->packages[0];

        $apiRequest = new Rates;
        $apiRequest->body()->set([
            'accountNumber' => [
                'value' => $this->resolveAccountNumber($account),
            ],
            'rateRequestControlParameters' => [
                'returnTransitTimes' => true,
            ],
            'requestedShipment' => [
                'shipper' => [
                    'address' => [
                        'postalCode' => $request->originPostalCode,
                        'countryCode' => $request->originCountry,
                    ],
                ],
                'recipient' => [
                    'address' => $this->buildRateDestinationAddress($request),
                ],
                'pickupType' => 'USE_SCHEDULED_PICKUP',
                'rateRequestType' => ['ACCOUNT'],
                ...($request->shipDate ? [
                    'shipDateStamp' => $request->shipDate->format('Y-m-d'),
                ] : []),
                'packagingType' => $this->packagingTypeFor($package->carrierPackaging)->value,
                'requestedPackageLineItems' => [
                    [
                        'weight' => [
                            'units' => 'LB',
                            'value' => $package->weight,
                        ],
                        'dimensions' => $this->buildDimensions($package),
                    ],
                ],
                'shipmentSpecialServices' => [
                    'specialServiceTypes' => array_filter([
                        'FEDEX_ONE_RATE',
                        $request->hasSpecialService('saturday_delivery') ? 'SATURDAY_DELIVERY' : null,
                    ]),
                ],
            ],
        ]);

        Log::channel('fedex-validation')->debug('RATE REQUEST (One Rate)', [
            'payload' => $apiRequest->body()->all(),
        ]);

        return $apiRequest;
    }

    /**
     * Parse One Rate response, appending " (One Rate)" to service names.
     */
    private function parseOneRateResponse(Response $response, RateRequest $request, array $serviceCodes, ?int $carrierAccountId = null): Collection
    {
        $rateReplyDetails = $response->json('output.rateReplyDetails', []);

        if (! is_array($rateReplyDetails)) {
            return collect();
        }

        $package = $request->packages[0];
        $results = collect();

        foreach ($rateReplyDetails as $detail) {
            $serviceType = $detail['serviceType'] ?? '';

            if (! empty($serviceCodes) && ! in_array($serviceType, $serviceCodes)) {
                continue;
            }

            // Only include One Rate eligible services
            if (! in_array($serviceType, self::ONE_RATE_ELIGIBLE_SERVICES)) {
                continue;
            }

            $ratedShipmentDetails = $detail['ratedShipmentDetails'][0] ?? null;

            if (! $ratedShipmentDetails) {
                continue;
            }

            $transitDays = $detail['commit']['transitDays'] ?? null;
            $transitTime = is_string($transitDays) ? $transitDays : ($transitDays['minimumTransitTime'] ?? null);
            $deliveryDate = $this->commitDate($detail['commit']['dateDetail'] ?? []);

            $serviceName = ($detail['serviceName'] ?? $serviceType).' (One Rate)';

            $metadata = [
                'serviceType' => $serviceType,
                'isOneRate' => true,
                'packagingType' => $this->packagingTypeFor($package->carrierPackaging)->value,
            ];

            $results->push(new RateResponse(
                carrier: Carrier::FEDEX,
                serviceCode: $serviceType,
                serviceName: $serviceName,
                price: (float) ($ratedShipmentDetails['totalNetCharge'] ?? 0),
                deliveryDate: $deliveryDate,
                transitTime: $transitTime,
                metadata: $metadata,
                packagingRequirement: $this->classifyPackaging($metadata),
                carrierAccountId: $carrierAccountId,
                billableWeight: $this->extractBillableWeight($ratedShipmentDetails),
            ));
        }

        return $results;
    }

    /**
     * Extract FedEx's billed weight in pounds from a ratedShipmentDetails entry.
     *
     * Live probes (2026-12-14, `billable-weight/01`) showed FedEx Express puts
     * whole pounds in `shipmentRateDetail.totalBillingWeight`, while Ground /
     * Home Delivery puts tenth-pound values there (`16.6`) and the whole-pound
     * rate-table bracket (`17`) in `shipmentRateDetail.totalRateScaleWeight`.
     * Preferring `totalRateScaleWeight` gives consistent whole-pound billed
     * weight across all FedEx services, and null on One Rate (`dimDivisor: 0`).
     *
     * @param  array<string, mixed>  $ratedShipmentDetails
     */
    private function extractBillableWeight(array $ratedShipmentDetails): ?float
    {
        $detail = $ratedShipmentDetails['shipmentRateDetail'] ?? null;

        if (! is_array($detail)) {
            return null;
        }

        foreach (['totalRateScaleWeight', 'totalBillingWeight'] as $key) {
            $weight = $detail[$key] ?? null;

            if (! is_array($weight)) {
                continue;
            }

            $pounds = BillableWeight::toPounds($weight['value'] ?? null, $weight['units'] ?? null);

            if ($pounds !== null) {
                return $pounds;
            }
        }

        return null;
    }

    private function sendCreateShipment(FedexConnector $connector, array $requestedShipment, ?CarrierAccount $account): Response
    {
        $apiRequest = new CreateShipment;
        $apiRequest->body()->set([
            'labelResponseOptions' => 'LABEL',
            'accountNumber' => [
                'value' => $this->resolveAccountNumber($account),
            ],
            'requestedShipment' => $requestedShipment,
        ]);

        try {
            return $connector->send($apiRequest);
        } catch (RequestException $e) {
            return $e->getResponse();
        }
    }

    private function buildContact(
        AddressData $address,
        ?string $fallbackPhone = null,
        bool $includeResidentialClassification = false,
        bool $includeEmail = false,
    ): array {
        return [
            'contact' => array_filter([
                'personName' => $this->labelText(trim($address->firstName.' '.$address->lastName), 'personName'),
                'companyName' => $this->labelText($address->company, 'companyName'),
                'phoneNumber' => $address->phone ?? $fallbackPhone,
                'phoneExtension' => $address->phoneExtension,
                'emailAddress' => $includeEmail ? $this->recipientEmail($address) : null,
            ]),
            'address' => [
                'streetLines' => $this->buildStreetLines($address->streetAddress, $address->streetAddress2),
                'city' => $this->labelText($address->city, 'city'),
                ...$this->stateOrProvinceCode($address->country, $address->stateOrProvince),
                'postalCode' => $address->postalCode,
                'countryCode' => $address->country,
                ...($includeResidentialClassification ? ['residential' => $address->isResidential()] : []),
            ],
        ];
    }

    /**
     * FedEx fails the whole request on a state it does not recognize, so
     * send one only when {@see FedexSubdivision} has a FedEx code for it.
     *
     * @return array{stateOrProvinceCode?: string}
     */
    private function stateOrProvinceCode(?string $country, ?string $subdivision): array
    {
        $code = FedexSubdivision::code($country, $subdivision);

        return $code !== null ? ['stateOrProvinceCode' => $code] : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildRateDestinationAddress(RateRequest $request): array
    {
        $streetLines = $this->buildStreetLines(
            $request->destinationStreetAddress,
            $request->destinationStreetAddress2,
        );

        return array_filter([
            'streetLines' => $streetLines === [] ? null : $streetLines,
            'city' => $this->labelText($request->destinationCity, 'city'),
            ...$this->stateOrProvinceCode($request->destinationCountry, $request->destinationStateOrProvince),
            'postalCode' => $request->destinationPostalCode,
            'countryCode' => $request->destinationCountry,
            'residential' => $request->residential,
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * Sent as written, never cut: an address over FedEx's limits is refused
     * before it is rated or bought ({@see AddressFieldTooLong()}).
     *
     * @return list<string>
     */
    private function buildStreetLines(?string $streetAddress, ?string $streetAddress2): array
    {
        return array_values(array_filter(array_map(
            fn (?string $line): ?string => filled($line) ? $this->labelText($line, 'streetLines') : null,
            [$streetAddress, $streetAddress2],
        )));
    }

    /**
     * FedEx's Ship API caps each street line and the city at 35 characters.
     * It accepts a third street line, but a sandbox label could not show it
     * printed, so PolyBag sends two (`release-polish/44`).
     */
    public function addressFieldTooLong(AddressData $from, AddressData $to): ?AddressFieldTooLong
    {
        return AddressFieldTooLong::first('FedEx', $from, true, self::STREET_LINE_LENGTH, self::CITY_LENGTH)
            ?? AddressFieldTooLong::first('FedEx', $to, false, self::STREET_LINE_LENGTH, self::CITY_LENGTH);
    }

    /**
     * Free text as FedEx should print it: transliterated to ASCII, digits
     * included, so a house number written `۲۷` is sent as `27`.
     *
     * FedEx prints a character outside its label code page as `?` on both the
     * label and the waybill copy, and drops it from the 2D barcode
     * (`label-address-characters/01`). Text with no ASCII form at all — a name
     * written wholly in CJK — is sent as entered rather than blank, so FedEx
     * refuses it with a named error instead of printing a nameless label.
     *
     * @return ($text is null ? null : string)
     */
    private function labelText(?string $text, string $field): ?string
    {
        if (blank($text)) {
            return $text;
        }

        $ascii = LabelText::ascii($text);

        if (blank($ascii)) {
            Log::channel('fedex-validation')->warning('FedEx label text has no ASCII form; sending it as entered', [
                'field' => $field,
            ]);

            return $text;
        }

        return $ascii;
    }

    /**
     * FedEx prints CUSTOMER_REFERENCE values on the label prefixed with "REF:".
     * Values are capped at 40 characters, and the label has room for three.
     *
     * @return array<string, mixed>
     */
    private function buildCustomerReferences(ShipRequest $request): array
    {
        $references = $this->labelReferences($request, maxLength: 40, maxCount: 3);

        if ($references === []) {
            return [];
        }

        return [
            'customerReferences' => array_map(fn (string $reference): array => [
                'customerReferenceType' => 'CUSTOMER_REFERENCE',
                'value' => $reference,
            ], $references),
        ];
    }

    /**
     * Build customs clearance detail for international shipments.
     *
     * Duties and import charges are billed to the recipient (DDU), and the
     * commercial invoice says so, until customs terms are resolved per
     * Shipment (ADR-0008). Transportation stays billed to the sender's
     * account through `shippingChargesPayment`.
     *
     * @return array<string, mixed>
     */
    private function buildCustomsClearanceDetail(ShipRequest $request, ?CarrierAccount $account): array
    {
        $commodities = [];
        $declaresEuProductIdentifiers = $request->toAddress->isInEuropeanUnion();
        $declaration = $this->customsDeclaration($request);
        $currency = FedexCurrency::codeFor($declaration->currency);

        foreach ($declaration->items as $item) {
            $totalValue = round($item->unitValue * $item->quantity, 2);

            $commodity = [
                'name' => mb_substr($this->labelText($item->description, 'commodityName'), 0, 35),
                'description' => mb_substr($this->labelText($item->description, 'commodityDescription'), 0, 450),
                'countryOfManufacture' => $item->countryOfOrigin ?? 'US',
                'quantity' => (string) $item->quantity,
                'quantityUnits' => 'PCS',
                'numberOfPieces' => (string) $item->quantity,
                'unitPrice' => [
                    'amount' => (string) $item->unitValue,
                    'currency' => $currency,
                ],
                'customsValue' => [
                    'amount' => (string) $totalValue,
                    'currency' => $currency,
                ],
                'weight' => [
                    'units' => 'LB',
                    'value' => (string) round($item->weight * $item->quantity, 2),
                ],
            ];

            // Add HS tariff number if available
            if ($item->hsTariffNumber) {
                $commodity['harmonizedCode'] = $item->hsTariffNumber;
            }

            if ($declaresEuProductIdentifiers && ($regulatoryDetail = $this->euProductIdentifierDetail($item)) !== null) {
                $commodity['regulatoryDetails'] = [$regulatoryDetail];
            }

            $commodities[] = $commodity;
        }

        $terms = $this->declaredDutiesTerms($request);

        return [
            'commercialInvoice' => [
                'shipmentPurpose' => 'SOLD',
                // FedEx prints "Terms DDP" only with both this and a SENDER
                // dutiesPayment that names a payor account.
                'termsOfSale' => strtoupper($terms->value),
            ],
            'dutiesPayment' => $this->buildDutiesPayment($terms, $account),
            ...$this->buildExportDetail($request),
            'commodities' => $commodities,
        ];
    }

    /**
     * Who is billed for duties. DDP bills the shipping account, so the
     * payor is named; DDU bills the recipient, which FedEx can only collect
     * from when the recipient contact carries an email address
     * ({@see self::recipientEmail()}).
     *
     * @return array<string, mixed>
     */
    private function buildDutiesPayment(DutiesTerms $terms, ?CarrierAccount $account): array
    {
        if ($terms === DutiesTerms::Ddu) {
            return ['paymentType' => 'RECIPIENT'];
        }

        return [
            'paymentType' => 'SENDER',
            'payor' => ['responsibleParty' => ['accountNumber' => ['value' => $this->resolveAccountNumber($account)]]],
        ];
    }

    /**
     * The term a customs label carries: the one resolved for the Shipment, and
     * DDU when none was (FedEx bills the recipient by default, and a request
     * built without terms has always declared that).
     */
    private function declaredDutiesTerms(ShipRequest $request): DutiesTerms
    {
        return $request->customsTerms->dutiesTerms ?? DutiesTerms::Ddu;
    }

    /**
     * Whether the request carries a customs declaration: it crosses a customs
     * zone and has lines to declare. Without lines `createShipment()` refuses
     * before anything is sent.
     */
    private function sendsCustomsDeclaration(ShipRequest $request): bool
    {
        return ! $request->toAddress->sharesCustomsZoneWith($request->fromAddress) && $request->customsItems !== [];
    }

    /**
     * The ITN as FedEx reads it, sent only when the Shipment has one. An
     * exemption is never sent: when the field is left out FedEx prints
     * `NO EEI 30.37(a)` (or `30.36` to Canada) itself, and refuses a parcel
     * over $2,500 with no ITN (`international-customs-terms/02`).
     */
    private function exportComplianceStatement(ShipRequest $request): ?string
    {
        if (! $this->sendsCustomsDeclaration($request) || blank($request->exportItn)) {
            return null;
        }

        $itn = strtoupper((string) $request->exportItn);

        return str_starts_with($itn, self::ITN_PREFIX) ? $itn : self::ITN_PREFIX.$itn;
    }

    /**
     * @return array{exportDetail?: array{exportComplianceStatement: string}}
     */
    private function buildExportDetail(ShipRequest $request): array
    {
        $statement = $this->exportComplianceStatement($request);

        return $statement === null ? [] : ['exportDetail' => ['exportComplianceStatement' => $statement]];
    }

    /**
     * The shipper's tax IDs, the seller registration first and the EIN after:
     * FedEx prints only the first in the invoice's tax ID field. The EIN goes
     * only with an ITN, never for an exemption
     * (`international-customs-terms/11`).
     *
     * @return list<array{number: string, tinType: string}>
     */
    private function shipperTins(ShipRequest $request): array
    {
        $tins = [];

        if (($registration = $this->sentRegistration($request)) !== null) {
            $tins[] = [
                'number' => $registration->number,
                'tinType' => $this->tinTypeFor($registration->regime),
            ];
        }

        if ($this->exportComplianceStatement($request) !== null && $this->fitsTin($request->exporterEin)) {
            $tins[] = ['number' => (string) $request->exporterEin, 'tinType' => self::EIN_TIN_TYPE];
        }

        return $tins;
    }

    /**
     * The registration this request sends as a shipper TIN: the declared one,
     * when the number fits a TIN. {@see self::tinTypeFor()} is where a regime
     * FedEx has no type for would be left out.
     */
    private function sentRegistration(ShipRequest $request): ?SellerTaxRegistration
    {
        $registration = $request->customsTerms?->registration;

        if (! $this->sendsCustomsDeclaration($request) || $registration === null || ! $this->fitsTin($registration->number)) {
            return null;
        }

        return $registration;
    }

    private function fitsTin(?string $number): bool
    {
        return filled($number) && mb_strlen((string) $number) <= self::MAX_TIN_LENGTH;
    }

    /**
     * The recipient's own tax ID as FedEx prints it on the invoice, which is
     * also the field FedEx's Brazil advisory asks automation to fill. A CPF
     * and a PCCC are personal; a CNPJ and a VAT number are a business's by
     * definition; any other ID follows whether the consignee has a company
     * name.
     *
     * @return array{number: string, tinType: string}|null
     */
    private function recipientTin(ShipRequest $request): ?array
    {
        $taxId = $request->recipientTaxId;

        if (! $taxId instanceof RecipientTaxId || ! $this->sendsCustomsDeclaration($request) || ! $this->fitsTin($taxId->number)) {
            return null;
        }

        $isCompany = match ($taxId->type) {
            RecipientTaxIdType::Cpf, RecipientTaxIdType::Pccc => false,
            RecipientTaxIdType::Cnpj, RecipientTaxIdType::Vat => true,
            RecipientTaxIdType::Other => filled($request->toAddress->company),
        };

        return ['number' => $taxId->number, 'tinType' => $isCompany ? 'BUSINESS_NATIONAL' : 'PERSONAL_NATIONAL'];
    }

    /**
     * The recipient's email, sent whenever the Shipment has one that FedEx
     * will take. Without it FedEx cannot contact the recipient to collect
     * duties, and "charges fall back to the shipper" (Ship API guide).
     */
    private function recipientEmail(AddressData $address): ?string
    {
        return FedexRecipientEmail::usable($address->email);
    }

    /**
     * What `createShipment()` puts on the wire, answered with the predicates
     * that build the body: the term is declared with the customs declaration,
     * and each registration, tax ID or ITN only when its TIN or statement is
     * actually sent.
     */
    public function declaredCustomsTerms(ShipRequest $request): DeclaredCustomsTerms
    {
        if (! $this->sendsCustomsDeclaration($request)) {
            return DeclaredCustomsTerms::none();
        }

        return new DeclaredCustomsTerms(
            dutiesTerms: $this->declaredDutiesTerms($request),
            registration: $this->sentRegistration($request),
            recipientTaxIdType: $this->recipientTin($request) !== null ? $request->recipientTaxId?->type : null,
            exportItn: $this->exportComplianceStatement($request) !== null ? $request->exportItn : null,
            values: $this->customsDeclaration($request),
        );
    }

    /**
     * The commodities in the order's currency where FedEx has a code for it,
     * else in US dollars (`order-currency/02`).
     */
    private function customsDeclaration(ShipRequest $request): CustomsDeclaration
    {
        return $request->customsDeclaration(FedexCurrency::supported());
    }

    /**
     * Take the recipient's tax ID and the client's EIN out of text bound for a
     * log or a screen. Never applied to a value that is returned or stored as
     * data (tracking numbers, documents): only to log lines and failure
     * messages. FedEx can echo a rejected number back in its message, and a
     * key-based redaction cannot see it there. Whole tokens only, so a
     * nine-digit EIN does not garble a longer identifier.
     *
     * @template T of string|array<array-key, mixed>|null
     *
     * @param  T  $value
     * @return T
     */
    private function scrubCustomsIds(string|array|null $value, ShipRequest $request): string|array|null
    {
        $secrets = array_values(array_filter(
            [$request->recipientTaxId?->number, $request->exporterEin],
            fn (?string $secret): bool => filled($secret),
        ));

        if ($secrets === [] || $value === null) {
            return $value;
        }

        $pattern = '/(?<![A-Za-z0-9])(?:'.implode('|', array_map(fn (string $secret): string => preg_quote($secret, '/'), $secrets)).')(?![A-Za-z0-9])/';

        if (is_string($value)) {
            return preg_replace($pattern, '[REDACTED]', $value) ?? $value;
        }

        array_walk_recursive($value, function (mixed &$leaf) use ($pattern): void {
            if (is_string($leaf)) {
                $leaf = preg_replace($pattern, '[REDACTED]', $leaf) ?? $leaf;
            }
        });

        return $value;
    }

    /**
     * The `EU_DE_MINIMIS` entry carrying a commodity's EU product identifiers,
     * or null when it lacks the merchant or manufacturer identifier.
     *
     * Both are mandatory members of `details`, so a partial entry is an
     * invalid body rather than a partial declaration: such a commodity is sent
     * as it was before the rule. Whether that may be bought at all is decided
     * before the adapter is reached (`eu-product-identifiers/04`).
     *
     * @return array{regulationCode: string, productId: string, productIdType: string, details: array{merchantProductId: string, nonStandardManufacturerProductId: string, standardManufacturerProductId: string}}|null
     */
    private function euProductIdentifierDetail(CustomsItem $item): ?array
    {
        if ($item->merchantProductId === null || $item->manufacturerProductId === null) {
            return null;
        }

        return [
            'regulationCode' => 'EU_DE_MINIMIS',
            'productId' => $item->merchantProductId,
            'productIdType' => 'SKU',
            'details' => [
                'merchantProductId' => $item->merchantProductId,
                'nonStandardManufacturerProductId' => $item->manufacturerProductId,
                'standardManufacturerProductId' => $item->standardProductId ?? self::NO_STANDARD_PRODUCT_ID,
            ],
        ];
    }

    /**
     * Check if we're using the FedEx sandbox environment.
     */
    private function isSandbox(): bool
    {
        return app(SettingsService::class)->isSandboxMode();
    }

    /**
     * Sandbox mode's rates, quoted by {@see FedexSandboxRates} without asking
     * FedEx, in the packaging the request names.
     *
     * @param  array<int, string>  $serviceCodes
     * @return Collection<int, RateResponse>
     */
    private function sandboxRates(RateRequest $request, array $serviceCodes): Collection
    {
        $packagingType = $this->packagingTypeFor($request->packages[0]->carrierPackaging ?? null);

        return $this->withCatalogIdentity(app(FedexSandboxRates::class)->ratesFor(
            $request,
            $serviceCodes,
            international: $this->isInternational($request),
            packagingType: $packagingType,
            packagingRequirement: $this->classifyPackaging(['packagingType' => $packagingType->value]),
            carrierAccountId: $this->ratingAccount($request)?->id,
        ));
    }

    /**
     * Check if the request is for an international destination.
     */
    private function isInternational(RateRequest $request): bool
    {
        return $request->originCountry !== $request->destinationCountry;
    }
}
