<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Covers the Shipments list's contents filters (`shipments-product-filters/01`): the
 * units sum, the distinct product count and the "only these products" check are all
 * correlated on `shipment_id` and read only `product_id` and `quantity`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipment_items', function (Blueprint $table) {
            $table->index(['shipment_id', 'product_id', 'quantity'], 'shipment_items_contents_index');
        });
    }

    public function down(): void
    {
        Schema::table('shipment_items', function (Blueprint $table) {
            $table->dropIndex('shipment_items_contents_index');
        });
    }
};
