<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Remove the half-wired expedited flag on shipping methods; fulfillment
     * priority will be revisited separately (e.g. ship-by / priority groups).
     */
    public function up(): void
    {
        Schema::table('shipping_methods', function (Blueprint $table) {
            $table->dropColumn('is_expedited');
        });
    }

    public function down(): void
    {
        Schema::table('shipping_methods', function (Blueprint $table) {
            $table->boolean('is_expedited')->default(false)->after('active');
        });
    }
};
