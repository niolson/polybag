<?php

namespace App\Services\Audit;

use App\Models\Shipment;
use App\Models\ShipmentItem;
use BackedEnum;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * What changed on a Shipment or one of its items, as the Audit Log records it
 * (`audit-log-coverage/01`): old and new values for
 * {@see Shipment::AUDIT_VALUE_FIELDS}, and only the names of the
 * {@see Shipment::AUDIT_NAME_ONLY_FIELDS} that changed. Both sides are
 * normalized first, so a value that differs only in form (`12.5` and
 * `'12.50'`, `us` and `US`, a date and its timestamp) is not a change.
 */
final class ShipmentAuditDiff
{
    /** @var list<string> */
    private const ID_FIELDS = ['channel_id', 'shipping_method_id', 'location_id'];

    /** @var list<string> */
    private const DATE_FIELDS = ['ship_by', 'deliver_by'];

    /** @var list<string> */
    private const DECIMAL_FIELDS = ['value'];

    /**
     * The tracked fields as the Shipment holds them now.
     *
     * @return array<string, mixed>
     */
    public static function snapshot(Shipment $shipment): array
    {
        return $shipment->only([...Shipment::AUDIT_VALUE_FIELDS, ...Shipment::AUDIT_NAME_ONLY_FIELDS]);
    }

    /**
     * The changes between two sets of Shipment fields. Only fields present in
     * `$after` are compared, so a partial update compares what it sets.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array{old: array<string, mixed>, new: array<string, mixed>, pii_fields_changed: list<string>}
     */
    public static function between(array $before, array $after): array
    {
        $old = [];
        $new = [];

        foreach (Shipment::AUDIT_VALUE_FIELDS as $field) {
            if (! array_key_exists($field, $after)) {
                continue;
            }

            $was = self::normalizeValue($field, $before[$field] ?? null);
            $is = self::normalizeValue($field, $after[$field]);

            if ($was !== $is) {
                $old[$field] = $was;
                $new[$field] = $is;
            }
        }

        $namesChanged = array_values(array_filter(
            Shipment::AUDIT_NAME_ONLY_FIELDS,
            fn (string $field): bool => array_key_exists($field, $after)
                && self::normalizeNameOnly($field, $before[$field] ?? null) !== self::normalizeNameOnly($field, $after[$field]),
        ));

        return ['old' => $old, 'new' => $new, 'pii_fields_changed' => $namesChanged];
    }

    /**
     * Whether a diff from {@see between()} holds no change at all.
     *
     * @param  array{old: array<string, mixed>, new: array<string, mixed>, pii_fields_changed: list<string>}  $diff
     */
    public static function isEmpty(array $diff): bool
    {
        return $diff['new'] === [] && $diff['pii_fields_changed'] === [];
    }

    /**
     * An item's tracked values, normalized: its product (ID, SKU and name),
     * quantity, value and Transparency. The ID tells apart two products of
     * the same name that have no SKU.
     *
     * @return array{product_id: int, sku: ?string, product_name: ?string, quantity: int, value: ?string, transparency: bool}
     */
    public static function item(ShipmentItem $item): array
    {
        $product = $item->product;

        return [
            'product_id' => (int) $item->product_id,
            'sku' => self::normalizeText($product?->sku),
            'product_name' => self::normalizeText($product?->name),
            'quantity' => (int) $item->quantity,
            'value' => self::normalizeDecimal($item->value),
            'transparency' => (bool) $item->transparency,
        ];
    }

    /**
     * The values that differ between two item snapshots from {@see item()}.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array{old: array<string, mixed>, new: array<string, mixed>}
     */
    public static function betweenItems(array $before, array $after): array
    {
        $old = [];
        $new = [];

        foreach ($after as $field => $value) {
            if (($before[$field] ?? null) !== $value) {
                $old[$field] = $before[$field] ?? null;
                $new[$field] = $value;
            }
        }

        return ['old' => $old, 'new' => $new];
    }

    private static function normalizeValue(string $field, mixed $value): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if (in_array($field, self::ID_FIELDS, true)) {
            return blank($value) ? null : (int) $value;
        }

        if (in_array($field, self::DATE_FIELDS, true)) {
            return self::normalizeDate($value);
        }

        if (in_array($field, self::DECIMAL_FIELDS, true)) {
            return self::normalizeDecimal($value);
        }

        return self::normalizeText($value);
    }

    private static function normalizeNameOnly(string $field, mixed $value): mixed
    {
        if ($value instanceof BackedEnum) {
            $value = $value->value;
        }

        if ($field === 'residential') {
            return $value === null || $value === '' ? null : (bool) $value;
        }

        if (in_array($field, Shipment::ADDRESS_FIELDS, true)) {
            return Shipment::normalizeAddressValue($value);
        }

        return self::normalizeText($value);
    }

    private static function normalizeText(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    private static function normalizeDecimal(mixed $value): ?string
    {
        return blank($value) ? null : number_format((float) $value, 2, '.', '');
    }

    private static function normalizeDate(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if (blank($value)) {
            return null;
        }

        try {
            return Carbon::parse((string) $value)->format('Y-m-d');
        } catch (Throwable) {
            return trim((string) $value);
        }
    }
}
