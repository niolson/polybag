<?php

namespace App\Services;

use App\DataTransferObjects\OpenShipmentsBreakdownRow;
use App\Enums\PickingStatus;
use App\Enums\ShipmentGrouping;
use App\Enums\ShipmentStatus;
use App\Models\Location;
use App\Models\Shipment;
use App\Services\PackSlips\PackSlipQueue;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Every open (non-draft) Shipment, broken down by Channel, Shipping Method or
 * Client for the Dashboard: one row per record with open Shipments, inactive
 * ones included, and one for Shipments with none.
 *
 * The Pending and To Print counts come from the wave pages' own queries
 * (`PickBatchService::pendingCounts()`, `PackSlipQueue::notPrintedCounts()`),
 * so a row's count is what its link opens to.
 */
class OpenShipmentsBreakdown
{
    /**
     * How long a breakdown is served from cache. Every open Dashboard polls each
     * widget once a minute, and the counts do not depend on who is looking.
     */
    public const CACHE_SECONDS = 60;

    public function __construct(
        private SettingsService $settings,
        private PickBatchService $pickBatches,
        private PackSlipQueue $packSlips,
    ) {}

    /**
     * @return list<OpenShipmentsBreakdownRow>
     */
    public function rows(ShipmentGrouping $grouping): array
    {
        $picking = (bool) $this->settings->get('picking_enabled', false);
        $packSlips = $this->settings->packSlipsEnabled();
        $cached = Cache::get($grouping->cacheKey());

        // A cached breakdown counts what its settings showed; one taken before
        // picking or pack slips were turned on lacks those counts.
        if (is_array($cached) && $cached['picking'] === $picking && $cached['pack_slips'] === $packSlips) {
            return array_map(OpenShipmentsBreakdownRow::fromArray(...), $cached['rows']);
        }

        $rows = $this->query($grouping, $picking, $packSlips);

        // As arrays: the cache will not unserialize objects.
        Cache::put($grouping->cacheKey(), [
            'picking' => $picking,
            'pack_slips' => $packSlips,
            'rows' => array_map(fn (OpenShipmentsBreakdownRow $row): array => $row->toArray(), $rows),
        ], self::CACHE_SECONDS);

        return $rows;
    }

    /**
     * @return list<OpenShipmentsBreakdownRow>
     */
    private function query(ShipmentGrouping $grouping, bool $picking, bool $packSlips): array
    {
        $column = $grouping->column();
        $timezone = Location::timezone();
        $today = now($timezone)->toDateString();

        // Ranked by order time within each group, as the work order breaks ties,
        // so the group's oldest Shipment is its rank 1.
        $open = Shipment::query()
            ->toBase()
            ->select(['shipments.id', "shipments.{$column} as group_key", 'shipments.picking_status', 'shipments.ship_by'])
            ->selectRaw('coalesce(shipments.ordered_at, shipments.created_at) as waiting_since')
            ->selectRaw("row_number() over (partition by shipments.{$column} order by coalesce(shipments.ordered_at, shipments.created_at), shipments.id) as waiting_rank")
            ->where('shipments.status', ShipmentStatus::Open->value);

        $groups = DB::query()
            ->fromSub($open, 'open_shipments')
            ->select('group_key')
            ->selectRaw('count(*) as open_count')
            ->selectRaw('sum(case when picking_status = ? then 1 else 0 end) as batched', [PickingStatus::Batched->value])
            ->selectRaw('sum(case when picking_status = ? then 1 else 0 end) as picked', [PickingStatus::Picked->value])
            ->selectRaw('sum(case when date(ship_by) < ? then 1 else 0 end) as past_ship_by', [$today])
            ->selectRaw('sum(case when date(ship_by) = ? then 1 else 0 end) as due_today', [$today])
            ->selectRaw('min(waiting_since) as oldest')
            ->selectRaw('max(case when waiting_rank = 1 then id end) as oldest_id')
            ->groupBy('group_key')
            ->get();

        $records = $grouping->records()
            ->whereKey($groups->pluck('group_key')->filter()->all())
            ->get(['id', 'name', 'active'])
            ->keyBy(fn (Model $record): int => (int) $record->getKey());

        $pending = $picking ? $this->pickBatches->pendingCounts($column) : null;
        $toPrint = $packSlips ? $this->packSlips->notPrintedCounts($column) : null;

        $rows = $groups->map(function (object $group) use ($grouping, $records, $pending, $toPrint, $timezone): OpenShipmentsBreakdownRow {
            $recordId = $group->group_key === null ? null : (int) $group->group_key;
            $key = $recordId ?? '';
            $record = $recordId === null ? null : $records->get($recordId);

            return new OpenShipmentsBreakdownRow(
                recordId: $recordId,
                name: $recordId === null ? $grouping->noneLabel() : (string) $record?->getAttribute('name'),
                inactive: $record !== null && ! $record->getAttribute('active'),
                open: (int) $group->open_count,
                pending: $pending === null ? null : ($pending[$key] ?? 0),
                batched: (int) $group->batched,
                picked: (int) $group->picked,
                toPrint: $toPrint === null ? null : ($toPrint[$key] ?? 0),
                pastShipBy: (int) $group->past_ship_by,
                dueToday: (int) $group->due_today,
                oldestWaitingAt: $group->oldest === null
                    ? null
                    : CarbonImmutable::parse($group->oldest, config('app.timezone'))->setTimezone($timezone),
                oldestShipmentId: $group->oldest_id === null ? null : (int) $group->oldest_id,
            );
        })->all();

        usort($rows, fn (OpenShipmentsBreakdownRow $a, OpenShipmentsBreakdownRow $b): int => [$b->pastShipBy, $b->dueToday, $b->open] <=> [$a->pastShipBy, $a->dueToday, $a->open]
            ?: strnatcasecmp($a->name, $b->name));

        return $rows;
    }
}
