<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `shipping-rules/09` Part 1: actions named for their effect, and no target
 * kind.
 *
 * - Don't offer is Never use; Prefer is Try first.
 * - Don't auto-buy *everything* is Hold for a person, which names nothing.
 * - Don't auto-buy *services or carriers* and *rates over a price* are both
 *   Don't buy automatically: a price rule keeps its limit and has no targets,
 *   so it still applies to every rate.
 *
 * No live tenant has rules, but demo and local databases do, and each keeps
 * what it did.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('shipping_rules')->where('action', 'dont_offer')->update(['action' => 'never_use', 'price_limit' => null]);
        DB::table('shipping_rules')->where('action', 'prefer')->update(['action' => 'try_first', 'price_limit' => null]);

        $holds = DB::table('shipping_rules')
            ->where('action', 'dont_auto_buy')
            ->where('target_kind', 'everything')
            ->pluck('id');
        DB::table('shipping_rule_targets')->whereIn('shipping_rule_id', $holds)->delete();
        DB::table('shipping_rules')
            ->whereIn('id', $holds)
            ->update(['action' => 'hold_for_person', 'sold_through' => 'any', 'price_limit' => null]);

        $priceRules = DB::table('shipping_rules')
            ->where('action', 'dont_auto_buy')
            ->where('target_kind', 'price')
            ->pluck('id');
        DB::table('shipping_rule_targets')->whereIn('shipping_rule_id', $priceRules)->delete();
        DB::table('shipping_rules')
            ->whereIn('id', $priceRules)
            // A limit-less price rule withheld every priced rate: $0 does too.
            ->update(['action' => 'dont_buy_automatically', 'sold_through' => 'any', 'price_limit' => DB::raw('COALESCE(price_limit, 0)')]);

        DB::table('shipping_rules')
            ->where('action', 'dont_auto_buy')
            ->update(['action' => 'dont_buy_automatically', 'price_limit' => null]);

        Schema::table('shipping_rules', function (Blueprint $table): void {
            $table->dropColumn('target_kind');
        });
    }

    /**
     * Also compare and a price combined with targets have no old shape: the
     * first is deleted, the second loses its targets, as it can only be a
     * *rates over a price* rule there.
     */
    public function down(): void
    {
        Schema::table('shipping_rules', function (Blueprint $table): void {
            $table->string('target_kind', 32)->default('services')->after('action');
        });

        DB::table('shipping_rules')->where('action', 'also_compare')->delete();
        DB::table('shipping_rules')->where('action', 'never_use')->update(['action' => 'dont_offer']);
        DB::table('shipping_rules')->where('action', 'try_first')->update(['action' => 'prefer']);
        DB::table('shipping_rules')->where('action', 'hold_for_person')->update(['action' => 'dont_auto_buy', 'target_kind' => 'everything']);

        $priceRules = DB::table('shipping_rules')
            ->where('action', 'dont_buy_automatically')
            ->whereNotNull('price_limit')
            ->pluck('id');
        DB::table('shipping_rule_targets')->whereIn('shipping_rule_id', $priceRules)->delete();
        DB::table('shipping_rules')
            ->whereIn('id', $priceRules)
            ->update(['action' => 'dont_auto_buy', 'target_kind' => 'price', 'sold_through' => 'any']);

        DB::table('shipping_rules')->where('action', 'dont_buy_automatically')->update(['action' => 'dont_auto_buy']);
    }
};
