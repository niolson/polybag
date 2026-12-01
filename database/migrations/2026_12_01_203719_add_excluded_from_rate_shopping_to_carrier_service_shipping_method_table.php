<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A service a method lists can be reserved for shipping rules: rate shopping
 * skips it, a Prefer rule can still buy it, and a packer can still choose it
 * (shipping-rules PRD decision 1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('carrier_service_shipping_method', function (Blueprint $table): void {
            $table->boolean('excluded_from_rate_shopping')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('carrier_service_shipping_method', function (Blueprint $table): void {
            $table->dropColumn('excluded_from_rate_shopping');
        });
    }
};
