<?php

namespace App\Services\ShipmentImport;

use App\Enums\Role;
use App\Events\ImportCompleted;
use App\Models\DataSource;
use App\Models\User;
use App\Notifications\ImportCompleted as ImportCompletedNotification;
use Illuminate\Support\Facades\Log;

class ImportRunRecorder
{
    /** @var array<string, int> */
    private array $stats = [
        'shipments_created' => 0,
        'shipments_updated' => 0,
        'shipments_skipped' => 0,
        'items_created' => 0,
        'items_updated' => 0,
        'products_created' => 0,
        'products_updated' => 0,
        'shipments_exported' => 0,
        'shipments_closed' => 0,
    ];

    /** @var array<int, string> */
    private array $errors = [];

    public function __construct(
        private readonly string $sourceName,
    ) {}

    public static function forRecord(DataSource $record): self
    {
        return new self($record->name);
    }

    public function configurationFailed(string $message, float $duration): ImportResult
    {
        $message = mb_scrub($message, 'UTF-8');
        $this->log('error', 'Import configuration failed', ['error' => $message]);

        $this->notifyAdmins(new ImportCompletedNotification([], $this->sourceName, [$message]));

        return new ImportResult(errors: [$message], duration: $duration);
    }

    public function started(int $shipmentCount): void
    {
        $this->log('info', "Starting import from {$this->sourceName}", [
            'shipment_count' => $shipmentCount,
            ...self::memoryContext(),
        ]);
    }

    /**
     * Peak memory of this run so far, against the limit in force: at
     * `started()`, what the read before any write cost (the whole set, or a
     * paged source's identities). The import resets PHP's peak when it
     * starts, so an earlier job in the same worker does not count.
     *
     * @return array{peak_memory_mb: float, memory_limit: string}
     */
    public static function memoryContext(): array
    {
        return [
            'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
            'memory_limit' => (string) ini_get('memory_limit'),
        ];
    }

    /**
     * @param  array<string, int>  $stats
     */
    public function addStats(array $stats): void
    {
        foreach ($stats as $key => $value) {
            $this->stats[$key] += $value;
        }
    }

    public function increment(string $key): void
    {
        $this->stats[$key]++;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function addError(string $message, array $context = [], string $level = 'warning'): void
    {
        // Kept in a notification, which cannot hold text that is not valid UTF-8.
        $message = mb_scrub($message, 'UTF-8');
        $this->errors[] = $message;

        $this->log($level, $message, $context);
    }

    /**
     * What an exception tells an operator. A database error carries SQL, so it
     * is named, not quoted; the full text is in the log context.
     */
    public static function reasonFor(\Throwable $exception): string
    {
        return $exception instanceof \PDOException
            ? 'a database error stopped it. See the log for details.'
            : $exception->getMessage();
    }

    public function recordImportError(array $data, \Exception $exception): void
    {
        $label = SourceRecordId::labelFor($data);

        $this->addError(
            "Error importing shipment {$label}: ".self::reasonFor($exception),
            [
                'shipment_reference' => $label,
                'error' => $exception->getMessage(),
            ],
            'error',
        );
    }

    /**
     * An order refused for a value its column cannot store, by the reason
     * alone: the exception's text quotes the customer's address.
     *
     * @param  array<string, mixed>  $data
     */
    public function recordUnstorableOrder(array $data, string $reason): void
    {
        $label = SourceRecordId::labelFor($data);

        $this->addError("Error importing shipment {$label}: {$reason}", ['shipment_reference' => $label], 'error');
    }

    public function recordSourceExportFailure(string $sourceRecordId, array $data, \Exception $exception): void
    {
        $this->addError(
            "Error marking shipment {$sourceRecordId} as exported: ".self::reasonFor($exception),
            [
                'shipment_reference' => $data['shipment_reference'] ?? $sourceRecordId,
                'source_record_id' => $sourceRecordId,
                'error' => $exception->getMessage(),
            ],
        );
    }

    public function completed(float $duration): ImportResult
    {
        $this->log('info', 'Import completed', array_merge($this->stats, ['duration' => $duration], self::memoryContext()));

        ImportCompleted::dispatch($this->stats, $this->sourceName);

        if ($this->errors !== []) {
            $this->notifyAdmins(
                new ImportCompletedNotification($this->stats, $this->sourceName, $this->errors)
            );
        }

        return new ImportResult(
            shipmentsCreated: $this->stats['shipments_created'],
            shipmentsUpdated: $this->stats['shipments_updated'],
            shipmentsSkipped: $this->stats['shipments_skipped'],
            itemsCreated: $this->stats['items_created'],
            itemsUpdated: $this->stats['items_updated'],
            productsCreated: $this->stats['products_created'],
            productsUpdated: $this->stats['products_updated'],
            shipmentsExported: $this->stats['shipments_exported'],
            shipmentsClosed: $this->stats['shipments_closed'],
            errors: $this->errors,
            duration: $duration
        );
    }

    private function log(string $level, string $message, array $context = []): void
    {
        $channel = config('shipment-import.logging.channel', 'stack');
        Log::channel($channel)->log($level, $message, $context);
    }

    private function notifyAdmins(ImportCompletedNotification $notification): void
    {
        User::where('role', Role::Admin)->where('active', true)->get()
            ->each->notify($notification);
    }
}
