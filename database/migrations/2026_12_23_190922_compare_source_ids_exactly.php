<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Compare a source's order and line IDs exactly (`import-bad-record-ids/05`).
 *
 * The default collation ignores case, accents, trailing spaces and control
 * characters, so two orders with similar IDs became one Shipment.
 * `utf8mb4_bin` would still ignore trailing spaces. SQLite already compares
 * text exactly.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->collate('utf8mb4_0900_bin');
    }

    /**
     * Fails on the unique index if IDs that are only similar were imported.
     */
    public function down(): void
    {
        $this->collate(DB::connection()->getConfig('collation'));
    }

    private function collate(string $collation): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        Schema::table('shipments', function (Blueprint $table) use ($collation): void {
            $table->string('source_record_id')->nullable()->collation($collation)->change();
        });

        Schema::table('shipment_items', function (Blueprint $table) use ($collation): void {
            $table->string('source_item_id')->nullable()->collation($collation)->change();
        });
    }
};
