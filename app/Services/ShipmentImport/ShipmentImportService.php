<?php

namespace App\Services\ShipmentImport;

use App\Contracts\ClosesRecordsClosedAtSource;
use App\Contracts\DataSourceInterface;
use App\Contracts\ReadsInPages;
use App\Contracts\ReconcilesSupersededRecords;
use App\Enums\AuditAction;
use App\Jobs\ValidateImportedShipmentsJob;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\DataSource;
use App\Models\Shipment;
use App\Services\AddressReferenceService;
use App\Services\Audit\ShipmentAuditDiff;
use Generator;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Exceptions\MathException;
use Illuminate\Support\Facades\DB;

class ShipmentImportService
{
    /** @var array<string, Client|null> */
    private array $clientsByImportName = [];

    /**
     * Shipments this run gave a new or changed address that waits on validation.
     *
     * @var list<int>
     */
    private array $awaitingValidationIds = [];

    /**
     * The IDs that more than one order of this run has.
     *
     * @var array<array-key, true>
     */
    private array $sharedRecordIds = [];

    public function __construct(
        private readonly DataSourceInterface $source,
        private readonly ImportReferenceResolver $references,
        private readonly ShipmentRowPreparer $rowPreparer,
        private readonly ShipmentBatchWriter $batchWriter,
        private readonly ShipmentItemImporter $itemImporter,
        private readonly ImportRunRecorder $runRecorder,
        private readonly DataSource $importSource,
        private readonly DataSourceLocationResolver $locationResolver,
        private readonly StoredOrderCheck $storedOrders,
    ) {}

    /**
     * Build a service with an explicit driver instance and record.
     * Callers must supply a real DataSource record — no auto-creation.
     */
    public static function forSource(DataSourceInterface $source, DataSource $record): self
    {
        $references = app(ImportReferenceResolver::class);

        return new self(
            source: $source,
            references: $references,
            rowPreparer: new ShipmentRowPreparer(app(AddressReferenceService::class), $references),
            batchWriter: app(ShipmentBatchWriter::class),
            itemImporter: new ShipmentItemImporter($references),
            runRecorder: ImportRunRecorder::forRecord($record),
            importSource: $record,
            locationResolver: app(DataSourceLocationResolver::class),
            storedOrders: app(StoredOrderCheck::class),
        );
    }

    /**
     * Build a service directly from an DataSource DB record.
     */
    /**
     * @param  array<string, mixed>  $sourceOverrides
     */
    public static function forRecord(DataSource $record, array $sourceOverrides = []): self
    {
        $source = app(DataSourceFactory::class)->make($record, $sourceOverrides);
        $references = app(ImportReferenceResolver::class);

        return new self(
            source: $source,
            references: $references,
            rowPreparer: new ShipmentRowPreparer(app(AddressReferenceService::class), $references),
            batchWriter: app(ShipmentBatchWriter::class),
            itemImporter: new ShipmentItemImporter($references),
            runRecorder: ImportRunRecorder::forRecord($record),
            importSource: $record,
            locationResolver: app(DataSourceLocationResolver::class),
            storedOrders: app(StoredOrderCheck::class),
        );
    }

    /**
     * Run the import process
     */
    public function import(): ImportResult
    {
        $this->applyMemoryLimit();
        memory_reset_peak_usage();

        $startTime = microtime(true);

        try {
            $this->source->validateConfiguration();
        } catch (\Exception $e) {
            return $this->runRecorder->configurationFailed($e->getMessage(), microtime(true) - $startTime);
        }

        $this->references->warm($this->importSource->client);

        try {
            if ($this->source instanceof ReadsInPages) {
                $fetched = $this->source->fetchIdentities();
                $pages = $this->source->fetchShipmentPages();
            } else {
                $fetched = $this->source->fetchShipments();
                $pages = [$fetched];
            }
        } catch (\Exception $e) {
            return $this->runRecorder->configurationFailed($e->getMessage(), microtime(true) - $startTime);
        }

        $this->runRecorder->started($fetched->count());
        $this->refuseSharedRecordIds($fetched);

        if ($this->source instanceof ReconcilesSupersededRecords) {
            $this->reconcileSupersededRecords($this->source, $fetched);
        }

        try {
            $readCompleted = Shipment::withoutSyncingToSearch(fn (): bool => $this->writePages($pages));

            if ($readCompleted && $this->source instanceof ClosesRecordsClosedAtSource) {
                $this->closeRecordsClosedAtSource($this->source, $fetched);
            }
        } finally {
            // Even if a later batch aborts the run, any Shipments already
            // committed still get queued for immediate validation.
            ValidateImportedShipmentsJob::dispatchFor($this->awaitingValidationIds);
            $this->awaitingValidationIds = [];
        }

        return $this->runRecorder->completed(microtime(true) - $startTime);
    }

