<?php

namespace App\Services\PackageLabels;

use App\Contracts\PackageLabelWorkflow;
use App\DataTransferObjects\PackageLabels\LabelReprintResult;
use App\DataTransferObjects\PackageLabels\LabelVoidResult;
use App\DataTransferObjects\PrintRequest;
use App\Enums\AuditAction;
use App\Enums\PackageStatus;
use App\Enums\VoidReason;
use App\Exceptions\Carriers\CarrierException;
use App\Models\AuditLog;
use App\Models\Package;
use App\Models\User;
use App\Services\PostageSources\PostageSourceDispatcher;
use App\Services\ShopifyFulfillmentCanceller;
use Illuminate\Support\Facades\DB;
use Saloon\Exceptions\Request\RequestException;

class EloquentPackageLabelWorkflow implements PackageLabelWorkflow
{
    public function __construct(
        private readonly PostageSourceDispatcher $dispatcher,
        private readonly ShopifyFulfillmentCanceller $shopifyFulfillments,
    ) {}

    public function voidLabel(Package $package, User $user): LabelVoidResult
    {
        if ($user->cannot('voidLabel', $package)) {
            return LabelVoidResult::failure('Access Denied', 'Only a manager can void this label.');
        }

        return $this->void($package, $user);
    }

    public function voidOwnLabel(Package $package, User $user): LabelVoidResult
    {
        if ($user->cannot('voidOwnLabel', $package)) {
            return LabelVoidResult::failure('Access Denied', 'You can only void labels for packages you shipped.');
        }

        return $this->void($package, $user);
    }

    private function void(Package $package, User $user): LabelVoidResult
    {
        if ($package->status !== PackageStatus::Shipped) {
            return LabelVoidResult::failure('Not Shipped', 'This package has no active label to void. Refresh the page.');
        }

        if (! $package->tracking_number || ! $package->carrier) {
            return LabelVoidResult::failure('Cannot Void', 'This package has no tracking number to void.');
        }

        try {
            // Whoever bought the label voids it. Asking the carrier instead would
            // send a Shopify-bought USPS parcel to our own USPS account, which
            // never bought it — the account is no longer implied by the carrier
            // name now that the carrier of record is recorded honestly.
            $response = $this->dispatcher->voidLabel($package);

            if (! $response->success) {
                return LabelVoidResult::failure('Void Failed', $response->message ?? 'The label was not voided.');
            }
        } catch (CarrierException $e) {
            return LabelVoidResult::failure('Void Failed', $e->getMessage());
        } catch (\RuntimeException $e) {
            return LabelVoidResult::failure('Package Changed', 'Someone else changed this package. Refresh the page and try again.');
        } catch (RequestException) {
            return LabelVoidResult::failure('Void Failed', 'Could not reach whoever sold the label. Try again in a moment.');
        } catch (\Exception) {
            return LabelVoidResult::failure('Void Failed', 'Something went wrong, and the label may still be live. Try again, and check the carrier\'s site if it fails again.');
        }

        try {
            $voided = $package->clearShipping(VoidReason::Operator, $user->id);
        } catch (\PDOException|\LogicException $e) {
            // The source has voided the label, and asking it again would be
            // refused, so "try again" is the wrong advice (`project-review/10`).
            // PDOException covers QueryException and DeadlockException, which
            // are RuntimeExceptions but no sign of a race with another void.
            logger()->error('A label was voided at its source but the void could not be recorded', [
                'package_id' => $package->id,
                'tracking_number' => $package->tracking_number,
                'error' => $e->getMessage(),
            ]);

            return LabelVoidResult::voidedNotRecorded(
                'The label was voided, but PolyBag could not record it, so the package still shows as shipped. '
                .'A manager can use Record Void on the Packages table to return it to unshipped without voiding it again.',
            );
        } catch (\RuntimeException $e) {
            return LabelVoidResult::failure('Package Changed', 'Someone else changed this package. Refresh the page and try again.');
        }

        return LabelVoidResult::success($response->message, $this->takeBackFromChannel($package, $voided->shopifyFulfillmentId));
    }

