<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One binary hold on a Shipment, with its reason, and whether address
 * validation has yet to answer for its current address (`shipment-holds/01`).
 *
 * Closing a held Shipment keeps these columns, so reopening it restores the
 * hold. One composite index serves the floor-readiness scope and the open
 * hold counts; neither flag gets an index of its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table): void {
            $table->boolean('on_hold')->default(false)->after('picking_status');
            $table->string('hold_reason')->nullable()->after('on_hold');
            $table->boolean('awaiting_validation')->default(false)->after('hold_reason');

            $table->index(['status', 'on_hold', 'awaiting_validation'], 'shipments_status_hold_index');
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table): void {
            $table->dropIndex('shipments_status_hold_index');
            $table->dropColumn(['on_hold', 'hold_reason', 'awaiting_validation']);
        });
    }
};
