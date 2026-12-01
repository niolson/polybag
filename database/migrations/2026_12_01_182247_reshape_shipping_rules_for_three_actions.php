<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `shipping-rules/03`: a rule applies to any number of methods and clients,
 * names any number of services and carriers, and takes one of three actions.
 *
 * No live tenant has rules, so existing rules are deleted rather than
 * converted (shipping-rules PRD, "Today").
 *
 * Every scope and target pivot restricts deletion of the method, client,
 * service or carrier it names. A rule with no methods applies to every
 * method, so a cascade would silently widen "Don't offer OnTrac on Economy"
 * into a rule for all of them; the pages that delete those records say which
 * rule stands in the way instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('shipping_rules')->delete();

        Schema::table('shipping_rules', function (Blueprint $table): void {
            $table->dropForeign(['client_id']);
            $table->dropForeign(['shipping_method_id']);
            $table->dropForeign(['carrier_service_id']);
            $table->dropForeign(['carrier_id']);
        });

        Schema::table('shipping_rules', function (Blueprint $table): void {
            $table->dropIndex(['client_id', 'priority']);
        });

        Schema::table('shipping_rules', function (Blueprint $table): void {
            $table->dropColumn(['client_id', 'shipping_method_id', 'source', 'carrier_service_id', 'any_service', 'carrier_id']);
        });

        Schema::table('shipping_rules', function (Blueprint $table): void {
            // `services` or `everything`; read only for Don't auto-buy.
            $table->string('target_kind', 32)->default('services')->after('action');
            // `any`, `direct`, `shopify` or `amazon`.
            $table->string('sold_through', 32)->default('any')->after('target_kind');
        });

        Schema::create('shipping_method_shipping_rule', function (Blueprint $table): void {
            $table->foreignId('shipping_rule_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shipping_method_id')->constrained()->restrictOnDelete();
            $table->primary(['shipping_rule_id', 'shipping_method_id']);
            $table->index('shipping_method_id');
        });

        Schema::create('client_shipping_rule', function (Blueprint $table): void {
            $table->foreignId('shipping_rule_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained()->restrictOnDelete();
            $table->primary(['shipping_rule_id', 'client_id']);
            $table->index('client_id');
        });

        // Exactly one of the two per row, enforced by `ShippingRule`'s
        // relations, which each write only their own column.
        Schema::create('shipping_rule_targets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shipping_rule_id')->constrained()->cascadeOnDelete();
            $table->foreignId('carrier_service_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('carrier_id')->nullable()->constrained()->restrictOnDelete();
            $table->unique(['shipping_rule_id', 'carrier_service_id']);
            $table->unique(['shipping_rule_id', 'carrier_id']);
        });
    }

    public function down(): void
    {
        DB::table('shipping_rules')->delete();

        Schema::dropIfExists('shipping_rule_targets');
        Schema::dropIfExists('client_shipping_rule');
        Schema::dropIfExists('shipping_method_shipping_rule');

        Schema::table('shipping_rules', function (Blueprint $table): void {
            $table->dropColumn(['target_kind', 'sold_through']);
        });

        Schema::table('shipping_rules', function (Blueprint $table): void {
            $table->foreignId('client_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
            $table->foreignId('shipping_method_id')->nullable()->after('name')->constrained()->cascadeOnDelete();
            $table->string('source', 32)->after('action');
            $table->foreignId('carrier_service_id')->nullable()->after('source')->constrained()->restrictOnDelete();
            $table->boolean('any_service')->default(false)->after('carrier_service_id');
            $table->foreignId('carrier_id')->nullable()->after('any_service')->constrained()->restrictOnDelete();
            $table->index(['client_id', 'priority']);
        });
    }
};
