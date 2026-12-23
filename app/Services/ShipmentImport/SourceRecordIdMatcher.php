<?php

namespace App\Services\ShipmentImport;

use Illuminate\Support\Facades\DB;

/**
 * Says which source record IDs the database holds to be the same one.
 *
 * MySQL's unique index ignores case, accents and trailing spaces, so an ID
 * compared exactly in PHP can look new while an upsert rewrites the Shipment
 * that already holds it (`database-record-id-case/01`).
 */
class SourceRecordIdMatcher
{
    /**
     * Each ID's comparison key: two IDs are the same to the database when
     * their keys are equal. The database groups them, so the rules are the
     * index's own. A key means nothing outside the call that made it. SQLite compares exactly, so there an ID is its own key.
     *
     * @param  array<int, string>  $ids
     * @return array<array-key, string> by ID
     */
    public function keysFor(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        $keys = array_combine($ids, $ids);
        $connection = DB::connection();

        if ($ids === [] || ! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return $keys;
        }

        $collation = preg_replace('/\W/', '', (string) ($connection->getConfig('collation') ?? 'utf8mb4_unicode_ci'));

        $rows = $connection->select(
            <<<SQL
                SELECT ids.position, IF(ids.id IS NULL, NULL, CONCAT('k', MIN(ids.position) OVER (PARTITION BY ids.id))) AS comparison_key
                FROM JSON_TABLE(?, '$[*]' COLUMNS (
                    position FOR ORDINALITY,
                    id VARCHAR(255) CHARACTER SET utf8mb4 COLLATE {$collation} PATH '$'
                )) AS ids
                SQL,
            [json_encode($ids, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)],
        );

        foreach ($rows as $row) {
            // Null for an ID too long for the column, which matches nothing.
            if ($row->comparison_key !== null) {
                $keys[$ids[$row->position - 1]] = $row->comparison_key;
            }
        }

        return $keys;
    }
}