    /**
     * Refuse every order whose ID a different order in this run also has, since
     * one would replace the other (`import-bad-record-ids/06`). A row repeated
     * is one order. An ID reused in a later run is not caught: a changed
     * reference may be the same order, renamed.
     *
     * Checked over the whole run before anything is written. A paged source is
     * checked by the {@see SourceRecordId}s it gives as identities; Shopify's
     * identities are unique already.
     *
     * @param  Collection<int, mixed>  $fetched  every row fetched, or a paged source's identities
     */
    private function refuseSharedRecordIds(Collection $fetched): void
    {
        $firsts = [];
        $shared = [];

        foreach ($fetched as $record) {
            $record = is_array($record) ? SourceRecordId::from($record) : $record;

            if (! $record instanceof SourceRecordId || $record->id === null) {
                continue;
            }

            $first = $firsts[$record->id] ??= $record;

            if (! $first->isSameOrderAs($record)) {
                $shared[$record->id][$first->label()] = true;
                $shared[$record->id][$record->label()] = true;
            }
        }

        foreach ($shared as $id => $labels) {
            $named = implode(', ', array_slice(array_keys($labels), 0, 5));
            $more = count($labels) > 5 ? ' and '.(count($labels) - 5).' more' : '';

            $this->runRecorder->addError(
                "Different orders share the record ID '{$id}', so none of them were imported: {$named}{$more}. Map source_record_id to an ID that is different for every order, across all clients.",
                ['source_record_id' => (string) $id, 'orders' => count($labels)],
                'error',
            );
        }

        $this->sharedRecordIds = array_fill_keys(array_keys($shared), true);
    }

    /**
     * Write each page in batches, reading the next only once the last is
     * written, so the run holds one page of rows at a time.
     *
     * A page that cannot be read stops the run's reading. What was written
     * stays, the error is recorded, and the rest waits for the next run.
     *
     * @param  iterable<int, Collection<int, array<string, mixed>>>  $pages
     * @return bool whether every page was read
     */
    private function writePages(iterable $pages): bool
    {
        $batchSize = config('shipment-import.behavior.batch_size', 100);
        $pages = (fn (): Generator => yield from $pages)();

        $advance = false;

        while (true) {
            // Only the read is caught here: a failed write is not a failed read.
            try {
                if ($advance) {
                    $pages->next();
                }

                if (! $pages->valid()) {
                    return true;
                }

                $page = $pages->current();
            } catch (\Exception $e) {
                $this->runRecorder->addError(
                    'The source stopped answering partway through the read; what was read is imported and the rest waits for the next run: '.ImportRunRecorder::reasonFor($e),
                    ['error' => $e->getMessage()],
                    'error',
                );

                return false;
            }

            $page->chunk($batchSize)->each($this->importBatch(...));

            // Let go before the next is read, so the source's next yield frees it.
            unset($page);
            $advance = true;
        }
    }

    /**
     * Set the run's memory limit, whatever the worker was started with, so an
     * import is held to the same ceiling under `queue:listen` in development
     * (whose child workers get no `-d` flags) as under the Docker worker.
     *
     * Not restored afterwards: lowering the limit below what the process still
     * holds throws, and the source's caches outlive this method. A worker that
     * runs imports keeps the import limit.
     */
    private function applyMemoryLimit(): void
    {
        $limit = config('shipment-import.behavior.memory_limit');

        if (filled($limit)) {
            ini_set('memory_limit', (string) $limit);
        }
    }

    /**
     * Close the Shipments whose orders the source closed after they left the
     * feed (`order-reconciliation` decision 2). After the writes, so a row
     * this run fetched is never mistaken for one that left, and outside
     * `withoutSyncingToSearch()`, so a source's tracking number is searchable.
     *
     * Like {@see reconcileSupersededRecords()}, a failure is recorded and the
     * run completes: the Shipments wait for the next run.
     *
     * @param  Collection<int, mixed>  $shipments  every row fetched, or a paged source's identities
     */
    private function closeRecordsClosedAtSource(ClosesRecordsClosedAtSource $source, Collection $shipments): void
    {
        try {
            $result = $source->closeRecordsClosedAtSource($this->importSource, $shipments);
        } catch (\Exception $e) {
            $this->runRecorder->addError('Could not check whether the source closed any open shipment: '.ImportRunRecorder::reasonFor($e), ['error' => $e->getMessage()]);

            return;
        }

        $this->runRecorder->addStats(['shipments_closed' => $result->closed]);

        foreach ($result->errors as $error) {
            $this->runRecorder->addError($error);
        }
    }

