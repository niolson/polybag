<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Batch Ship run that bought this Label, when bought through Batch Ship
 * (`billable-weight/03`).
 *
 * Stored on the Label itself rather than inferred from `label_batch_items` by
 * `package_id` so voiding a batch Label and re-buying on the Ship page leaves
 * the new Label unattributed to the batch, and reports can link straight to
 * the originating batch.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('package_labels', function (Blueprint $table) {
            $table->foreignId('label_batch_id')->nullable()->after('manifest_id')->constrained('label_batches')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('package_labels', function (Blueprint $table) {
            $table->dropConstrainedForeignId('label_batch_id');
        });
    }
};
