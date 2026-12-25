<?php

namespace App\Console\Commands;

use App\Contracts\AddressValidationPlan;
use App\Enums\AddressValidationOutcome;
use App\Enums\ShipmentStatus;
use App\Enums\ValidationTrigger;
use App\Models\AddressValidationAnswer;
use App\Models\Shipment;
use App\Services\Validation\ScheduledAddressValidation;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

class ValidateShipmentsCommand extends Command
{
    protected $signature = 'shipments:validate
                            {--limit= : Maximum number of shipments to validate}
                            {--dry-run : Preview what would be validated without making changes}';

    protected $description = 'Validate addresses for pending shipments no validator has answered for yet';

    /** {@see ScheduledAddressValidation::MAX_ATTEMPTS} */
    public const MAX_SCHEDULED_ATTEMPTS = ScheduledAddressValidation::MAX_ATTEMPTS;

    private ScheduledAddressValidation $scheduled;

    public function handle(AddressValidationPlan $plan, ScheduledAddressValidation $scheduled): int
    {
        $this->scheduled = $scheduled;

        if (! $this->option('dry-run')) {
            $this->stopWaitingWhereNothingWillAnswer($plan);
        }

        // A Shipment every validator has already answered for is left alone
        // until someone validates it by hand or changes its address or method.
        $due = $this->unsettled()
            ->where('validation_attempts', '<', self::MAX_SCHEDULED_ATTEMPTS)
            ->with('shippingMethod.postageSources');

        $this->warnAboutCappedShipments();

        // Outside the US a plan can name no validator: Google off and the
        // Shipment not tendered to FedEx, or a country neither supports. Such
        // a Shipment would never record an attempt, so it would be picked up
        // and reported as an outage on every run. It is left out before the
        // limit, so it can't crowd out Shipments that can be validated, and
        // candidates are read in chunks so a limit stops reading once filled.
        $unvalidatable = 0;
        $withheld = 0;
        $shipments = $due->lazyById(200)->filter(function (Shipment $shipment) use ($plan, &$unvalidatable, &$withheld): bool {
            if ($shipment->isAddressWithheld()) {
                $withheld++;

                return false;
            }

            if ($plan->validatorsFor($shipment) !== []) {
                return true;
            }

            $unvalidatable++;

            return false;
        });

        if ($limit = $this->option('limit')) {
            $shipments = $shipments->take((int) $limit);
        }

        $shipments = new EloquentCollection($shipments->values()->all());

        if ($unvalidatable > 0) {
            $this->line("Left out {$unvalidatable} shipment(s) with no address validator for their country and shipping method.");
        }

        if ($withheld > 0) {
            $this->line("Left out {$withheld} shipment(s) with a withheld address (demo).");
        }

        if ($shipments->isEmpty()) {
            $this->info('No pending shipments to validate.');

            return Command::SUCCESS;
        }

        $this->info("Found {$shipments->count()} shipment(s) to validate.");

        if ($this->option('dry-run')) {
            return $this->dryRun($shipments);
        }

        // Answer timestamps are stored to the second.
        $startedAt = now()->startOfSecond();
        $bar = $this->output->createProgressBar($shipments->count());
        $bar->start();

        $results = [
            'success' => 0,
            'unsettled' => 0,
            'errors' => 0,
            'skipped' => 0,
            'statuses' => [],
            'sources' => [],
        ];

        foreach ($shipments as $shipment) {
            try {
                // Null when the import's own validation has it, or answered it first.
                $outcome = $this->scheduled->validate($shipment);

                if ($outcome === null) {
                    $bar->advance();

                    continue;
                }

                $shipment->refresh();

                switch ($outcome) {
                    case AddressValidationOutcome::Settled:
                        $results['success']++;
                        $status = $shipment->deliverability->value;
                        $results['statuses'][$status] = ($results['statuses'][$status] ?? 0) + 1;
                        $source = $shipment->validation_source?->getLabel() ?? 'Unknown';
                        $results['sources'][$source] = ($results['sources'][$source] ?? 0) + 1;
                        break;

                    case AddressValidationOutcome::Inconclusive:
                        $results['unsettled']++;
                        break;

                    case AddressValidationOutcome::Unavailable:
                        $results['skipped']++;
                        $this->newLine();
                        $this->warn("  Skipped {$shipment->shipment_reference}: validators unavailable");
                        break;

                    case AddressValidationOutcome::Incomplete:
                        $results['skipped']++;
                        $this->newLine();
                        $this->warn("  Unfinished {$shipment->shipment_reference}: a validator was unavailable; the next run asks only the ones still to answer");
                        break;
                }
            } catch (\Exception $e) {
                $results['errors']++;
                $this->newLine();
                $this->error("  Error validating {$shipment->shipment_reference}: {$e->getMessage()}");
            }

            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);

        $this->info('Validation complete!');
        $this->newLine();

        // Results summary
        $tableData = [
            ['Validated', $results['success']],
            ['Attempted, still unsettled', $results['unsettled']],
            ['Skipped (validators unavailable)', $results['skipped']],
            ['Errors', $results['errors']],
        ];

        foreach ($results['statuses'] as $status => $count) {
            $tableData[] = ["  - {$status}", $count];
        }

        foreach ($results['sources'] as $source => $count) {
            $tableData[] = ["  - settled by {$source}", $count];
        }

        $tableData[] = ['Paid validator requests', $this->paidRequests($shipments->modelKeys(), $startedAt)];

        $this->table(['Metric', 'Count'], $tableData);

        // An address no validator could settle is an answer, not a failure;
        // only validators that couldn't run, or exceptions, fail the command.
        return ($results['errors'] > 0 || $results['skipped'] > 0) ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * Answers from paid validators in this run. A validator that couldn't run
     * writes no answer, so an outage or rate limit isn't counted.
     *
     * @param  list<int>  $shipmentIds
     */
    private function paidRequests(array $shipmentIds, \DateTimeInterface $startedAt): int
    {
        return AddressValidationAnswer::query()
            ->whereIn('shipment_id', $shipmentIds)
            ->where('trigger', ValidationTrigger::Scheduled)
            ->where('paid', true)
            ->where('created_at', '>=', $startedAt)
            ->count();
    }

    /**
     * Let past the validation gate, with no hold, any open Shipment waiting on
     * an answer the schedule will never ask for (`shipment-holds/04`): it used
     * its attempts (during an outage, say), its address was purged or is
     * withheld, or its plan no longer names a validator (Google turned off
     * after it was imported). It reaches the floor unvalidated, as a capped
     * Shipment always has, and can still be validated by hand.
     */
    private function stopWaitingWhereNothingWillAnswer(AddressValidationPlan $plan): void
    {
        $waiting = Shipment::query()
            ->where('status', ShipmentStatus::Open)
            ->where('awaiting_validation', true)
            ->with('shippingMethod.postageSources');

        $stranded = [];

        foreach ($waiting->lazyById(200) as $shipment) {
            if ($shipment->validation_attempts >= self::MAX_SCHEDULED_ATTEMPTS
                || $shipment->pii_purged_at !== null
                || $shipment->isAddressWithheld()
                || $plan->validatorsFor($shipment) === []) {
                $stranded[] = $shipment->id;
            }
        }

        if ($stranded === []) {
            return;
        }

        foreach (array_chunk($stranded, 500) as $chunk) {
            Shipment::whereKey($chunk)
                ->where('awaiting_validation', true)
                ->update(['awaiting_validation' => false]);
        }

        $this->line('Stopped waiting on address validation for '.count($stranded).' shipment(s) the schedule will not validate.');
    }

    /**
     * @return Builder<Shipment>
     */
    private function unsettled(): Builder
    {
        return $this->scheduled->unsettled();
    }

    /**
     * Shipments that would be due but have used up their scheduled attempts:
     * usually a source changing their address on every import.
     */
    private function warnAboutCappedShipments(): void
    {
        $capped = $this->unsettled()
            ->where('validation_attempts', '>=', self::MAX_SCHEDULED_ATTEMPTS)
            ->count();

        if ($capped > 0) {
            $this->warn("{$capped} shipment(s) reached the limit of ".self::MAX_SCHEDULED_ATTEMPTS.' scheduled validations and must be validated by hand.');
        }
    }

    /**
     * @param  EloquentCollection<int, Shipment>  $shipments
     */
    private function dryRun(EloquentCollection $shipments): int
    {
        $this->info('Dry-run mode - no changes will be made.');
        $this->newLine();

        $sample = $shipments->take(10)->map(function (Shipment $s): array {
            return [
                $s->shipment_reference,
                trim("{$s->first_name} {$s->last_name}"),
                $s->address1,
                $s->city,
                $s->state_or_province,
                $s->postal_code,
            ];
        })->toArray();

        $this->table(
            ['Reference', 'Name', 'Address', 'City', 'State/Province', 'Postal Code'],
            $sample
        );

        if ($shipments->count() > 10) {
            $this->info('... and '.($shipments->count() - 10).' more.');
        }

        return Command::SUCCESS;
    }
}