    /**
     * Give a source that re-keys its records the chance to re-point the
     * shipments it already owns, before the batch write keys off the new
     * identifier and imports them a second time.
     *
     * Run against the whole fetched set, never a chunk or a page: whether the
     * record a shipment names is still on offer cannot be answered from part
     * of it. A source that reads in pages is given its identities.
     *
     * A failure here is recorded and the import carries on. The cost of not
     * reconciling is a duplicate shipment, which a packer can see and a person
     * can void; the cost of abandoning the run is every other shipment in it.
     *
     * @param  Collection<int, mixed>  $shipments  every row fetched, or a paged source's identities
     */
    private function reconcileSupersededRecords(ReconcilesSupersededRecords $source, Collection $shipments): void
    {
        try {
            // Deliberately not counted here. A re-pointed shipment is still in
            // the fetched set, so the batch write below reports it as the
            // update or skip it now is; counting it twice would overstate the run.
            $source->reconcileSupersededRecords($this->importSource, $shipments);
        } catch (\Exception $e) {
            $this->runRecorder->addError(
                'Could not check whether any imported record had been replaced upstream: '.ImportRunRecorder::reasonFor($e),
                ['error' => $e->getMessage()],
            );
        }
    }

    /**
     * Prepare a batch once, fast-skip unchanged or closed orders with one
     * read-only lookup, and write each new or changed order in its own short
     * transaction.
     *
     * @param  Collection<int, array<string, mixed>>  $batch
     */
    private function importBatch(Collection $batch): void
    {
        // One commit for the Audit Log rows a Database source writes, one for
        // each order's items query.
        $orders = DB::transaction(fn (): array => $this->prepareOrders($batch));

        if ($orders !== []) {
            $this->writeOrders($orders);
        }
    }

    /**
     * The batch's orders, ready to write, by record ID. One that cannot be
     * imported is reported here and left out. Runs once for each batch, since
     * it reads the items from the source and reports its errors as it goes.
     *
     * A row the source repeats for the same order collapses to its last row,
     * so the order is written and counted once.
     *
     * @param  Collection<int, array<string, mixed>>  $batch
     * @return array<array-key, array{row: array<string, mixed>, data: array<string, mixed>, items: Collection<int, array<string, mixed>>}>
     */
    private function prepareOrders(Collection $batch): array
    {
        $orders = [];
        $clientColumn = $this->importSource->settings['client_column'] ?? null;
        $itemsEnabled = $this->itemImporter->isEnabledFor($this->importSource);
        $locationResolutions = $this->locationResolver->resolveBatch(
            $this->importSource,
            $batch->pluck('source_location')->filter(fn (mixed $reference): bool => is_array($reference))->values(),
        );

        foreach ($batch as $data) {
            // Empty when the ID is unusable; the preparer refuses that row below.
            $recordId = SourceRecordId::from($data)->id ?? '';

            if (isset($this->sharedRecordIds[$recordId])) {
                continue;
            }

            try {
                if (isset($data['source_location'])) {
                    $externalLocationId = $data['source_location']['external_id'] ?? null;
                    if (blank($externalLocationId)) {
                        throw new \InvalidArgumentException('Source location is missing its external identifier.');
                    }

                    $resolution = $locationResolutions->get((string) $externalLocationId)
                        ?? throw new \InvalidArgumentException("Source location {$externalLocationId} could not be resolved.");

                    if ($resolution->ignored) {
                        $this->runRecorder->increment('shipments_skipped');

                        continue;
                    }

                    if ($resolution->error !== null) {
                        $this->runRecorder->increment('shipments_skipped');
                        $this->runRecorder->addError($resolution->error, [
                            'shipment_reference' => SourceRecordId::labelFor($data),
                            'source_location_id' => $resolution->sourceLocation->external_id,
                        ]);

                        continue;
                    }

                    $data['location_id'] = $resolution->location?->id;
                    $data['data_source_location_id'] = $resolution->sourceLocation->id;
                }

                $clientOverride = null;
                if ($clientColumn && isset($data['_client_column_value'])) {
                    $clientOverride = $this->clientByImportName((string) $data['_client_column_value']);
                }

                $prepared = $this->rowPreparer->prepare($data, $this->importSource, $clientOverride);

                if (! $prepared->isValid()) {
                    $label = SourceRecordId::labelFor($data);
                    $this->runRecorder->addError(
                        "Validation errors for shipment {$label}: ".implode(', ', $prepared->errors),
                        [
                            'shipment_reference' => $label,
                            'errors' => $prepared->errors,
                        ],
                    );

                    continue;
                }

                $attributes = $prepared->attributes;

                // Items are fetched up front so the checksum covers both the
                // shipment row and its items.
                $items = $itemsEnabled
                    ? $this->source->fetchShipmentItems($recordId)
                    : collect();
                $this->itemImporter->refuseSharedLineIds($items);

                $attributes['source_checksum'] = $this->sourceChecksum($attributes, $items);

                $orders[$recordId] = [
                    'row' => $attributes,
                    'data' => $data,
                    'items' => $items,
                ];
            } catch (\Exception $e) {
                $this->runRecorder->recordImportError($data, $e);
            }
        }

        return $orders;
    }

