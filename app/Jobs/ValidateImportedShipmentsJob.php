<?php

namespace App\Jobs;

use App\Models\Shipment;
use App\Services\Validation\ScheduledAddressValidation;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Validates the addresses an import just wrote, so orders behind the
 * validation gate reach the floor in seconds rather than at the next
 * `shipments:validate` run (`shipment-holds/04`).
 *
 * Kept small, because one Shipment can take several validator calls and the
 * `default` worker stops a job at its timeout. A job stopped partway is
 * retried, and Shipments already answered are skipped; anything still
 * unanswered after that is left to the schedule.
 */
class ValidateImportedShipmentsJob implements ShouldQueue
{
    use Queueable;

    /** Shipments per job. */
    public const CHUNK_SIZE = 10;

    public int $tries = 3;

    /** Below the Redis queue's `retry_after` (90 s), so a slow job is never run twice at once. */
    public int $timeout = 80;

    /**
     * @param  list<int>  $shipmentIds
     */
    public function __construct(
        public array $shipmentIds,
    ) {}

    /**
     * Queue validation for the given Shipments, a chunk per job.
     *
     * @param  list<int>  $shipmentIds
     */
    public static function dispatchFor(array $shipmentIds): void
    {
        foreach (array_chunk(array_values(array_unique($shipmentIds)), self::CHUNK_SIZE) as $chunk) {
            self::dispatch($chunk)->afterCommit();
        }
    }

    public function handle(ScheduledAddressValidation $validation): void
    {
        // Each is read again, with its relations, under its lock.
        foreach (Shipment::whereKey($this->shipmentIds)->get() as $shipment) {
            try {
                $validation->validate($shipment);
            } catch (Throwable $e) {
                // One bad address must not hold up the rest; the schedule retries it.
                Log::warning('Validating an imported Shipment failed; the schedule will retry it', [
                    'shipment_id' => $shipment->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
