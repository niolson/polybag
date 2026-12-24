<?php

namespace App\Services\PackageDrafts;

use App\Contracts\PackageDraftWorkflow;
use App\DataTransferObjects\PackageDrafts\BatchPackageDraftInput;
use App\DataTransferObjects\PackageDrafts\Measurements;
use App\DataTransferObjects\PackageDrafts\PackageDraftInput;
use App\DataTransferObjects\PackageDrafts\PackageDraftItemInput;
use App\DataTransferObjects\PackageDrafts\PackageDraftItemSnapshot;
use App\DataTransferObjects\PackageDrafts\PackageDraftOptions;
use App\DataTransferObjects\PackageDrafts\PackageDraftSnapshot;
use App\DataTransferObjects\PackageDrafts\ReadyPackageDraft;
use App\Enums\PackageDraftState;
use App\Enums\PackageStatus;
use App\Events\PackageCreated;
use App\Exceptions\PackageDraftIncompleteException;
use App\Exceptions\PackageDraftInvalidException;
use App\Models\BoxSize;
use App\Models\Location;
use App\Models\Package;
use App\Models\Product;
use App\Models\Shipment;
use App\Services\SettingsService;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;

class EloquentPackageDraftWorkflow implements PackageDraftWorkflow
{
    /** The largest unit value `package_items.value` (decimal 8,2) holds. */
    private const MAX_ITEM_VALUE = 999999.99;

    public function resumeForShipment(Shipment $shipment): ?PackageDraftSnapshot
    {
        $package = $this->activeDraftFor($shipment);

        return $package ? $this->snapshot($shipment, $package) : null;
    }

    public function saveForShipment(
        Shipment $shipment,
        PackageDraftInput $input,
        PackageDraftOptions $options = new PackageDraftOptions,
    ): PackageDraftSnapshot {
        $this->validateBoxSize($input->boxSizeId);
        $this->validateItems($shipment, $input->items);

        return DB::transaction(function () use ($shipment, $input, $options): PackageDraftSnapshot {
            $lockedShipment = $this->lockShipment($shipment);

            // Whoever is packing, a Manager included: a hold is released
            // first, not packed around (`shipment-holds/03`).
            $this->refuseKeptOffFloor($lockedShipment);

            $package = $this->activeDraftFor($lockedShipment, lock: true) ?? $this->createDraft($lockedShipment);

            $package->update([
                'box_size_id' => $input->boxSizeId,
                'weight' => $this->nullableDecimal($input->measurements->weight),
                'height' => $this->nullableDecimal($input->measurements->height),
                'width' => $this->nullableDecimal($input->measurements->width),
                'length' => $this->nullableDecimal($input->measurements->length),
            ]);

            $package->packageItems()->delete();
            $package->packageItems()->createMany(
                array_map(fn (PackageDraftItemInput $item): array => [
                    'shipment_item_id' => $item->shipmentItemId,
                    'product_id' => $item->productId,
                    'quantity' => $item->quantity,
                    'value' => $item->value,
                    'transparency_codes' => $item->transparencyCodes,
                ], $input->items)
            );

            $package->refresh();
            $package->update(['weight_mismatch' => $package->computeWeightMismatch()]);
            $package->refresh();

            return $this->snapshot($lockedShipment, $package, $options);
        });
    }

    public function assertReadyToShip(
        Shipment $shipment,
        ?int $packageDraftId = null,
        PackageDraftOptions $options = new PackageDraftOptions,
    ): ReadyPackageDraft {
        $package = $packageDraftId
            ? Package::where('shipment_id', $shipment->id)->find($packageDraftId)
            : $this->activeDraftFor($shipment);

        if (! $package || $package->status !== PackageStatus::Unshipped) {
            throw new PackageDraftIncompleteException('Nothing has been packed for this shipment yet.');
        }

        return $this->buildReadyDraft($shipment, $package, $options);
    }

    public function assertPackageReadyToShip(Package $package): ReadyPackageDraft
    {
        $shipment = $package->shipment;

        if (! $shipment) {
            throw new PackageDraftIncompleteException('Package has no shipment.');
        }

        // Scan-to-add and manual shipments have no shipment items, so every
        // item counts as packed for them and the setting alone decides.
        return $this->assertReadyToShip($shipment, $package->id, new PackageDraftOptions(
            requireCompletePackedItems: (bool) app(SettingsService::class)->get('packing_validation_enabled', true),
        ));
    }