    /**
     * Fast-skip unchanged/closed orders with one read-only lookup, then write
     * each remaining order in its own short transaction.
     *
     * @param  non-empty-array<array-key, array{row: array<string, mixed>, data: array<string, mixed>, items: Collection<int, array<string, mixed>>}>  $orders
     */
    private function writeOrders(array $orders): void
    {
        $summaries = $this->batchWriter->existingSummaries(
            $this->importSource,
            array_map(strval(...), array_keys($orders)),
        );

        foreach ($orders as $sourceRecordId => $order) {
            $sourceRecordId = (string) $sourceRecordId;
            $summary = $summaries[$sourceRecordId] ?? null;

            if ($summary !== null && $this->batchWriter->shouldFastSkip($summary, $order['row'], $this->importSource)) {
                $this->runRecorder->increment('shipments_skipped');
                $this->markSourceRecordExported($sourceRecordId, $order['data']);

                continue;
            }

            $this->writeOrder($sourceRecordId, $order, $summary['id'] ?? null);
        }
    }

    /**
     * Write one order in its own short transaction. An unstorable value refuses
     * only this order. A deadlock or lock timeout is tried three times before
     * stopping the run, so a source's read position never moves past orders
     * that could have been written.
     *
     * @param  array{row: array<string, mixed>, data: array<string, mixed>, items: Collection<int, array<string, mixed>>}  $order
     */
    private function writeOrder(string $sourceRecordId, array $order, ?int $existingId): void
    {
        try {
            [$outcome, $itemStats, $differences] = $this->runOrderTransaction($order, $existingId);
        } catch (UniqueConstraintViolationException $e) {
            // Another writer inserted this record between our read-only
            // prefetch and the insert; lock and update that row instead.
            if ($existingId !== null) {
                throw $e;
            }

            $resolvedId = $this->batchWriter->existingIdFor($this->importSource, $sourceRecordId);

            if ($resolvedId === null) {
                throw $e;
            }

            try {
                [$outcome, $itemStats, $differences] = $this->runOrderTransaction($order, $resolvedId);
            } catch (QueryException|MathException $retryException) {
                if (! UnstorableValue::caused($retryException)) {
                    throw $retryException;
                }

                $this->runRecorder->recordUnstorableOrder($order['data'], UnstorableValue::describe($retryException, $order['items']));

                return;
            }
        } catch (QueryException|MathException $e) {
            if (! UnstorableValue::caused($e)) {
                throw $e;
            }

            $this->runRecorder->recordUnstorableOrder($order['data'], UnstorableValue::describe($e, $order['items']));

            return;
        }

        if ($outcome->awaitingValidationId !== null) {
            $this->awaitingValidationIds[] = $outcome->awaitingValidationId;
        }

        if ($outcome->isReassigned() && $outcome->shipment !== null) {
            $this->runRecorder->increment('shipments_skipped');
            $this->runRecorder->addError(
                "Shipment {$outcome->shipment->shipment_reference} was reassigned after packing began; its existing Package location was preserved.",
                ['shipment_id' => $outcome->shipment->id],
            );

            return;
        }

        $this->runRecorder->increment(match ($outcome->action) {
            ShipmentWriteOutcome::CREATED => 'shipments_created',
            ShipmentWriteOutcome::UPDATED => 'shipments_updated',
            default => 'shipments_skipped',
        });

        if ($itemStats !== []) {
            $this->runRecorder->addStats($itemStats);
        }

        foreach ($differences as $difference) {
            $this->runRecorder->addError($difference);
        }

        // A source told an order is exported may never offer it again, so this
        // follows the commit. Skipped shipments are marked too, so they stop
        // re-fetching.
        if ($outcome->shipment !== null) {
            $this->markSourceRecordExported($sourceRecordId, $order['data']);
        }
    }

