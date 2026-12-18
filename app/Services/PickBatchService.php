<?php

namespace App\Services;

use App\DataTransferObjects\PackSlips\PackSlipRun;
use App\DataTransferObjects\PickBatchPreview;
use App\DataTransferObjects\WaveFilters;
use App\DataTransferObjects\WaveHoldCounts;
use App\Enums\PickBatchStatus;
use App\Enums\PickingStatus;
use App\Enums\ShipmentStatus;
use App\Models\Location;
use App\Models\PickBatch;
use App\Models\PickBatchShipment;
use App\Models\Shipment;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PickBatchService
{
    public function __construct(private SettingsService $settings) {}

    /**
     * Create a pick batch from a pre-selected collection of shipments.
     * Silently skips any that are not open and pending picking, or that are kept
     * off the floor (on hold, or waiting on address validation behind the gate).
     *
     * @param  Collection<int, Shipment>  $shipments
     */
    public function createFromShipments(Collection $shipments, User $user, ?int $clientId = null): ?PickBatch
    {
        $shipmentIds = $shipments->pluck('id')->filter()->values();

        if ($shipmentIds->isEmpty()) {
            return null;
        }

        return DB::transaction(function () use ($shipmentIds, $user, $clientId) {
            $eligible = Shipment::query()
                ->whereKey($shipmentIds)
                ->where('picking_status', PickingStatus::Pending)
                ->where('status', ShipmentStatus::Open)
                ->readyForFloor()
                ->when($clientId, fn ($query) => $query->where('client_id', $clientId))
                ->lockForUpdate()
                ->get()
                ->sortBy(fn (Shipment $shipment) => $shipmentIds->search($shipment->id))
                ->values();

            if ($eligible->isEmpty()) {
                return null;
            }

            $resolvedClientId = $this->resolveClientIdForBatch($eligible, $clientId);

            $batch = PickBatch::create([
                'user_id' => $user->id,
                'client_id' => $resolvedClientId,
                'status' => PickBatchStatus::InProgress,
                'total_shipments' => $eligible->count(),
            ]);

            $picksToTotes = $this->picksToTotes();

            foreach ($eligible as $index => $shipment) {
                PickBatchShipment::create([
                    'pick_batch_id' => $batch->id,
                    'shipment_id' => $shipment->id,
                    'tote_code' => $picksToTotes ? sprintf('T%02d', $index + 1) : null,
                ]);
            }

            Shipment::whereKey($eligible->pluck('id'))
                ->update(['picking_status' => PickingStatus::Batched]);

            return $batch;
        });
    }

    /**
     * Whether new batches assign each Shipment a labeled tote. Off, a batch has no
     * tote codes and its summary names each Shipment by its reference instead.
     */
    public function picksToTotes(): bool
    {
        return (bool) $this->settings->get('pick_to_tote_enabled', true);
    }

    /**
     * Auto-generate a pick batch by selecting up to $batchSize pending shipments
     * in the wave, in work order (see `Shipment::scopeInWorkOrder()`). Tote codes
     * follow that order, so `T01` is the most urgent.
     */
    public function autoGenerate(int $batchSize, WaveFilters $filters, User $user): ?PickBatch
    {
        $shipments = $this->pendingInWave($filters)
            ->inWorkOrder()
            ->limit($batchSize)
            ->get();

        return $this->createFromShipments($shipments, $user, $filters->clientId);
    }

    /**
     * What a batch generated now from the wave would draw on: every pending
     * Shipment in it, how many are past their ship-by date or due today, the
     * oldest order time, in the default location's timezone, and how many it
     * leaves off on hold or awaiting address validation.
     */
    public function preview(WaveFilters $filters): PickBatchPreview
    {
        $today = now(Location::timezone())->toDateString();

        $row = $this->pendingInWave($filters)
            ->toBase()
            ->selectRaw('count(*) as matching')
            ->selectRaw('coalesce(sum(case when date(shipments.ship_by) < ? then 1 else 0 end), 0) as past_ship_by', [$today])
            ->selectRaw('coalesce(sum(case when date(shipments.ship_by) = ? then 1 else 0 end), 0) as due_today', [$today])
            ->selectRaw('min(coalesce(shipments.ordered_at, shipments.created_at)) as oldest')
            ->first();

        return new PickBatchPreview(
            matching: (int) $row->matching,
            pastShipBy: (int) $row->past_ship_by,
            dueToday: (int) $row->due_today,
            oldestOrderedAt: $row->oldest === null
                ? null
                : CarbonImmutable::parse($row->oldest, config('app.timezone'))->setTimezone(Location::timezone()),
            leftOff: WaveHoldCounts::among($this->pendingInWaveAnyHold($filters)),
        );
    }

    /**
     * How many Shipments a batch could draw on, per value of a Shipment column:
     * the count `preview()` gives for each value's wave, in one query. Shipments
     * with no value are counted under `''`.
     *
     * @param  'client_id'|'channel_id'|'shipping_method_id'  $column
     * @return array<int|string, int>
     */
    public function pendingCounts(string $column): array
    {
        return $this->pendingInWave(new WaveFilters)
            ->toBase()
            ->groupBy("shipments.{$column}")
            ->selectRaw("shipments.{$column} as group_key, count(*) as aggregate")
            ->pluck('aggregate', 'group_key')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();
    }

    /**
     * Open Shipments pending picking in the wave that may go to the floor.
     *
     * @return Builder<Shipment>
     */
    private function pendingInWave(WaveFilters $filters): Builder
    {
        return $this->pendingInWaveAnyHold($filters)->readyForFloor();
    }

    /**
     * Open Shipments pending picking in the wave, held or not.
     *
     * @return Builder<Shipment>
     */
    private function pendingInWaveAnyHold(WaveFilters $filters): Builder
    {
        return Shipment::query()
            ->where('shipments.picking_status', PickingStatus::Pending)
            ->where('shipments.status', ShipmentStatus::Open)
            ->inWave($filters);
    }

    /**
     * @param  Collection<int, Shipment>  $eligible
     */
    private function resolveClientIdForBatch(Collection $eligible, ?int $clientId): int
    {
        if ($clientId !== null) {
            return $clientId;
        }

        $clientIds = $eligible->pluck('client_id')->filter()->unique()->values();

        if ($clientIds->count() !== 1) {
            throw new DomainException('Pick batches can only include shipments for one client.');
        }

        return (int) $clientIds->first();
    }

    /**
     * Cancel a pick batch and return its shipments to pending.
     */
    public function cancel(PickBatch $batch): void
    {
        if ($batch->isComplete()) {
            return;
        }

        DB::transaction(function () use ($batch): void {
            $shipmentIds = $batch->pickBatchShipments()->pluck('shipment_id');

            Shipment::whereIn('id', $shipmentIds)
                ->update(['picking_status' => PickingStatus::Pending]);

            $batch->update(['status' => PickBatchStatus::Cancelled]);
        });
    }

    /**
     * Remove a shipment from any in-progress pick batches, e.g. when it ships
     * before being picked, so pickers don't pull items for a completed order.
     * Batches left with no unpicked shipments are completed; emptied batches
     * are cancelled.
     */
    public function removeFromActiveBatches(Shipment $shipment): void
    {
        $pivots = PickBatchShipment::query()
            ->where('shipment_id', $shipment->id)
            ->whereNull('picked_at')
            ->whereHas('pickBatch', fn ($query) => $query->where('status', PickBatchStatus::InProgress))
            ->with('pickBatch')
            ->get();

        if ($pivots->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($shipment, $pivots): void {
            foreach ($pivots as $pivot) {
                $batch = $pivot->pickBatch;

                $pivot->delete();
                $batch->decrement('total_shipments');

                if ($batch->pickBatchShipments()->doesntExist()) {
                    $batch->update(['status' => PickBatchStatus::Cancelled]);
                } elseif ($batch->pickBatchShipments()->whereNull('picked_at')->doesntExist()) {
                    $this->complete($batch);
                }
            }

            if ($shipment->refresh()->picking_status === PickingStatus::Batched) {
                $shipment->update(['picking_status' => PickingStatus::Pending]);
            }
        });
    }

    /**
     * The batch's pack slips, in tote order, each carrying its tote code.
     */
    public function packSlipRun(PickBatch $batch): PackSlipRun
    {
        $rows = $batch->pickBatchShipments()
            ->whereNotNull('shipment_id')
            ->orderBy('id')
            ->get(['id', 'shipment_id', 'tote_code'])
            ->sortBy('tote_code', SORT_NATURAL)
            ->values();

        return new PackSlipRun(
            shipmentIds: $rows->pluck('shipment_id')->map(fn (mixed $id): int => (int) $id)->unique()->values()->all(),
            toteCodes: $rows->filter(fn (PickBatchShipment $row): bool => filled($row->tote_code))
                ->mapWithKeys(fn (PickBatchShipment $row): array => [(int) $row->shipment_id => (string) $row->tote_code])
                ->all(),
            title: "Pack Slips — Batch #{$batch->id}",
        );
    }

    /**
     * Everything the picking summary view needs: the batch, its rows, and which
     * optional columns to print. The last column lists totes when the batch was
     * picked to totes, and Shipment references when it was not.
     *
     * @return array{pickBatch: PickBatch, rows: array<int, array<string, mixed>>, columns: array{bin: bool, sku: bool, barcode: bool, totes: bool}}
     */
    public function summaryViewData(PickBatch $batch): array
    {
        return [
            'pickBatch' => $batch,
            'rows' => $this->summaryRows($batch),
            'columns' => [
                'bin' => (bool) $this->settings->get('pick_summary_show_bin', false),
                'sku' => (bool) $this->settings->get('pick_summary_show_sku', true),
                'barcode' => (bool) $this->settings->get('pick_summary_show_barcode', false),
                'totes' => $batch->pickBatchShipments()->whereNotNull('tote_code')->exists(),
            ],
        ];
    }

    /**
     * Build the aggregated product rows for the picking summary document.
     *
     * `totes` is a map of tote_code => quantity for that product in that tote,
     * sorted naturally by tote code. `orders` lists each Shipment's reference and
     * quantity for that product, in batch order.
     *
     * @return array<int, array{bin_location: string|null, sku: string, barcode: string|null, product_name: string, quantity: int, totes: array<string, int>, orders: array<int, array{reference: string, quantity: int}>}>
     */
    public function summaryRows(PickBatch $batch): array
    {
        $batch->load(['pickBatchShipments' => fn ($query) => $query->orderBy('id'), 'pickBatchShipments.shipment.shipmentItems.product']);

        $rows = collect();

        foreach ($batch->pickBatchShipments as $pivot) {
            $toteCode = $pivot->tote_code ?? '';
            $shipmentId = (int) $pivot->shipment_id;

            foreach ($pivot->shipment->shipmentItems as $item) {
                $row = $rows->get($item->product_id) ?? [
                    'bin_location' => $item->product?->bin_location,
                    'sku' => $item->product?->sku ?? '—',
                    'barcode' => $item->product?->barcode,
                    'product_name' => $item->product?->name ?? '—',
                    'quantity' => 0,
                    'totes' => [],
                    'orders' => [],
                ];

                $row['quantity'] += $item->quantity;
                $row['totes'][$toteCode] = ($row['totes'][$toteCode] ?? 0) + $item->quantity;
                $row['orders'][$shipmentId] ??= [
                    'reference' => $pivot->shipment->shipment_reference ?? (string) $shipmentId,
                    'quantity' => 0,
                ];
                $row['orders'][$shipmentId]['quantity'] += $item->quantity;

                $rows->put($item->product_id, $row);
            }
        }

        $rows = $rows->map(function (array $row): array {
            uksort($row['totes'], fn ($a, $b): int => strnatcasecmp($a, $b));
            $row['orders'] = array_values($row['orders']);

            return $row;
        });

        $located = $rows->filter(fn ($r): bool => filled($r['bin_location']))->values();
        $unlocated = $rows->filter(fn ($r): bool => blank($r['bin_location']))->values();

        $locatedArray = $located->toArray();
        usort($locatedArray, fn (array $a, array $b): int => strnatcasecmp($a['bin_location'], $b['bin_location']));

        $unlocatedArray = $unlocated->toArray();
        usort($unlocatedArray, fn (array $a, array $b): int => strcasecmp($a['product_name'], $b['product_name']));

        return array_merge($locatedArray, $unlocatedArray);
    }

    /**
     * Mark all shipments in a batch as picked and complete the batch.
     */
    public function complete(PickBatch $batch): void
    {
        DB::transaction(function () use ($batch): void {
            $now = now();
            $shipmentIds = $batch->pickBatchShipments()->pluck('shipment_id');

            $batch->pickBatchShipments()
                ->whereNull('picked_at')
                ->update(['picked_at' => $now]);

            Shipment::whereKey($shipmentIds)
                ->update(['picking_status' => PickingStatus::Picked]);

            $batch->update([
                'status' => PickBatchStatus::Completed,
                'completed_at' => $now,
            ]);
        });
    }
}