    public function recordVoid(Package $package, User $user): LabelVoidResult
    {
        if ($user->cannot('voidLabel', $package)) {
            return LabelVoidResult::failure('Access Denied', 'Only a manager can record a void.');
        }

        if ($package->status !== PackageStatus::Shipped) {
            return LabelVoidResult::failure('Not Shipped', 'This package has no active label to void. Refresh the page.');
        }

        try {
            $voided = $package->clearShipping(VoidReason::Recorded, $user->id);
        } catch (\PDOException $e) {
            logger()->error('Could not record a void', ['package_id' => $package->id, 'error' => $e->getMessage()]);

            return LabelVoidResult::failure('Void Failed', 'The void could not be recorded. Try again.');
        } catch (\RuntimeException $e) {
            return LabelVoidResult::failure('Package Changed', 'Someone else changed this package. Refresh the page and try again.');
        }

        return LabelVoidResult::success(
            'The void was recorded and the package can be shipped again. Nothing was sent to the postage source.',
            $this->takeBackFromChannel($package, $voided->shopifyFulfillmentId),
        );
    }

    /**
     * Take the voided Label's tracking number back off the sales channel.
     *
     * Uses the fulfillment ID captured under `clearShipping()`'s lock rather
     * than re-reading after commit, so a Shopify export finishing in that gap
     * cannot cause both paths to cancel the same fulfillment (`release-polish/11`).
     * Shopify is the only channel with anything to take back: an Amazon
     * re-confirm with the same package reference replaces the number on the
     * order, per the Orders v0 docs (not yet seen on a production order).
     *
     * @return string|null what the operator has to put right on the channel
     */
    private function takeBackFromChannel(Package $package, ?string $shopifyFulfillmentId): ?string
    {
        return $this->shopifyFulfillments->cancelAfterVoid($package, $shopifyFulfillmentId);
    }

    public function labelForReprint(Package $package, User $user): LabelReprintResult
    {
        if ($package->status !== PackageStatus::Shipped) {
            return LabelReprintResult::failure('No Label to Print', 'This package has not been shipped.');
        }

        if (! $package->label_data) {
            return LabelReprintResult::failure(
                'Label File Not Available',
                'This label\'s file is no longer stored. Reprint it from the carrier\'s site, or void it and buy a new one.',
            );
        }

        if ($user->cannot('printLabel', $package)) {
            return LabelReprintResult::failure('Access Denied', 'You cannot print this label.');
        }

        $isReprint = $package->label_printed_at !== null;

        return LabelReprintResult::success(
            printRequest: PrintRequest::fromPackage($package),
            message: "Tracking {$package->tracking_number}",
            title: 'Label Sent to Printer',
        );
    }

    /**
     * Record that a label physically reached a printer.
     *
     * The timestamp tracks the most recent print; the audit trail is what preserves
     * every individual print.
     *
     * @return bool Whether this was a reprint (the label had been printed before)
     */
    public function markLabelPrinted(Package $package, ?User $user = null): bool
    {
        $isReprint = $package->label_printed_at !== null;

        DB::transaction(function () use ($package): void {
            $printedAt = now();

            // Package row first, then its label: the lock order every writer
            // keeps, so a print acknowledgment racing a void cannot deadlock.
            $package->forceFill(['label_printed_at' => $printedAt])->save();

            // Exactly one, thrown rather than skipped: the structural assertion
            // below would pass an unshipped package with no label, and the only
            // caller refuses those before reaching here, so a zero-row stamp is
            // a broken invariant and not a case to paper over.
            $stamped = DB::table('package_labels')
                ->where('package_id', $package->id)
                ->whereNull('voided_at')
                ->update(['last_printed_at' => $printedAt, 'updated_at' => $printedAt]);

            if ($stamped !== 1) {
                throw new \LogicException("Package {$package->id} has no active label to record the print on.");
            }

            $package->assertLabelStateIsConsistent();
        });

        AuditLog::record(
            AuditAction::LabelPrinted,
            $package,
            metadata: [
                'reprint' => $isReprint,
                'tracking_number' => $package->tracking_number,
                'carrier' => $package->carrier,
                'label_format' => $package->label_format,
                'label_dpi' => $package->label_dpi,
            ],
            userId: $user?->id,
        );

        return $isReprint;
    }
}
