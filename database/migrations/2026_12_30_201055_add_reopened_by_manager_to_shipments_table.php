<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Remembers when a manager reopened a Shipment so shipping and later voiding
 * (or partially shipping) it restores `status_origin = manager` instead of
 * letting the next import close it again (`order-reconciliation/13`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table): void {
            $table->boolean('reopened_by_manager')->default(false)->after('status_origin');
        });

        DB::table('shipments')
            ->where('status', 'open')
            ->where('status_origin', 'manager')
            ->update(['reopened_by_manager' => true]);
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table): void {
            $table->dropColumn('reopened_by_manager');
        });
    }
};
