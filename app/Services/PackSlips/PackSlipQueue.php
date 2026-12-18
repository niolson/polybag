<?php

namespace App\Services\PackSlips;

use App\DataTransferObjects\PackSlips\PackSlipRun;
use App\DataTransferObjects\WaveFilters;
use App\DataTransferObjects\WaveHoldCounts;
use App\Enums\PackSlipQueueTab;
use App\Enums\PickBatchStatus;
use App\Enums\ShipmentStatus;
use App\Models\PickBatch;
use App\Models\PickBatchShipment;
use App\Models\Shipment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Which open Shipments still need a pack slip, and in what order.
 *
 * Selection is in work order across all Clients (see `Shipment::scopeInWorkOrder()`),
 * the same order pick batches are generated in. Once chosen, a run is grouped
 * by Client for the paper. The Print Pack Slips page, "Print next N",
 * "Print selected", Reprint and View all go through here, so they cannot disagree.
 */
class PackSlipQueue
{
    /**
     * Open Shipments never printed or whose slip is out of date, outside any
     * in-progress pick batch, in work order.
     *
     * @return Builder<Shipment>
     */
    public function notPrinted(WaveFilters $filters = new WaveFilters): Builder
    {
        return $this->tab(PackSlipQueueTab::NotPrinted, $filters);
    }

    /**
     * Open Shipments whose latest slip is current, outside any in-progress pick
     * batch, most recently printed first, so a jammed run is at the top to reprint.
     *
     * @return Builder<Shipment>
     */
    public function printed(WaveFilters $filters = new WaveFilters): Builder
    {
        return $this->tab(PackSlipQueueTab::Printed, $filters);
    }

    /**
     * The Shipments a tab of the Print Pack Slips page lists, in its order.
     *
     * @return Builder<Shipment>
     */
    public function tab(PackSlipQueueTab $tab, WaveFilters $filters = new WaveFilters): Builder
    {
        $query = $this->onTab($tab, $filters);

        return match ($tab) {
            PackSlipQueueTab::NotPrinted => $this->inQueueOrder($query),
            PackSlipQueueTab::Printed => $this->inPrintedOrder($query),
        };
    }

    /**
     * How many Shipments are waiting for a slip, per value of a Shipment column:
     * the count `notPrinted()` gives for each value's wave, in one query.
     * Shipments with no value are counted under `''`.
     *
     * @param  'client_id'|'channel_id'|'shipping_method_id'  $column
     * @return array<int|string, int>
     */
    public function notPrintedCounts(string $column): array
    {
        return $this->onTab(PackSlipQueueTab::NotPrinted, new WaveFilters)
            ->toBase()
            ->groupBy("shipments.{$column}")
            ->selectRaw("shipments.{$column} as group_key, count(*) as aggregate")
            ->pluck('aggregate', 'group_key')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();
    }

