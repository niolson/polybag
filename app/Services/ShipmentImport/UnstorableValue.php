<?php

namespace App\Services\ShipmentImport;

use App\Models\Product;
use App\Models\ShipmentItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Exceptions\MathException;
use Illuminate\Support\Str;
use Throwable;

/**
 * A write refused because its column cannot store one of the values
 * (`import-bad-record-ids/02`). A deadlock or a lost connection is not one:
 * the same values can be written later.
 */
final class UnstorableValue
{
    /**
     * MySQL errors for a bad value outside SQLSTATE class 22: 1265 "Data
     * truncated", as for a quantity of `1,200`, and 1366 "Incorrect value".
     *
     * @var list<int>
     */
    private const array MYSQL_ERRORS = [1265, 1366];

    public static function caused(Throwable $exception): bool
    {
        // The model's decimal cast refuses a value before the database sees it.
        if ($exception instanceof MathException) {
            return true;
        }

        return $exception instanceof QueryException
            && (str_starts_with((string) ($exception->errorInfo[0] ?? ''), '22')
                || in_array($exception->errorInfo[1] ?? null, self::MYSQL_ERRORS, true));
    }

    /**
     * MySQL's own short message, which names the column, with the table in
     * place of the row number. Never the exception's: it quotes the whole
     * statement, the customer's address included.
     *
     * @param  Collection<int, covariant array<string, mixed>>  $items  the order's lines
     */
    public static function describe(Throwable $exception, Collection $items): string
    {
        if (! $exception instanceof QueryException) {
            return self::describeDecimal($items);
        }

        $message = (string) preg_replace('/ at row \d+$/', '', (string) ($exception->errorInfo[2] ?? 'A value cannot be stored'));

        return preg_match('/^(?:insert into|update) .(\w+)/', $exception->getSql(), $matches) === 1
            ? "{$message} in {$matches[1]}"
            : $message;
    }

    /**
     * The cast's exception names no column, so find the value it refuses, among
     * the lines that are written and trimmed as they are, and say so as MySQL
     * would.
     *
     * @param  Collection<int, covariant array<string, mixed>>  $items
     */
    private static function describeDecimal(Collection $items): string
    {
        foreach ($items as $item) {
            if (blank($item['sku'] ?? null)) {
                continue;
            }

            foreach (['value' => new ShipmentItem, 'weight' => new Product] as $column => $model) {
                $value = is_string($item[$column] ?? null) ? trim($item[$column]) : ($item[$column] ?? null);

                if (filled($value) && ! self::casts($model, $column, $value)) {
                    return "Incorrect decimal value: '".Str::limit((string) $value, 60)."' for column '{$column}' in {$model->getTable()}";
                }
            }
        }

        return 'A value is not a number its column can store';
    }

    private static function casts(Model $model, string $column, mixed $value): bool
    {
        try {
            $model->setRawAttributes([$column => $value])->getAttribute($column);

            return true;
        } catch (MathException) {
            return false;
        }
    }
}
