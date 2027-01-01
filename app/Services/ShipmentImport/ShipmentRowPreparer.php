<?php

namespace App\Services\ShipmentImport;

use App\Enums\DutiesTerms;
use App\Enums\RecipientTaxIdType;
use App\Enums\ShipmentStatus;
use App\Enums\TaxRegistrationRegime;
use App\Models\Client;
use App\Models\DataSource;
use App\Models\Location;
use App\Models\Shipment;
use App\Services\AddressReferenceService;
use App\Services\PhoneParserService;
use App\Support\ExportItn;
use BackedEnum;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Throwable;

class ShipmentRowPreparer
{
    public function __construct(
        private readonly AddressReferenceService $addressReference,
        private readonly ImportReferenceResolver $references,
    ) {}

    public function prepare(array $data, DataSource $importSource, ?Client $clientOverride = null): PreparedShipmentRow
    {
        $data = $this->addressReference->normalizeAddressFields($data);

        ['errors' => $validationErrors, 'warnings' => $validationWarnings] = $this->validateShipmentData($data);
        $recordId = SourceRecordId::from($data);
        $customs = $this->prepareCustomsFields($data);
        $currency = self::currencyFrom($data);
        $validationErrors = [...$recordId->errors, ...$validationErrors, ...($data['_row_errors'] ?? []), ...$currency['errors'], ...$customs['errors']];
        $orderedAt = self::orderedAtFrom($data);
        $validationWarnings = [...$validationWarnings, ...$customs['warnings'], ...$orderedAt['warnings']];

        if ($validationErrors !== []) {
            return new PreparedShipmentRow(errors: $validationErrors, warnings: $validationWarnings);
        }

        $phoneExtension = $data['phone_extension'] ?? null;
        $phoneE164 = null;

        if (! empty($data['phone'])) {
            $phoneResult = PhoneParserService::parse($data['phone'], $data['country'] ?? 'US');

            if ($phoneResult->isValid()) {
                $phoneE164 = $phoneResult->e164;
                if ($phoneExtension === null && $phoneResult->extension !== null) {
                    $phoneExtension = $phoneResult->extension;
                }
            } else {
                $validationWarnings[] = 'Phone number could not be normalized';
            }
        }

        foreach ($validationWarnings as $warning) {
            if (str_contains($warning, 'email')) {
                $data['email'] = null;
            }
        }

        $client = $clientOverride ?? $importSource->client;
        $status = ShipmentStatus::tryFrom((string) ($data['_import_status'] ?? '')) ?? ShipmentStatus::Open;
        $shippingMethodId = $this->references->shippingMethodIdFor($data, $client);
        $preserveExistingFields = $data['_preserve_existing_fields'] ?? [];

        if (! array_key_exists('residential', $data) || $data['residential'] === null) {
            $preserveExistingFields[] = 'residential';
        }

        if ($currency['preserve']) {
            $preserveExistingFields[] = 'currency';
        }

        $preserveExistingFields = [...$preserveExistingFields, ...$customs['preserve']];

        // Sources that read a per-order shipping reference (Amazon's
        // fulfillmentServiceLevel, Shopify's delivery method name) can supply the source's configured default as
        // a fallback for references that have no alias yet. The unmapped
        // reference is still recorded so it surfaces for mapping.
        if ($shippingMethodId === null && filled($data['_shipping_method_fallback'] ?? null)) {
            $shippingMethodId = $this->references->existingShippingMethodId($data['_shipping_method_fallback'], $client);
        }

        // `_channel_id` is the PolyBag channel an Amazon connection, or a
        // Shopify order with no source, is given: a real ID, used outright.
        // Everything else is the source's own reference, resolved through the
        // client's aliases, then `_channel_fallback`, also a real ID, which
        // Shopify sends for the store's own sales.
        $channelId = $this->references->existingChannelId($data['_channel_id'] ?? null, $client)
            ?? $this->references->channelIdFor($data, $client)
            ?? $this->references->existingChannelId($data['_channel_fallback'] ?? null, $client);

        return new PreparedShipmentRow(
            attributes: [
                'client_id' => $client?->id ?? Client::where('is_default', true)->value('id'),
                'location_id' => $data['location_id'] ?? null,
                'data_source_id' => $importSource->id,
                'data_source_location_id' => $data['data_source_location_id'] ?? null,
                // A string, as the column stores it: a Database source's integer
                // key would otherwise miss every strict comparison downstream.
                'source_record_id' => $recordId->id,
                'shipment_reference' => $data['shipment_reference'],
                'first_name' => $data['first_name'] ?? null,
                'last_name' => $data['last_name'] ?? null,
                'company' => $data['company'] ?? null,
                'address1' => $data['address1'] ?? null,
                'address2' => $data['address2'] ?? null,
                'city' => $data['city'] ?? null,
                'state_or_province' => $data['state_or_province'] ?? null,
                'postal_code' => $data['postal_code'] ?? null,
                'country' => $data['country'] ?? 'US',
                'phone' => $data['phone'] ?? null,
                'phone_e164' => $phoneE164,
                'phone_extension' => $phoneExtension,
                'email' => $data['email'] ?? null,
                'value' => $data['value'] ?? null,
                'currency' => $currency['currency'],
                'residential' => $data['residential'] ?? null,
                'validation_message' => $validationWarnings !== [] ? implode('; ', $validationWarnings) : null,
                'shipping_method_reference' => $data['shipping_method_id'] ?? null,
                'shipping_method_id' => $shippingMethodId,
                'channel_reference' => $data['channel_id'] ?? null,
                'channel_id' => $channelId,
                'deliver_by' => $data['deliver_by'] ?? null,
                'ship_by' => $data['ship_by'] ?? null,
                'ordered_at' => $orderedAt['ordered_at'],
                ...$customs['attributes'],
                'metadata' => isset($data['metadata']) ? json_encode($data['metadata'], JSON_THROW_ON_ERROR) : null,
                'status' => $status->value,
                '_preserve_existing_fields' => array_values(array_unique($preserveExistingFields)),
                '_customs_warnings' => $customs['warnings'],
            ],
            warnings: $validationWarnings,
        );
    }

