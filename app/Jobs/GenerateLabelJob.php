<?php

namespace App\Jobs;

use App\Contracts\PackageShippingWorkflow;
use App\DataTransferObjects\PackageShipping\PackageAutoShippingRequest;
use App\Enums\LabelBatchItemStatus;
use App\Enums\PackageStatus;
use App\Listeners\FailQueuedJobOnFatalError;
use App\Models\LabelBatchItem;
use App\Services\BatchLabelService;
use App\Services\PackageShipping\PurchaseLock;
use App\Services\PostageSources\OfferStore;
use Closure;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

class GenerateLabelJob implements ShouldQueue
{
    use Batchable, Queueable;

    /**
     * One attempt. `handle()` catches every exception, so a second attempt is
     * only ever reached after the process died mid-purchase — a fatal error,
     * a timeout, a kill — when the carrier may already have sold the label.
     * Buying again then risks a second one (`import-memory/02`).
     */
    public int $tries = 1;

    /**
     * Long enough for concurrent multi-carrier rating (up to 3 tries at the
     * 15-second `carrier_api_timeout`, plus backoff) followed by one label
     * purchase attempt; kept below the Redis queue's 90-second `retry_after`
     * so a running purchase is never handed out twice.
     */
    public int $timeout = 75;

    /**
     * The queue a label batch runs on, served by its own worker so a batch of hundreds
     * neither waits behind other jobs nor holds them up (`capacity-audit/06`).
     */
    public const string QUEUE = 'labels';

    public function __construct(
        public int $labelBatchItemId,
        public string $labelFormat,
        public ?int $labelDpi,
        public bool $hasReportPrinter = false,
    ) {
        $this->onQueue(self::QUEUE);
    }

    public function handle(): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $item = LabelBatchItem::find($this->labelBatchItemId);

        if (! $item) {
            return;
        }

        $item->update(['status' => LabelBatchItemStatus::Processing]);

        try {
            $result = app(PackageShippingWorkflow::class)->autoShip(
                $item->package,
                new PackageAutoShippingRequest(
                    labelFormat: $this->labelFormat,
                    labelDpi: $this->labelDpi,
                    userId: $item->labelBatch->user_id,
                    cleanupOnFailure: false,
                    hasReportPrinter: $this->hasReportPrinter,
                    fromBatch: true,
                    labelBatchId: $item->label_batch_id,
                ),
            );

            if ($result->success && $result->response) {
                $response = $result->response;

                // Settled together with the batch's counts; see settle().
                $this->settle($item, [
                    'status' => LabelBatchItemStatus::Success->value,
                    'tracking_number' => $response->trackingNumber,
                    'carrier' => $response->carrier,
                    'service' => $response->service,
                    'cost' => $response->cost,
                ], function () use ($item, $response): void {
                    $item->labelBatch->increment('successful_shipments');
                    $item->labelBatch->increment('total_cost', $response->cost ?? 0);
                });
            } else {
                $this->handleFailure($item, $result->summaryMessage());
            }
        } catch (Throwable $e) {
            report($e);

            $this->handleFailure($item, 'An unexpected error stopped this label. Try it from the Ship page.');
        }
    }

    /**
     * Record the Package as failed in its batch when the job died rather than
     * returned: a fatal error (through {@see FailQueuedJobOnFatalError}), a
     * timeout, or a worker killed mid-purchase and found on the next reserve.
     */
    public function failed(?Throwable $exception): void
    {
        $item = LabelBatchItem::query()
            ->whereKey($this->labelBatchItemId)
            ->whereNotIn('status', [LabelBatchItemStatus::Success, LabelBatchItemStatus::Failed])
            ->first();

        if (! $item) {
            return;
        }

        $this->handleFailure($item, 'This label stopped before it finished. Try it from the Ship page.');

        // The bus batch's `finally` already ran, before this item was
        // recorded; if it was the last one, finishing the batch is on us.
        app(BatchLabelService::class)->finishIfSettled($item->labelBatch);
    }

    private function handleFailure(LabelBatchItem $item, string $errorMessage): void
    {
        $package = $item->package;

        if ($package) {
            $lock = PurchaseLock::for($package);

            if (! $lock->get()) {
                // Another worker still holds this package's purchase lock, so a
                // purchase is in flight. Leave the package and its offer intact
                // so the Ship page can settle it before anything is bought again.
                $errorMessage .= ' A label may already exist for this package: open it on the Ship page, which checks with the carrier before buying again.';
            } else {
                try {
                    $freshPackage = $package->fresh();

                    // A purchase that never reported back may have bought a label, and the
                    // offer recording it cascades with the package. Keep both, so the
                    // shipment stays out of the next batch and the Ship page asks the
                    // carrier before anything is bought again (`project-review/01`).
                    if ($freshPackage && app(OfferStore::class)->hasUnresolvedPurchase($freshPackage)) {
                        $errorMessage .= ' A label may already exist for this package: open it on the Ship page, which checks with the carrier before buying again.';
                    } elseif ($freshPackage && $freshPackage->status !== PackageStatus::Shipped) {
                        // Clean up the unshipped package
                        $freshPackage->packageItems()->delete();
                        $freshPackage->delete();
                        $item->update(['package_id' => null]);
                    }
                } finally {
                    $lock->release();
                }
            }
        }

        $this->settle($item, [
            'status' => LabelBatchItemStatus::Failed->value,
            'error_message' => $errorMessage,
        ], function () use ($item): void {
            $item->labelBatch->increment('failed_shipments');
        });
    }

    /**
     * Atomically claim an item's transition from unsettled to settled and write
     * its batch's counts in one transaction. {@see BatchLabelService::finishIfSettled()}
     * finishes the batch once no item is left unsettled, possibly from another
     * worker; claiming the transition conditionally also prevents double-counting
     * if handle() and failed() ever race.
     *
     * @param  array<string, mixed>  $attributes
     * @param  Closure(): void  $batchWrites
     */
    private function settle(LabelBatchItem $item, array $attributes, Closure $batchWrites): void
    {
        DB::transaction(function () use ($item, $attributes, $batchWrites): void {
            $claimed = LabelBatchItem::query()
                ->whereKey($item->id)
                ->whereNotIn('status', [
                    LabelBatchItemStatus::Success->value,
                    LabelBatchItemStatus::Failed->value,
                ])
                ->update($attributes);

            if ($claimed !== 1) {
                return;
            }

            $batchWrites();
        });
    }
}
