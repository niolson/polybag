<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `shipping-rules-redesign/01`: clean-cutover to the Action Registry schema
 * with FK-backed action targets, and drop `excluded_from_rate_shopping`.
 *
 * No live tenant has rules yet, so existing rows are cleared rather than
 * converted. Scope pivots (`shipping_method_shipping_rule`,
 * `client_shipping_rule`) stay intact with `restrictOnDelete()`.
 */
return new class extends Migration
{
    private const ONE_TARGET_CONSTRAINT = 'shipping_rule_action_targets_one_target';

    public function up(): void
    {
        DB::table('shipping_rules')->delete();

        Schema::dropIfExists('shipping_rule_targets');

        Schema::table('shipping_rules', function (Blueprint $table): void {
            $table->dropColumn(['action', 'sold_through', 'price_limit']);
        });

        Schema::table('shipping_rules', function (Blueprint $table): void {
            $table->string('group', 32)->default('guardrail')->after('name');
            $table->index('group');
        });

        Schema::create('shipping_rule_actions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shipping_rule_id')->constrained()->cascadeOnDelete();
            $table->string('type', 64);
            $table->json('config')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['shipping_rule_id', 'sort_order']);
        });

        Schema::create('shipping_rule_action_targets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shipping_rule_action_id')->constrained()->cascadeOnDelete();
            $table->foreignId('carrier_service_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('carrier_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('special_service_id')->nullable()->constrained()->restrictOnDelete();

            $table->unique(['shipping_rule_action_id', 'carrier_service_id'], 'srat_action_service_unique');
            $table->unique(['shipping_rule_action_id', 'carrier_id'], 'srat_action_carrier_unique');
            $table->unique(['shipping_rule_action_id', 'special_service_id'], 'srat_action_special_service_unique');
        });

        $this->addSingleTargetConstraint();

        Schema::table('carrier_service_shipping_method', function (Blueprint $table): void {
            $table->dropColumn('excluded_from_rate_shopping');
        });
    }

    public function down(): void
    {
        Schema::table('carrier_service_shipping_method', function (Blueprint $table): void {
            $table->boolean('excluded_from_rate_shopping')->default(false);
        });

        Schema::dropIfExists('shipping_rule_action_targets');
        Schema::dropIfExists('shipping_rule_actions');

        DB::table('shipping_rules')->delete();

        Schema::table('shipping_rules', function (Blueprint $table): void {
            $table->dropIndex(['group']);
            $table->dropColumn('group');
        });

        Schema::table('shipping_rules', function (Blueprint $table): void {
            $table->string('action')->after('conditions');
            $table->string('sold_through', 32)->default('any')->after('action');
            $table->decimal('price_limit', 10, 2)->nullable()->after('sold_through');
        });

        Schema::create('shipping_rule_targets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shipping_rule_id')->constrained()->cascadeOnDelete();
            $table->foreignId('carrier_service_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('carrier_id')->nullable()->constrained()->restrictOnDelete();
            $table->unique(['shipping_rule_id', 'carrier_service_id']);
            $table->unique(['shipping_rule_id', 'carrier_id']);
        });
    }

    private function addSingleTargetConstraint(): void
    {
        $driver = DB::getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement(
                'ALTER TABLE shipping_rule_action_targets ADD CONSTRAINT '.self::ONE_TARGET_CONSTRAINT
                .' CHECK (((carrier_service_id IS NOT NULL) + (carrier_id IS NOT NULL) + (special_service_id IS NOT NULL)) = 1)'
            );

            return;
        }

        if ($driver === 'sqlite') {
            DB::statement(
                'CREATE TRIGGER '.self::ONE_TARGET_CONSTRAINT.'_insert'
                .' BEFORE INSERT ON shipping_rule_action_targets'
                .' WHEN ((NEW.carrier_service_id IS NOT NULL) + (NEW.carrier_id IS NOT NULL) + (NEW.special_service_id IS NOT NULL)) != 1'
                .' BEGIN'
                ." SELECT RAISE(ABORT, 'CHECK constraint failed: ".self::ONE_TARGET_CONSTRAINT."');"
                .' END'
            );

            DB::statement(
                'CREATE TRIGGER '.self::ONE_TARGET_CONSTRAINT.'_update'
                .' BEFORE UPDATE ON shipping_rule_action_targets'
                .' WHEN ((NEW.carrier_service_id IS NOT NULL) + (NEW.carrier_id IS NOT NULL) + (NEW.special_service_id IS NOT NULL)) != 1'
                .' BEGIN'
                ." SELECT RAISE(ABORT, 'CHECK constraint failed: ".self::ONE_TARGET_CONSTRAINT."');"
                .' END'
            );
        }
    }
};
