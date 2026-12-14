<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Carrier-reported billable weight (in pounds) from the quoted rate, carried
 * from `ShippingOffer` onto `PackageLabel` at purchase time
 * (`billable-weight/01`).
 *
 * Stored on `package_labels` rather than `packages` so physical scale weight
 * stays separate from carrier billing facts and survives void-and-rebuy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipping_offers', function (Blueprint $table) {
            $table->decimal('billable_weight', 8, 2)->nullable()->after('currency');
        });

        Schema::table('package_labels', function (Blueprint $table) {
            $table->decimal('billable_weight', 8, 2)->nullable()->after('cost');
        });
    }

    public function down(): void
    {
        Schema::table('package_labels', function (Blueprint $table) {
            $table->dropColumn('billable_weight');
        });

        Schema::table('shipping_offers', function (Blueprint $table) {
            $table->dropColumn('billable_weight');
        });
    }
};
