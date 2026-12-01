<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A Don't auto-buy rule can withhold rates over a price, in USD
 * (shipping-rules PRD decision 4). Null on every other rule.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipping_rules', function (Blueprint $table): void {
            $table->decimal('price_limit', 10, 2)->nullable()->after('sold_through');
        });
    }

    public function down(): void
    {
        Schema::table('shipping_rules', function (Blueprint $table): void {
            $table->dropColumn('price_limit');
        });
    }
};
