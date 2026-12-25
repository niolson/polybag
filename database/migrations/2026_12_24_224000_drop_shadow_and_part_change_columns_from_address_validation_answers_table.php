<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('address_validation_answers', function (Blueprint $table) {
            $table->dropForeign(['shadows_answer_id']);
            $table->dropUnique(['shadows_answer_id']);
            $table->dropColumn([
                'shadow',
                'shadows_answer_id',
                'street_differs',
                'house_number_differs',
                'city_differs',
                'postcode_differs',
                'street_changed',
                'unit_changed',
                'locality_changed',
                'postcode_changed',
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('address_validation_answers', function (Blueprint $table) {
            $table->boolean('shadow')->default(false)->after('trigger');
            $table->foreignId('shadows_answer_id')->nullable()->unique()->after('shadow')
                ->constrained('address_validation_answers')->cascadeOnDelete();
            $table->boolean('street_differs')->nullable()->after('shadows_answer_id');
            $table->boolean('house_number_differs')->nullable()->after('street_differs');
            $table->boolean('city_differs')->nullable()->after('house_number_differs');
            $table->boolean('postcode_differs')->nullable()->after('city_differs');
            $table->boolean('street_changed')->nullable()->after('address_changed_at');
            $table->boolean('unit_changed')->nullable()->after('street_changed');
            $table->boolean('locality_changed')->nullable()->after('unit_changed');
            $table->boolean('postcode_changed')->nullable()->after('locality_changed');
        });
    }
};