    /**
     * The IDs of the top N Shipments waiting, in work order.
     *
     * @return list<int>
     */
    public function next(int $count, WaveFilters $filters = new WaveFilters): array
    {
        return $this->notPrinted($filters)
            ->limit(max(0, $count))
            ->pluck('shipments.id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * Shipments that would be on the tab but are in an in-progress pick batch, so
     * their slips belong to the batch (with its tote codes), and those batches.
     *
     * @return array{count: int, batches: EloquentCollection<int, PickBatch>}
     */
    public function leftOffForPickBatches(
        WaveFilters $filters = new WaveFilters,
        PackSlipQueueTab $tab = PackSlipQueueTab::NotPrinted,
    ): array {
        $shipmentIds = $this->inStates($tab, $filters)
            ->whereHas('pickBatchShipments', $this->inActiveBatch(...))
            ->pluck('shipments.id');

        $batches = PickBatch::query()
            ->where('status', PickBatchStatus::InProgress)
            ->whereHas('pickBatchShipments', fn (Builder $query) => $query->whereIn('shipment_id', $shipmentIds))
            ->orderBy('id')
            ->get();

        return ['count' => $shipmentIds->count(), 'batches' => $batches];
    }

    /**
     * Shipments that would be on the tab but are kept off the floor: on hold, or
     * waiting on address validation while the gate is on. One in an in-progress
     * pick batch is not counted: its slip belongs to the batch.
     */
    public function leftOffForHolds(
        WaveFilters $filters = new WaveFilters,
        PackSlipQueueTab $tab = PackSlipQueueTab::NotPrinted,
    ): WaveHoldCounts {
        return WaveHoldCounts::among(
            $this->anyHoldInStates($tab, $filters)
                ->whereDoesntHave('pickBatchShipments', $this->inActiveBatch(...)),
        );
    }

    /**
     * The given Shipments as a run for the paper: grouped by Client in name order,
     * in work order within each Client. Shipments no longer open, or kept off the
     * floor since they were chosen, are dropped.
     *
     * @param  array<int, int>  $shipmentIds
     */
    public function run(array $shipmentIds): PackSlipRun
    {
        $shipments = $this->inQueueOrder(
            Shipment::query()
                ->whereKey($shipmentIds)
                ->where('status', ShipmentStatus::Open)
                ->readyForFloor()
        )
            ->with('client:id,name')
            ->get(['shipments.id', 'shipments.client_id']);

        $ids = $shipments
            ->groupBy(fn (Shipment $shipment): int => (int) $shipment->client_id)
            ->sortBy(fn (Collection $group): string => (string) $group->first()->client?->name, SORT_NATURAL | SORT_FLAG_CASE)
            ->flatten(1)
            ->map(fn (Shipment $shipment): int => $shipment->id)
            ->values()
            ->all();

        return new PackSlipRun($ids);
    }

    /**
     * The Shipments on a tab, unordered: in one of its states and outside any
     * in-progress pick batch.
     *
     * @return Builder<Shipment>
     */
    private function onTab(PackSlipQueueTab $tab, WaveFilters $filters): Builder
    {
        return $this->inStates($tab, $filters)
            ->whereDoesntHave('pickBatchShipments', $this->inActiveBatch(...));
    }

    /**
     * Open Shipments whose slip is in one of the tab's states, filtered, that may
     * go to the floor. A held order's slip is not printed or reprinted until a
     * person releases it.
     *
     * @return Builder<Shipment>
     */
    private function inStates(PackSlipQueueTab $tab, WaveFilters $filters): Builder
    {
        return $this->anyHoldInStates($tab, $filters)->readyForFloor();
    }

    /**
     * Open Shipments whose slip is in one of the tab's states, filtered, held or
     * not.
     *
     * @return Builder<Shipment>
     */
    private function anyHoldInStates(PackSlipQueueTab $tab, WaveFilters $filters): Builder
    {
        return Shipment::query()
            ->where('shipments.status', ShipmentStatus::Open)
            ->withPackSlipState(...$tab->states())
            ->inWave($filters);
    }

    /**
     * @param  Builder<PickBatchShipment>  $query
     */
    private function inActiveBatch(Builder $query): void
    {
        $query->whereHas('pickBatch', fn (Builder $batch) => $batch->where('status', PickBatchStatus::InProgress));
    }

    /**
     * @param  Builder<Shipment>  $query
     * @return Builder<Shipment>
     */
    private function inQueueOrder(Builder $query): Builder
    {
        return $query->inWorkOrder();
    }

    /**
     * Most recently printed first. One QZ job's Shipments share a printed time, so
     * the receipt's issue time keeps a job together, and the ID gives a stable
     * order within it.
     *
     * @param  Builder<Shipment>  $query
     * @return Builder<Shipment>
     */
    private function inPrintedOrder(Builder $query): Builder
    {
        return $query
            ->orderByDesc('shipments.pack_slip_printed_at')
            ->orderByDesc('shipments.pack_slip_receipt_issued_at')
            ->orderBy('shipments.id');
    }
}
