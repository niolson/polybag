<?php

namespace App\Services\ShipmentImport;

class FieldMapper
{
    /**
     * Compared exactly and sent back to the source, so never trimmed.
     */
    private const array ID_FIELDS = ['source_record_id', 'source_item_id'];

    public function __construct(
        private readonly array $mapping
    ) {}

    /**
     * Map external field names to internal field names for shipments
     *
     * With no `source_record_id`, a record is known by its reference
     * ({@see SourceRecordId}). When trimming changes that reference, the
     * record's ID is still the reference as the source sent it.
     */
    public function mapShipment(object|array $externalData): array
    {
        $sent = $this->map($externalData, $this->mapping['shipment'] ?? []);
        $trimmed = $this->trimText($sent);

        if (! array_key_exists('source_record_id', $sent)
            && filled($trimmed['shipment_reference'] ?? null)
            && $trimmed['shipment_reference'] !== $sent['shipment_reference']) {
            $trimmed['source_record_id'] = $sent['shipment_reference'];
        }

        return $trimmed;
    }

    /**
     * Map external field names to internal field names for shipment items
     */
    public function mapShipmentItem(object|array $externalData): array
    {
        return $this->trimText($this->map($externalData, $this->mapping['shipment_item'] ?? []));
    }

    /**
     * Apply field mapping to transform external data to internal format
     */
    private function map(object|array $data, array $fieldMapping): array
    {
        $data = (array) $data;
        $mapped = [];

        foreach ($fieldMapping as $externalField => $internalField) {
            if (array_key_exists($externalField, $data)) {
                $mapped[$internalField] = $data[$externalField];
            }
        }

        return $mapped;
    }

    /**
     * A fixed-width `CHAR` column pads every value it returns, and a padded
     * SKU cannot be matched to a scan (`import-item-and-code-matching/08`).
     *
     * @param  array<string, mixed>  $mapped
     * @return array<string, mixed>
     */
    private function trimText(array $mapped): array
    {
        foreach ($mapped as $field => $value) {
            if (is_string($value) && ! in_array($field, self::ID_FIELDS, true)) {
                $mapped[$field] = trim($value);
            }
        }

        return $mapped;
    }
}
