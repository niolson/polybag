<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('location_closures', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->string('name');
            // Null closes the location to every carrier. A deleted carrier takes
            // its closures with it rather than widening them to every carrier.
            $table->foreignId('carrier_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->index(['location_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('location_closures');
    }
};
