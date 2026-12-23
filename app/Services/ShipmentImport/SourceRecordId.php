<?php

namespace App\Services\ShipmentImport;

use Illuminate\Support\Str;

/**
 * The ID a mapped row names its record by, or why the row has no usable one
 * (`import-bad-record-ids/01`).
 *
 * A blank ID would merge every order that has one into a single Shipment, and
 * one the column cannot store would stop the whole run at the batch write.
 */
final readonly class SourceRecordId
{
    /** The length of the `source_record_id` and `shipment_reference` columns. */
    private const int MAX_LENGTH = 255;

    /**
     * @param  ?string  $id  as the source spells it; null when it is unusable
     * @param  list<string>  $errors  what refuses the row, its reference included
     */
    private function __construct(
        public ?string $id,
        public array $errors,
    ) {}

    /**
     * Only a row with no `source_record_id` at all is known by its reference.
     * A mapped ID that is blank is refused, NULL included: if the ID were
     * filled in later, the order would import as a second Shipment.
     *
     * @param  array<string, mixed>  $data
     */
    public static function from(array $data): self
    {
        $hasOwnId = array_key_exists('source_record_id', $data);
        $reference = (string) ($data['shipment_reference'] ?? '');
        $id = $hasOwnId ? (string) $data['source_record_id'] : $reference;
        $errors = [];
        $idIsUsable = ! self::isBlank($id) && self::storageProblem($id) === null;

        if ($reference === '' || (! $hasOwnId && self::isBlank($reference))) {
            $errors[] = 'Missing shipment reference';
        } elseif ($problem = self::storageProblem($reference)) {
            $errors[] = "Shipment reference {$problem}";
        }

        if ($hasOwnId) {
            if (self::isBlank($id)) {
                $errors[] = 'Source record ID is blank';
            } elseif ($problem = self::storageProblem($id)) {
                $errors[] = "Source record ID {$problem}";
            }
        }

        // Kept when only the reference is bad: the row still shows that the
        // batch spells this ID two ways.
        return new self($idIsUsable ? $id : null, $errors);
    }

    public function isValid(): bool
    {
        return $this->errors === [];
    }

    /**
     * What to call the row in an error: its reference, made safe to log and
     * store when the reference is itself what is wrong.
     *
     * @param  array<string, mixed>  $data
     */
    public static function labelFor(array $data): string
    {
        $reference = mb_scrub((string) ($data['shipment_reference'] ?? ''), 'UTF-8');

        return self::isBlank($reference) ? 'unknown' : Str::limit($reference, 60);
    }

    /**
     * Whether nothing readable is left. MySQL's collation also ignores Unicode
     * spaces, invisible characters and combining marks, so an ID of only those
     * equals an empty one.
     */
    private static function isBlank(string $value): bool
    {
        return preg_match('/^[\s\p{Z}\p{C}\p{M}]*$/u', $value) === 1;
    }

    private static function storageProblem(string $value): ?string
    {
        return match (true) {
            ! mb_check_encoding($value, 'UTF-8') => 'is not valid UTF-8 text',
            mb_strlen($value, 'UTF-8') > self::MAX_LENGTH => 'is longer than '.self::MAX_LENGTH.' characters',
            default => null,
        };
    }
}