    public function createBatchReadyDraft(
        Shipment $shipment,
        BatchPackageDraftInput $input,
    ): ReadyPackageDraft {
        $options = new PackageDraftOptions(requireCompletePackedItems: true);

        return DB::transaction(function () use ($shipment, $input, $options): ReadyPackageDraft {
            $lockedShipment = $this->lockShipment($shipment);

            // Batch Ship validated before the lock: a person or address
            // validation may have held the order since. Open only: a closed
            // order keeps its hold fields, and is refused for being closed.
            $this->refuseKeptOffFloor($lockedShipment);

            $existingDraft = $this->activeDraftFor($lockedShipment, lock: true);

            // An empty draft records no packing, so there is nothing to lose by
            // filling it. One with a box, a measurement or an item is someone's
            // work in progress.
            if ($existingDraft && ! $this->isEmptyDraft($existingDraft)) {
                throw new PackageDraftInvalidException('Shipment already has an active package draft.');
            }

            // A batch draft packs every item at its full quantity, so it must
            // not be built for an order another Package has partly sent.
            if (Package::where('shipment_id', $lockedShipment->id)->where('status', PackageStatus::Shipped)->exists()) {
                throw new PackageDraftInvalidException('Shipment is partly shipped; finish it on Scan & Pack.');
            }

            // Read after the lock, and with locks of their own: an import may have
            // changed the lines while this waited for the Shipment, and a plain
            // read would answer from before that (`simplification-audit/01`).
            $lockedShipment->setRelation('shipmentItems', $lockedShipment->shipmentItems()
                ->with(['product' => fn (Relation $query): Relation => $query->sharedLock()])
                ->sharedLock()
                ->get());
            $draftInput = $this->batchDraftInput($lockedShipment, $input);

            $package = $existingDraft ?? $this->createDraft($lockedShipment);

            $package->update([
                'box_size_id' => $draftInput->boxSizeId,
                'weight' => $this->nullableDecimal($draftInput->measurements->weight),
                'height' => $this->nullableDecimal($draftInput->measurements->height),
                'width' => $this->nullableDecimal($draftInput->measurements->width),
                'length' => $this->nullableDecimal($draftInput->measurements->length),
            ]);

            // An empty draft may still hold lines packed at zero.
            $package->packageItems()->delete();
            $package->packageItems()->createMany(
                array_map(fn (PackageDraftItemInput $item): array => [
                    'shipment_item_id' => $item->shipmentItemId,
                    'product_id' => $item->productId,
                    'quantity' => $item->quantity,
                    'transparency_codes' => $item->transparencyCodes,
                ], $draftInput->items)
            );

            $package->refresh();
            $package->update(['weight_mismatch' => $package->computeWeightMismatch()]);
            $package->refresh();

            return $this->buildReadyDraft($lockedShipment, $package, $options);
        });
    }

    private function buildReadyDraft(Shipment $shipment, Package $package, PackageDraftOptions $options): ReadyPackageDraft
    {
        $snapshot = $this->snapshot($shipment, $package, $options);

        if (! $snapshot->measurements->hasPositiveValues()) {
            throw new PackageDraftIncompleteException('Enter the package\'s weight and dimensions.');
        }

        if ($options->requireCompletePackedItems && ! $this->hasCompletePackedItems($shipment, $package)) {
            throw new PackageDraftIncompleteException('Some items are not packed yet.');
        }

        return new ReadyPackageDraft(
            package: $package->fresh(['packageItems.product', 'packageItems.shipmentItem', 'shipment.shippingMethod', 'boxSize']),
            snapshot: $snapshot,
        );
    }

    private function activeDraftFor(Shipment $shipment, bool $lock = false): ?Package
    {
        $query = Package::query()
            ->where('shipment_id', $shipment->id)
            ->where('status', PackageStatus::Unshipped)
            ->oldest('id');

        if ($lock) {
            $query->lockForUpdate();
        }

        $drafts = $query->get();

        if ($drafts->count() > 1) {
            logger()->warning('Multiple active package drafts found for shipment', [
                'shipment_id' => $shipment->id,
                'package_ids' => $drafts->pluck('id')->all(),
            ]);
        }

        return $drafts->first();
    }

    /**
     * The Packages list's "Empty draft", so batch shipping fills exactly the
     * drafts that list shows as empty. An item line left at zero packed is
     * not packing.
     */
    private function isEmptyDraft(Package $package): bool
    {
        return Package::whereKey($package->id)->whereDraftState(PackageDraftState::Empty)->exists();
    }

