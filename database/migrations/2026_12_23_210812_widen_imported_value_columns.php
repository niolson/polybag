<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hold an order of 1,000,000 or more (`import-bad-record-ids/02`): values are
 * in the buyer's currency, and that is about US$60 in Indonesian rupiah.
 * SQLite does not enforce a decimal's size.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->resize(15);
    }

    /**
     * Fails if a value of 1,000,000 or more is stored.
     */
    public function down(): void
    {
        $this->resize(8);
    }

    private function resize(int $total): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        foreach (['shipments', 'shipment_items'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($total): void {
                $table->decimal('value', $total, 2)->nullable()->change();
            });
        }
    }
};