    /**
     * Persist one Shipment, its items, its Audit Log entry, and its stored-order
     * check in one atomic transaction. Changes nothing outside the database, so
     * a rollback or retry undoes all of it cleanly.
     *
     * @param  array{row: array<string, mixed>, data: array<string, mixed>, items: Collection<int, array<string, mixed>>}  $order
     * @return array{ShipmentWriteOutcome, array<string, int>, list<string>}
     */
    private function runOrderTransaction(array $order, ?int $existingId): array
    {
        $itemsEnabled = $this->itemImporter->isEnabledFor($this->importSource);

        return DB::transaction(function () use ($order, $existingId, $itemsEnabled): array {
            $outcome = $this->batchWriter->persistOrder($order['row'], $order['data'], $this->importSource, $existingId);

            if (! $outcome->wasWritten() || $outcome->shipment === null) {
                return [$outcome, [], []];
            }

            $items = $this->itemImporter->import($outcome->shipment, $order['items'], $this->importSource);

            $this->auditOrder($outcome, $items->itemsChanged);

            $differences = $this->storedOrders->differencesFor(
                $outcome->shipment,
                $order,
                $itemsEnabled,
                $outcome->hasPackages,
            );

            return [$outcome, $items->stats, $differences];
        }, attempts: 3);
    }

    /**
     * Record one Audit Log row for a Shipment this order transaction imported
     * or changed (`audit-log-coverage/02`). An existing Shipment read again
     * with no change gets none. Address and contact fields are named, not valued.
     */
    private function auditOrder(ShipmentWriteOutcome $outcome, bool $itemsChanged): void
    {
        $shipment = $outcome->shipment;

        if ($shipment === null) {
            return;
        }

        $connection = $this->importSource->importAuditMetadata();

        if ($outcome->isCreated()) {
            AuditLog::record(
                AuditAction::ShipmentImported,
                $shipment,
                newValues: ['shipment_reference' => $shipment->shipment_reference],
                metadata: [...$connection, 'reason' => "Imported from {$this->importSource->name}"],
                system: true,
            );

            return;
        }

        $diff = $outcome->auditDiff;

        if ($diff === null || (ShipmentAuditDiff::isEmpty($diff) && ! $itemsChanged)) {
            return;
        }

        AuditLog::record(
            AuditAction::ShipmentUpdated,
            $shipment,
            oldValues: $diff['old'],
            newValues: $diff['new'],
            metadata: array_filter([
                ...$connection,
                'reason' => "Updated by import from {$this->importSource->name}",
                'pii_fields_changed' => $diff['pii_fields_changed'],
                'items_changed' => $itemsChanged,
            ]),
            system: true,
        );
    }

    /**
     * The Client a row's client column names, looked up once per name per run.
     */
    private function clientByImportName(string $name): ?Client
    {
        $key = strtolower(trim($name));

        if (! array_key_exists($key, $this->clientsByImportName)) {
            $this->clientsByImportName[$key] = Client::findByImportName($name);
        }

        return $this->clientsByImportName[$key];
    }

    /**
     * Stable fingerprint of a shipment's source data (row + items), used to
     * detect whether the remote record changed since the last import.
     *
     * Throws on a value it cannot encode, which refuses the order: without its
     * fingerprint, every later change would look like no change.
     *
     * @param  array<string, mixed>  $attributes
     * @param  Collection<int, array<string, mixed>>  $items
     */
    private function sourceChecksum(array $attributes, Collection $items): string
    {
        unset($attributes['source_checksum'], $attributes['_preserve_existing_fields'], $attributes['_customs_warnings']);

        return hash('sha256', json_encode([$attributes, $items->values()->all()], JSON_THROW_ON_ERROR));
    }

    /**
     * Look up a Client by name for multi-client database imports.
     * Returns null (no client scoping) when the name doesn't match any record.
     */
    private function markSourceRecordExported(string $sourceRecordId, array $data): void
    {
        try {
            if ($this->source->markExported($sourceRecordId)) {
                $this->runRecorder->increment('shipments_exported');
            }
        } catch (\Exception $e) {
            $this->runRecorder->recordSourceExportFailure($sourceRecordId, $data, $e);
        }
    }
}