    /**
     * When the customer placed the order, stored in UTC. A timestamp with an
     * offset (Shopify, Amazon) keeps its moment; one without (a Database
     * source's DATETIME column) is read as the default location's local time.
     * One that cannot be read is left out with a warning, not a rejected row:
     * the date is informational, so the order still ships.
     *
     * Only a value that starts with a digit is parsed, so a word such as `now`
     * cannot move on every import, and only one from 2000 to a day ahead is
     * kept: a legacy zero date or an out-of-range year would make MySQL refuse
     * the order. The warning leaves the value out, as a value that
     * mentioned an email would clear the recipient's address below.
     *
     * @param  array<string, mixed>  $data
     * @return array{ordered_at: ?string, warnings: list<string>}
     */
    private static function orderedAtFrom(array $data): array
    {
        $input = $data['ordered_at'] ?? null;

        if (! $input instanceof DateTimeInterface && ! filled($input)) {
            return ['ordered_at' => null, 'warnings' => []];
        }

        try {
            $orderedAt = $input instanceof DateTimeInterface
                ? CarbonImmutable::instance($input)
                : (preg_match('/^\d/', trim((string) $input)) === 1 ? CarbonImmutable::parse(trim((string) $input), Location::timezone()) : null);
        } catch (Throwable) {
            $orderedAt = null;
        }

        if ($orderedAt === null || $orderedAt->year < 2000 || $orderedAt->isAfter(now()->addDay())) {
            return ['ordered_at' => null, 'warnings' => ['Order date could not be read and was left blank']];
        }

        return ['ordered_at' => $orderedAt->utc()->toDateTimeString(), 'warnings' => []];
    }

