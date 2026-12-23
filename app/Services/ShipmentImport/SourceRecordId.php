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
     * @param  mixed  $reference  the row's reference, as the source typed it
     * @param  mixed  $client  the row's client column value, as the source typed it
     */
    private function __construct(
        public ?string $id,
        public array $errors,
        private mixed $reference,
        private mixed $client,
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
        $rawId = $hasOwnId ? $data['source_record_id'] : ($data['shipment_reference'] ?? null);
        $id = (string) $rawId;
        $idProblem = self::losesDigits($rawId) ? 'is a floating-point number too long to read exactly' : self::storageProblem($id);
        $errors = [];
        $idIsUsable = ! self::isBlank($id) && $idProblem === null;

        if ($reference === '' || (! $hasOwnId && self::isBlank($reference))) {
            $errors[] = 'Missing shipment reference';
        } elseif ($problem = $hasOwnId ? self::storageProblem($reference) : $idProblem) {
            $errors[] = "Shipment reference {$problem}";
        }

        if ($hasOwnId) {
            if (self::isBlank($id)) {
                $errors[] = 'Source record ID is blank';
            } elseif ($idProblem !== null) {
                $errors[] = "Source record ID {$idProblem}";
            }
        }

        return new self($idIsUsable ? $id : null, $errors, $data['shipment_reference'] ?? null, $data['_client_column_value'] ?? null);
    }

    /**
     * Whether a row with the same ID is the same order. Compared as the source
     * typed them, since two long numbers can be equal once they are text.
     */
    public function isSameOrderAs(self $other): bool
    {
        return $this->reference === $other->reference && $this->client === $other->client;
    }

    /**
     * What to call the order in an error, with its client if the row names one.
     */
    public function label(): string
    {
        $label = self::labelFor(['shipment_reference' => $this->reference]);

        return filled($this->client) ? $label.' ('.Str::limit(mb_scrub((string) $this->client, 'UTF-8'), 60).')' : $label;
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
     * Whether nothing readable is left. An ID of only Unicode spaces, invisible
     * characters or combining marks looks empty to a person reading it.
     */
    private static function isBlank(string $value): bool
    {
        return preg_match('/^[\s\p{Z}\p{C}\p{M}]*$/u', $value) === 1;
    }

    /**
     * A DOUBLE column's 15th digit and beyond are rounded away as text, so
     * 1000000000000011 and 1000000000000012 are both `1.0E+15`.
     */
    private static function losesDigits(mixed $value): bool
    {
        return is_float($value) && (float) (string) $value !== $value;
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