    private function lockShipment(Shipment $shipment): Shipment
    {
        return Shipment::query()
            ->whereKey($shipment->id)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Refuse an open Shipment on hold or behind the address validation gate.
     *
     * @throws PackageDraftInvalidException
     */
    private function refuseKeptOffFloor(Shipment $lockedShipment): void
    {
        if ($reason = $lockedShipment->activeFloorBlockReason()) {
            throw new PackageDraftInvalidException($reason);
        }
    }

    private function createDraft(Shipment $shipment): Package
    {
        $package = Package::create([
            'shipment_id' => $shipment->id,
            'location_id' => $shipment->location_id
                ?? auth()->user()?->resolveLocation()?->id
                ?? Location::getDefault()?->id,
            'status' => PackageStatus::Unshipped,
        ]);

        PackageCreated::dispatch($package, $shipment);

        return $package;
    }

    private function validateBoxSize(?int $boxSizeId): void
    {
        if ($boxSizeId !== null && ! BoxSize::where('id', $boxSizeId)->exists()) {
            throw new PackageDraftInvalidException('The selected box size does not exist.');
        }
    }

    /**
     * @param  array<int, PackageDraftItemInput>  $items
     */
    private function validateItems(Shipment $shipment, array $items): void
    {
        $validShipmentItems = $shipment->shipmentItems()
            ->pluck('product_id', 'id');

        $scanToAddProductIds = collect($items)
            ->filter(fn (PackageDraftItemInput $item): bool => $item->shipmentItemId === null)
            ->pluck('productId');

        $validScanToAddProductIds = $scanToAddProductIds->isNotEmpty()
            ? Product::whereIn('id', $scanToAddProductIds)
                ->when($shipment->client_id, fn ($q) => $q->where('client_id', $shipment->client_id))
                ->pluck('id')
            : collect();

        foreach ($items as $item) {
            if ($item->shipmentItemId === null) {
                if ($validShipmentItems->isNotEmpty()) {
                    throw new PackageDraftInvalidException('Items can only be added by scanning for a shipment without line items.');
                }

                if (! $validScanToAddProductIds->contains($item->productId)) {
                    throw new PackageDraftInvalidException('That product was not found.');
                }
            } else {
                if (! $validShipmentItems->has($item->shipmentItemId)) {
                    throw new PackageDraftInvalidException('That item is not in this shipment.');
                }

                if ($validShipmentItems[$item->shipmentItemId] !== $item->productId) {
                    throw new PackageDraftInvalidException('A packed item does not match the shipment\'s products. Remove it and scan the item again.');
                }
            }

            if ($item->quantity < 0 || $item->quantity > 10000) {
                throw new PackageDraftInvalidException('A packed item has a quantity that is too low or too high. Correct the quantity.');
            }

            if ($item->value !== null && ($item->value < 0 || $item->value > self::MAX_ITEM_VALUE)) {
                throw new PackageDraftInvalidException('A packed item has a value that is too low or too high. Correct the value.');
            }
        }
    }

    private function snapshot(
        Shipment $shipment,
        Package $package,
        PackageDraftOptions $options = new PackageDraftOptions,
    ): PackageDraftSnapshot {
        $package->loadMissing('packageItems');

        $measurements = new Measurements(
            weight: $package->weight,
            height: $package->height,
            width: $package->width,
            length: $package->length,
        );

        return new PackageDraftSnapshot(
            packageDraftId: $package->id,
            shipmentId: $shipment->id,
            measurements: $measurements,
            boxSizeId: $package->box_size_id,
            weightMismatch: (bool) $package->weight_mismatch,
            readyToShip: $package->status === PackageStatus::Unshipped
                && $measurements->hasPositiveValues()
                && (! $options->requireCompletePackedItems || $this->hasCompletePackedItems($shipment, $package)),
            items: $package->packageItems
                ->map(fn ($item): PackageDraftItemSnapshot => new PackageDraftItemSnapshot(
                    shipmentItemId: $item->shipment_item_id,
                    productId: $item->product_id,
                    quantity: $item->quantity,
                    transparencyCodes: $item->transparency_codes ?? [],
                    value: $item->value === null ? null : (float) $item->value,
                ))
                ->values()
                ->all(),
        );
    }

    private function nullableDecimal(string|float|int|null $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value)) {
            throw new PackageDraftInvalidException('Enter the weight and dimensions as numbers.');
        }

        return (float) $value;
    }

    private function hasCompletePackedItems(Shipment $shipment, Package $package): bool
    {
        $shipment->loadMissing('shipmentItems');
        $package->loadMissing('packageItems');

        if ($shipment->shipmentItems->isEmpty()) {
            return true;
        }

        $packedQuantities = $package->packageItems
            ->groupBy('shipment_item_id')
            ->map(fn ($items): int => (int) $items->sum('quantity'));

        foreach ($shipment->shipmentItems as $shipmentItem) {
            if (($packedQuantities[$shipmentItem->id] ?? 0) !== (int) $shipmentItem->quantity) {
                return false;
            }
        }

        return true;
    }

    private function batchDraftInput(Shipment $shipment, BatchPackageDraftInput $input): PackageDraftInput
    {
        $items = [];
        $itemsWeight = 0.0;

        foreach ($shipment->shipmentItems as $shipmentItem) {
            $product = $shipmentItem->product;

            if (! $product || (float) $product->weight <= 0) {
                throw new PackageDraftInvalidException('Batch package draft item is missing product weight.');
            }

            $quantity = (int) $shipmentItem->quantity;
            $itemsWeight += $quantity * (float) $product->weight;
            $items[] = new PackageDraftItemInput(
                shipmentItemId: $shipmentItem->id,
                productId: $shipmentItem->product_id,
                quantity: $quantity,
            );
        }

        return new PackageDraftInput(
            measurements: new Measurements(
                weight: (float) $input->boxSize->empty_weight + $itemsWeight,
                height: $input->boxSize->height,
                width: $input->boxSize->width,
                length: $input->boxSize->length,
            ),
            boxSizeId: $input->boxSize->id,
            items: $items,
        );
    }
}