    /**
     * The currency the order's values are in (`order-currency/01`): a
     * three-letter code, upper-cased. A source that supplies none, or a blank
     * one, means `USD` for a new Shipment and leaves an existing Shipment's
     * currency alone, so a manager's correction survives the next import;
     * anything else rejects the row, since every value on it would be read in
     * the wrong currency.
     *
     * @param  array<string, mixed>  $data
     * @return array{currency: string, preserve: bool, errors: list<string>}
     */
    private static function currencyFrom(array $data): array
    {
        $input = $data['currency'] ?? null;

        if (! filled($input)) {
            return ['currency' => Shipment::DEFAULT_CURRENCY, 'preserve' => true, 'errors' => []];
        }

        $currency = strtoupper(trim((string) $input));

        return preg_match('/^[A-Z]{3}$/', $currency) === 1
            ? ['currency' => $currency, 'preserve' => false, 'errors' => []]
            : ['currency' => Shipment::DEFAULT_CURRENCY, 'preserve' => false, 'errors' => ["Invalid currency '{$input}' (expected a three-letter ISO 4217 code, such as USD)"]];
    }

    /**
     * Check and normalize the order's customs terms (ADR-0008).
     *
     * A field the source does not supply at all (its key is absent, as with
     * Shopify and Amazon today, or a Database query that does not select the
     * column) leaves the stored value alone. A field it supplies as null
     * clears it: an ERP that withdraws DDP must stop shipping DDP, and a
     * marketplace registration that is gone must stop being declared. The ITN
     * is the exception: a manager records it after filing, so a null from the
     * source keeps it.
     *
     * Duties terms and the seller registration decide what is billed and
     * declared, so a bad value rejects the row. A bad recipient tax ID or ITN
     * imports the order without it and records a warning, which never repeats
     * the ID; the label check stops the label later.
     *
     * @param  array<string, mixed>  $data
     * @return array{attributes: array<string, ?string>, preserve: list<string>, errors: list<string>, warnings: list<string>}
     */
    private function prepareCustomsFields(array $data): array
    {
        $supplied = fn (string ...$fields): bool => array_any($fields, fn (string $field): bool => array_key_exists($field, $data));
        $input = fn (string $field): ?string => filled($data[$field] ?? null) ? trim((string) $data[$field]) : null;
        $attributes = array_fill_keys(Shipment::CUSTOMS_FIELDS, null);
        $preserve = [];
        $errors = [];
        $warnings = [];

        if (! $supplied('duties_terms')) {
            $preserve[] = 'duties_terms';
        } elseif (($terms = $input('duties_terms')) !== null) {
            $attributes['duties_terms'] = DutiesTerms::fromInput($terms)?->value;

            if ($attributes['duties_terms'] === null) {
                $errors[] = "Invalid duties terms '{$terms}' (expected ddp, ddu or dap)";
            }
        }

        if (! $supplied('seller_tax_regime', 'seller_tax_number')) {
            array_push($preserve, 'seller_tax_regime', 'seller_tax_number');
        } else {
            $regimeInput = $input('seller_tax_regime');
            $number = $input('seller_tax_number');

            if (($regimeInput === null) !== ($number === null)) {
                $errors[] = 'Seller tax regime and seller tax number must be given together';
            } elseif ($regimeInput !== null && $number !== null) {
                $regime = TaxRegistrationRegime::fromInput($regimeInput);
                $error = $regime === null
                    ? "Invalid seller tax regime '{$regimeInput}' (expected one of ".self::caseList(TaxRegistrationRegime::cases()).')'
                    : $regime->numberError($number);

                if ($regime !== null && $error === null) {
                    $attributes['seller_tax_regime'] = $regime->value;
                    $attributes['seller_tax_number'] = $regime->normalizeNumber($number);
                } else {
                    $errors[] = $error;
                }
            }
        }

        if (! $supplied('recipient_tax_id_type', 'recipient_tax_id')) {
            array_push($preserve, 'recipient_tax_id_type', 'recipient_tax_id');
        } else {
            $typeInput = $input('recipient_tax_id_type');
            $taxId = $input('recipient_tax_id');
            $type = RecipientTaxIdType::fromInput($typeInput);

            $problem = match (true) {
                $typeInput === null && $taxId === null => null,
                $typeInput === null || $taxId === null => 'recipient tax ID type and recipient tax ID must be given together',
                $type === null => "'{$typeInput}' is not a recipient tax ID type (expected one of ".self::caseList(RecipientTaxIdType::cases()).')',
                default => $type->error($taxId),
            };

            if ($problem !== null) {
                $warnings[] = 'Recipient tax ID not imported: '.$problem;
            } elseif ($type !== null && $taxId !== null) {
                $attributes['recipient_tax_id_type'] = $type->value;
                $attributes['recipient_tax_id'] = $type->normalize($taxId);
            }
        }

        if (($itn = $input('export_itn')) === null) {
            $preserve[] = 'export_itn';
        } elseif (($error = ExportItn::error($itn)) !== null) {
            $warnings[] = 'Export ITN not imported: '.$error;
        } else {
            $attributes['export_itn'] = ExportItn::normalize($itn);
        }

        return ['attributes' => $attributes, 'preserve' => $preserve, 'errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * @param  array<int, BackedEnum>  $cases
     */
    private static function caseList(array $cases): string
    {
        return implode(', ', array_map(fn (BackedEnum $case): string => (string) $case->value, $cases));
    }

    /**
     * @return array{errors: array<int, string>, warnings: array<int, string>}
     */
    private function validateShipmentData(array $data): array
    {
        $errors = [];
        $warnings = [];

        $country = $this->addressReference->normalizeCountry($data['country'] ?? 'US') ?? ($data['country'] ?? 'US');

        if (empty($data['address1'])) {
            $errors[] = 'Missing address line 1';
        }

        if (empty($data['city']) && $this->addressReference->isLocalityRequired($country)) {
            $errors[] = 'Missing city';
        }

        if (empty($data['postal_code'])) {
            if ($country === 'US') {
                $warnings[] = 'Missing postal code';
            }
        } elseif ($country === 'US') {
            $zip = preg_replace('/[^0-9]/', '', $data['postal_code']);
            if (strlen($zip) !== 5 && strlen($zip) !== 9) {
                $warnings[] = 'Invalid US postal code format';
            }
        }

        if (empty($data['state_or_province'])) {
            if ($this->addressReference->isAdministrativeAreaRequired($country)) {
                $warnings[] = 'Missing state/province';
            }
        } elseif ($country === 'US') {
            $validStates = [
                'AL', 'AK', 'AZ', 'AR', 'CA', 'CO', 'CT', 'DE', 'FL', 'GA',
                'HI', 'ID', 'IL', 'IN', 'IA', 'KS', 'KY', 'LA', 'ME', 'MD',
                'MA', 'MI', 'MN', 'MS', 'MO', 'MT', 'NE', 'NV', 'NH', 'NJ',
                'NM', 'NY', 'NC', 'ND', 'OH', 'OK', 'OR', 'PA', 'RI', 'SC',
                'SD', 'TN', 'TX', 'UT', 'VT', 'VA', 'WA', 'WV', 'WI', 'WY',
                'DC', 'PR', 'VI', 'GU', 'AS', 'MP', 'AA', 'AE', 'AP',
            ];
            $state = strtoupper(trim($data['state_or_province']));
            if (strlen($state) === 2 && ! in_array($state, $validStates, true)) {
                $warnings[] = "Invalid US state code: {$state}";
            }
        } elseif ($this->addressReference->usesAdministrativeArea($country)) {
            $normalizedSubdivision = $this->addressReference->normalizeSubdivision($country, $data['state_or_province']);

            if ($normalizedSubdivision !== null && $normalizedSubdivision !== trim($data['state_or_province'])) {
                $data['state_or_province'] = $normalizedSubdivision;
            }
        }

        if (! empty($data['email']) && ! filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            $warnings[] = 'Invalid email removed';
        }

        if (isset($data['value']) && $data['value'] !== null) {
            if (! is_numeric($data['value']) || $data['value'] < 0) {
                $errors[] = 'Invalid shipment value (must be a positive number)';
            }
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }
}
