<?php

namespace App\Filament\Pages;

use App\Contracts\PackageDraftWorkflow;
use App\Contracts\PackageLabelWorkflow;
use App\Contracts\PackageShippingWorkflow;
use App\DataTransferObjects\PackageDrafts\Measurements;
use App\DataTransferObjects\PackageDrafts\PackageDraftInput;
use App\DataTransferObjects\PackageDrafts\PackageDraftItemInput;
use App\DataTransferObjects\PackageDrafts\PackageDraftOptions;
use App\DataTransferObjects\PackageDrafts\ReadyPackageDraft;
use App\DataTransferObjects\PackageShipping\PackageAutoShippingRequest;
use App\DataTransferObjects\PrintRequest;
use App\Enums\PackageStatus;
use App\Enums\Role;
use App\Enums\ScanCodeType;
use App\Enums\ScanCommand;
use App\Enums\ShipmentStatus;
use App\Exceptions\PackageDraftIncompleteException;
use App\Exceptions\PackageDraftInvalidException;
use App\Filament\Concerns\NotifiesUser;
use App\Filament\Concerns\PrintsLabels;
use App\Filament\Concerns\ReleasesShipmentHold;
use App\Filament\Resources\PackageResource;
use App\Models\BoxSize;
use App\Models\Location;
use App\Models\Package;
use App\Models\Product;
use App\Models\Shipment;
use App\Services\CacheService;
use App\Services\PackageLabels\SessionLastLabel;
use App\Services\Scanning\ScanCode;
use App\Services\Scanning\ShipmentReferenceResolver;
use App\Services\SettingsService;
use App\Services\ShipmentLocationGuard;
use App\Support\DimensionalWeight;
use BackedEnum;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Renderless;
use UnitEnum;

use function Filament\Support\original_request;

class Pack extends Page
{
    use NotifiesUser;
    use PrintsLabels;
    use ReleasesShipmentHold;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-archive-box-arrow-down';

    protected static ?string $navigationLabel = 'Scan & Pack';

    protected static ?string $title = 'Scan & Pack';

    protected static UnitEnum|string|null $navigationGroup = 'Ship';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.pages.pack';

    protected static ?string $slug = 'pack/{shipment_id?}';

    public static function canAccess(): bool
    {
        return auth()->user()?->role->isAtLeast(Role::Packer) ?? false;
    }

    /**
     * Ship and Print Command Barcodes have no sidebar item of their own and
     * belong to packing, so Scan & Pack stays lit on them.
     *
     * @return array<string>
     */
    public static function getNavigationItemActiveRoutePattern(): array
    {
        return [static::getRouteName(), Ship::getRouteName(), PrintCommandBarcodes::getRouteName()];
    }

    /**
     * Except a Ship page Manual Ship opened, which lights Manual Ship instead.
     *
     * @return array<NavigationItem>
     */
    public static function getNavigationItems(): array
    {
        $pattern = static::getNavigationItemActiveRoutePattern();

        return array_map(
            fn (NavigationItem $item): NavigationItem => $item->activeWhen(fn (): bool => original_request()->routeIs($pattern)
                && ! (original_request()->routeIs(Ship::getRouteName()) && Ship::openedFromManualShip())),
            parent::getNavigationItems(),
        );
    }

    public ?Shipment $shipment = null;

    public ?string $clientName = null;

    /**
     * The Shipments a scan could mean, when it meant more than one: the packer
     * chooses, since a shared order reference must never open one by guessing.
     *
     * @var list<array{id: int, code: string, reference: ?string, client: ?string, connection: ?string, recipient: string, place: string, status: ?string, statusColor: string|array<int|string, string>|null}>
     */
    public array $shipmentCandidates = [];

    public string $candidateScan = '';

    public bool $multiClientEnabled = false;

    public array $packingItems = [];

    /** Active box sizes by ID, which a `%B<id>` scan applies in the browser. */
    public array $boxSizes = [];

    public ?int $boxSizeId = null;

    /** Whether the shipment has a Package Draft, so every change must be saved to it — including one that empties it. */
    public bool $hasDraft = false;

    /** When the Package Draft was last saved, as the packer reads the time. */
    public ?string $draftSavedAt = null;

    public string $weight = '';

    public string $height = '';

    public string $width = '';

    public string $length = '';

    public bool $transparencyEnabled = true;

    public bool $scanToAddEnabled = false;

    public bool $scanToAddMode = false;

    public bool $packingValidationEnabled = true;

    /**
     * The browser tab names the Shipment being packed, as Ship's does.
     */
    public function getTitle(): string|Htmlable
    {
        $reference = $this->shipment?->shipment_reference;

        return filled($reference) ? "Scan & Pack {$reference}" : 'Scan & Pack';
    }

    /**
     * The heading names the Shipment too, so a packer can see at a glance
     * which order is open.
     */
    public function getHeading(): string|Htmlable
    {
        $reference = $this->shipment?->shipment_reference;

        return filled($reference) ? "Scan & Pack - {$reference}" : 'Scan & Pack';
    }

    public function mount($shipment_id = null): void
    {
        $this->transparencyEnabled = (bool) app(SettingsService::class)->get('transparency_enabled', true);
        $this->multiClientEnabled = (bool) app(SettingsService::class)->get('multi_client_enabled', false);
        $this->scanToAddEnabled = (bool) app(SettingsService::class)->get('scan_to_add_enabled', false);
        $this->packingValidationEnabled = (bool) app(SettingsService::class)->get('packing_validation_enabled', true);

        if (Session::pull('pack_scan_to_add_override', false)) {
            $this->scanToAddEnabled = true;
        }

        // Load box sizes for client-side lookup (cached)
        $this->boxSizes = app(CacheService::class)->getBoxSizesForPacking();

        if ($shipment_id) {
            $this->shipment = Shipment::with(['client', 'location'])->findOrFail($shipment_id);

            $locationError = app(ShipmentLocationGuard::class)->errorFor($this->shipment, auth()->user());

            if ($locationError !== null) {
                $this->notifyError('Location Unavailable', $locationError);
                $this->shipment = null;
                $this->redirect('/pack');

                return;
            }

            if ($this->shipment->isAmazonFulfilled()) {
                $this->notifyWarning(
                    'Fulfilled by Amazon',
                    "Shipment {$this->shipment->shipment_reference} is an FBA order. Amazon picks, packs and ships it — packing it here would send a duplicate.",
                );
                $this->shipment = null;
                $this->redirect('/pack');

                return;
            }

            // Nothing can be bought for a cancelled order, so packing it is
            // wasted work. Reopening it is a manager's call, on the Shipment.
            if ($this->shipment->status === ShipmentStatus::Cancelled) {
                $this->notifyWarning(
                    'Shipment Cancelled',
                    "Shipment {$this->shipment->shipment_reference} is cancelled"
                    .($this->shipment->wasClosedBySource() ? ' at its source' : '')
                    .'. A manager can reopen it from the Shipment page.',
                );
                $this->shipment = null;
                $this->redirect('/pack');

                return;
            }

            if (! auth()->user()->can('reship', $this->shipment)) {
                $this->notifyWarning('Already Shipped', $this->alreadyShippedMessage());
                $this->shipment = null;
                $this->redirect('/pack');

                return;
            }

            // Packing it again sends a second parcel, which is sometimes the
            // point — a replacement — but should never be a surprise.
            if ($this->shipment->status === ShipmentStatus::Shipped) {
                $this->notifyWarning(
                    'Already Shipped',
                    "Shipment {$this->shipment->shipment_reference} has already shipped. Packing it again will send another package.",
                );
            }

            // Packing is physical work and the method can be fixed after, so
            // this warns rather than refuses. The label cannot be bought until
            // one is chosen (`carrier-catalog-reset/16`).
            if ($this->shipment->needsShippingMethod()) {
                $this->notifyWarning(
                    'No Shipping Method',
                    "Shipment {$this->shipment->shipment_reference} has no shipping method. It can be packed, but a label cannot be bought until one is chosen.",
                );
            }

            // The barcode names the Shipment, not the copy, so this is about the
            // latest recorded slip, not the paper in hand. Reprinting can wait.
            if (app(SettingsService::class)->packSlipsEnabled() && $this->shipment->packSlipIsOutOfDate()) {
                $this->notifyWarning(
                    'Pack Slip Out of Date',
                    "This Shipment's latest pack slip is out of date. Its items changed after it was printed. Reprint it from the Shipment page.",
                );
            }

            $this->clientName = $this->multiClientEnabled
                ? $this->shipment->client?->name
                : null;

            $clientId = $this->shipment->client_id;
            $this->shipment->load(['shipmentItems.product' => function ($query) use ($clientId): void {
                if ($clientId) {
                    $query->where('client_id', $clientId);
                }
            }]);

            $this->scanToAddMode = $this->scanToAddEnabled && $this->shipment->shipmentItems->isEmpty();

            $draft = app(PackageDraftWorkflow::class)->resumeForShipment($this->shipment);

            if ($this->scanToAddMode) {
                $productIds = collect($draft->items ?? [])->pluck('productId')->unique()->filter();
                $products = Product::whereIn('id', $productIds)->get()->keyBy('id');

                foreach ($draft->items ?? [] as $draftItem) {
                    $product = $products->get($draftItem->productId);
                    if (! $product) {
                        continue;
                    }
                    $this->packingItems[] = [
                        'product_id' => $product->id,
                        'sku' => $product->sku,
                        'barcode' => $product->barcode,
                        'name' => $product->name,
                        'quantity' => $draftItem->quantity,
                        'packed' => $draftItem->quantity,
                        'value' => $draftItem->value,
                        'transparency_codes' => $draftItem->transparencyCodes,
                    ];
                }
            } else {
                $packedItems = collect($draft->items ?? [])->keyBy('shipmentItemId');

                foreach ($this->shipment->shipmentItems as $shipmentItem) {
                    $packedItem = $packedItems->get($shipmentItem->id);
                    $packingItem = $shipmentItem->toArray();
                    $packingItem['sku'] = $shipmentItem->product?->sku;
                    $packingItem['barcode'] = $shipmentItem->product?->barcode;
                    $packingItem['name'] = $shipmentItem->product?->name;
                    $packingItem['packed'] = $packedItem?->quantity ?? 0;
                    $packingItem['transparency_codes'] = $packedItem?->transparencyCodes ?? [];
                    $this->packingItems[] = $packingItem;
                }
            }

            $this->hasDraft = $draft !== null;
            $this->draftSavedAt = $draft === null ? null : $this->draftSavedTime($draft->packageDraftId);
            $this->boxSizeId = $draft?->boxSizeId;
            $this->weight = (string) ($draft?->measurements->weight ?? '');
            $this->height = (string) ($draft?->measurements->height ?? '');
            $this->width = (string) ($draft?->measurements->width ?? '');
            $this->length = (string) ($draft?->measurements->length ?? '');
        }
    }

    /**
     * Look up a product by barcode or SKU and dispatch it back to Alpine for scan-to-add mode.
     */
    public function addItemByScan(string $barcode): void
    {
        if (! $this->shipment || ! $this->scanToAddMode || $this->floorBlockReason() !== null) {
            return;
        }

        $query = Product::query();

        if ($this->shipment->client_id) {
            $query->where('client_id', $this->shipment->client_id);
        }

        $product = $query->where(function ($q) use ($barcode): void {
            $q->where('barcode', $barcode)->orWhere('sku', $barcode);
        })->first();

        if (! $product) {
            $this->dispatch('scan-to-add-not-found', barcode: $barcode);

            return;
        }

        $this->dispatch('scan-to-add-found', product: [
            'product_id' => $product->id,
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            'name' => $product->name,
            // A starting value the packer can change; the line declares it (`manual-ship-contents/01`).
            'value' => $product->customsValueIn($this->shipment->currency),
        ]);
    }

    /**
     * Ship the current package. Called from Alpine with all client-side state.
     */
    public string $labelFormat = 'pdf';

    public ?int $labelDpi = null;

    public bool $hasReportPrinter = false;

    public function ship(array $packingItems, ?int $boxSizeId, string $weight, string $height, string $width, string $length, bool $autoShip, string $labelFormat = 'pdf', ?int $labelDpi = null, bool $hasReportPrinter = false): void
    {
        $this->packingItems = $packingItems;
        $this->boxSizeId = $boxSizeId;
        $this->weight = $weight;
        $this->height = $height;
        $this->width = $width;
        $this->length = $length;
        $this->labelFormat = $labelFormat;
        $this->labelDpi = $labelDpi;
        $this->hasReportPrinter = $hasReportPrinter;

        $autoShip = (bool) auth()->user()->auto_ship_enabled;

        if (! $this->shipment) {
            $this->notifyError('Invalid State', 'No shipment loaded.');
            $this->dispatch('shipping-error');

            return;
        }

        $this->shipment->refresh()->load('location');
        $locationError = app(ShipmentLocationGuard::class)->errorFor($this->shipment, auth()->user());
        if ($locationError !== null) {
            $this->notifyError('Location Unavailable', $locationError);
            $this->dispatch('shipping-error');

            return;
        }

        // Checked on mount too, but the shipment may have shipped from another
        // station while this page was open.
        if (! auth()->user()->can('reship', $this->shipment)) {
            $this->notifyError('Already Shipped', $this->alreadyShippedMessage());
            $this->dispatch('shipping-error');

            return;
        }

        // The draft save refuses it too; refusing here names the hold rather
        // than calling the package not ready. It may have been held since mount.
        if ($this->floorBlockReason() !== null) {
            $this->syncFloorBlockState();
            $this->notifyError($this->floorBlockTitle(), $this->floorBlockMessage());
            $this->dispatch('shipping-error');

            return;
        }

        try {
            $ready = $this->saveReadyPackageDraft();
        } catch (PackageDraftIncompleteException|PackageDraftInvalidException $e) {
            $this->notifyError('Not Ready', $e->getMessage());
            $this->dispatch('shipping-error');

            return;
        }

        if ($autoShip) {
            $this->autoShip($ready->package);
        } else {
            $this->manualShip($ready->package);
        }
    }

    /**
     * Save packing progress as it happens, so a package can be set aside and
     * resumed. Called from Alpine after a box or item scan and when the weight
     * or dimensions settle; the first call creates the Package Draft.
     */
    /**
     * Save the packing progress as the Package Draft. Returns when it was
     * saved, for the page to say so, or null when nothing was saved.
     */
    #[Renderless]
    public function saveDraft(array $packingItems, ?int $boxSizeId, string $weight, string $height, string $width, string $length): ?string
    {
        if (! $this->shipment) {
            return null;
        }

        // As in ship(): another station may have shipped it since mount.
        $current = Shipment::find($this->shipment->id);
        if (! $current || ! auth()->user()->can('reship', $current)) {
            $this->notifyWarning('Progress Not Saved', $this->alreadyShippedMessage());

            return null;
        }

        $this->packingItems = $packingItems;
        $this->boxSizeId = $boxSizeId;
        $this->weight = $weight;
        $this->height = $height;
        $this->width = $width;
        $this->length = $length;

        try {
            $draft = app(PackageDraftWorkflow::class)->saveForShipment(
                shipment: $this->shipment,
                input: new PackageDraftInput(
                    measurements: new Measurements($this->weight, $this->height, $this->width, $this->length),
                    boxSizeId: $this->boxSizeId,
                    items: $this->mapPackingItems(),
                ),
            );

            $this->hasDraft = true;
            $this->draftSavedAt = $this->draftSavedTime($draft->packageDraftId);
        } catch (PackageDraftInvalidException $e) {
            $this->notifyWarning('Progress Not Saved', $e->getMessage());

            return null;
        }

        return $this->draftSavedAt;
    }

    private function draftSavedTime(int $packageDraftId): ?string
    {
        $savedAt = Package::query()->whereKey($packageDraftId)->value('updated_at');

        return $savedAt === null ? null : Carbon::parse($savedAt)->tz(Location::timezone())->format('g:i A');
    }

    /**
     * The chosen box as the packer reads it, for the first render; the page
     * names a box scanned after that itself.
     */
    public function boxName(): ?string
    {
        return $this->boxSizeId === null ? null : ($this->boxSizes[$this->boxSizeId]['label'] ?? null);
    }

    /**
     * Passive reference DIM hint for the first render when the ÷139 DIM weight
     * exceeds the rounded actual weight; Alpine keeps it current as the scale
     * or dimensions change.
     */
    public function dimensionalWeightHint(): ?string
    {
        if ($this->boxSizeId !== null && ($this->boxSizes[$this->boxSizeId]['is_flat_rate'] ?? false)) {
            return null;
        }

        return DimensionalWeight::passiveHint($this->length, $this->width, $this->height, $this->weight);
    }

    /**
     * Why the open Shipment may not be packed now: on hold, or waiting on
     * address validation behind the gate (`shipment-holds/03`). Null when it may.
     */
    public function floorBlockReason(): ?string
    {
        return $this->shipment?->activeFloorBlockReason();
    }

    public function floorBlockTitle(): string
    {
        return $this->shipment?->isOnHold() ? 'Shipment On Hold' : 'Awaiting Address Validation';
    }

    /**
     * What the packer is told when a scan or Ship is refused for the block.
     */
    public function floorBlockMessage(): string
    {
        return rtrim((string) $this->floorBlockReason(), '.')
            .'. Nothing can be packed or shipped until it is released'
            .(auth()->user()?->can('hold', $this->shipment) ? '.' : ': ask a manager to review it.');
    }

    protected function shipmentToRelease(): ?Shipment
    {
        return $this->shipment;
    }

    /**
     * Packing picks up where it stopped once nothing blocks the Shipment.
     * Releasing the hold of one still waiting on validation keeps it blocked
     * and refreshes the reason shown in the browser.
     */
    protected function afterShipmentReleased(Shipment $shipment): void
    {
        if ($shipment->status !== ShipmentStatus::Open) {
            return;
        }

        $this->syncFloorBlockState();
    }

    private function syncFloorBlockState(): void
    {
        $blocked = $this->floorBlockReason() !== null;

        $this->dispatch(
            'pack-floor-block-updated',
            blocked: $blocked,
            title: $blocked ? $this->floorBlockTitle() : null,
            message: $blocked ? $this->floorBlockMessage() : null,
        );
    }

    private function alreadyShippedMessage(): string
    {
        return "Shipment {$this->shipment?->shipment_reference} has already shipped. Ask a manager if it needs to be sent again.";
    }

    public function canToggleAutoShip(): bool
    {
        return auth()->user()->role->isAtLeast(Role::Manager);
    }

    /**
     * Flip the signed-in manager's own auto-ship setting and return the new value.
     */
    public function toggleAutoShip(): bool
    {
        abort_unless($this->canToggleAutoShip(), 403);

        $user = auth()->user();
        $user->update(['auto_ship_enabled' => ! $user->auto_ship_enabled]);

        return $user->auto_ship_enabled;
    }

    /**
     * Manual ship - creates package and redirects to Ship page.
     */
    private function manualShip(Package $package): void
    {
        $this->redirect('/ship/'.$package->id);
    }

    /**
     * Auto ship - creates package, fetches rates, selects cheapest, ships, and prints label.
     * If any step fails after package creation, the package is deleted to prevent orphans.
     */
    private function autoShip(Package $package): void
    {
        $result = app(PackageShippingWorkflow::class)->autoShip(
            $package,
            new PackageAutoShippingRequest(
                labelFormat: $this->labelFormat,
                labelDpi: $this->labelDpi,
                userId: auth()->id(),
                cleanupOnFailure: false,
                hasReportPrinter: $this->hasReportPrinter,
            ),
        );

        if (! $result->success) {
            if ($result->requiresAttendedSelection) {
                $this->notifyWarning($result->title ?? 'Attended Shipping Required', $result->message);
                $this->redirect('/ship/'.$package->id);

                return;
            }

            $this->notifyError($result->title ?? 'Shipping Error', $result->message ?? 'Unable to ship package.');
            $this->dispatch('shipping-error');
            // A label bought but not recorded is also sent to the bell; show it now, not at the next poll.
            $this->dispatch('databaseNotificationsSent');

            return;
        }

        app(SessionLastLabel::class)->remember($package);

        if ($result->response->labelData) {
            $this->dispatchPrint(PrintRequest::fromShipResponse($result->response, $package));
        }

        $this->notifyLabelBought('Label Bought (Auto Ship)', $package);
        $this->resetForNextShipment();
    }

    private function saveReadyPackageDraft(): ReadyPackageDraft
    {
        $options = new PackageDraftOptions(
            requireCompletePackedItems: ! $this->scanToAddMode
                && $this->packingValidationEnabled,
        );

        $draft = app(PackageDraftWorkflow::class)->saveForShipment(
            shipment: $this->shipment,
            input: new PackageDraftInput(
                measurements: new Measurements($this->weight, $this->height, $this->width, $this->length),
                boxSizeId: $this->boxSizeId,
                items: $this->mapPackingItems(),
            ),
            options: $options,
        );

        return app(PackageDraftWorkflow::class)->assertReadyToShip(
            shipment: $this->shipment,
            packageDraftId: $draft->packageDraftId,
            options: $options,
        );
    }

    /**
     * @return array<int, PackageDraftItemInput>
     */
    private function mapPackingItems(): array
    {
        return array_map(fn (array $item): PackageDraftItemInput => new PackageDraftItemInput(
            shipmentItemId: $this->scanToAddMode ? null : $item['id'],
            productId: $item['product_id'],
            quantity: (int) $item['packed'],
            transparencyCodes: $item['transparency_codes'] ?? [],
            value: $this->scanToAddMode ? $this->lineValue($item['value'] ?? null) : null,
        ), $this->packingItems);
    }

    /**
     * A scanned line's value as the packer left it: blank is no value.
     *
     * @throws PackageDraftInvalidException when it is not a number
     */
    private function lineValue(mixed $value): ?float
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        if (! is_numeric($value)) {
            throw new PackageDraftInvalidException('Enter each item\'s value as a number.');
        }

        return round((float) $value, 2);
    }

    /**
     * Reset state for the next shipment.
     */
    private function resetForNextShipment(): void
    {
        $this->shipment = null;
        $this->packingItems = [];
        $this->boxSizeId = null;
        $this->weight = '';
        $this->height = '';
        $this->width = '';
        $this->length = '';
        $this->hasDraft = false;
        $this->draftSavedAt = null;

        // Reset Alpine state and refocus the scan input for the next shipment
        $this->dispatch('pack-shipment-reset');
        $this->dispatch('focus-scan-input');
    }

    /**
     * Open the Shipment an order reference names (called from JS when no
     * shipment is loaded). Several matches are listed to choose from; a
     * PolyBag code is resolved exactly instead.
     */
    public function navigateToShipment(string $scan): void
    {
        if (ScanCode::parse($scan) !== null) {
            $this->openScanCode($scan);

            return;
        }

        $this->shipmentCandidates = [];
        $this->candidateScan = '';

        $candidates = app(ShipmentReferenceResolver::class)->matching($scan);

        if ($candidates->isEmpty()) {
            $this->notifyError('Shipment Not Found', "No shipment has the shipment reference '{$scan}'.");

            return;
        }

        if ($candidates->count() === 1) {
            $this->redirect('/pack/'.$candidates->first()->id);

            return;
        }

        $this->candidateScan = trim($scan);
        $this->shipmentCandidates = $candidates
            ->map(fn (Shipment $shipment): array => [
                'id' => $shipment->id,
                'code' => ScanCode::forShipment($shipment),
                'reference' => $shipment->shipment_reference,
                'client' => $shipment->client?->name,
                'connection' => $shipment->dataSource?->name,
                'recipient' => trim("{$shipment->first_name} {$shipment->last_name}"),
                'place' => trim("{$shipment->city}, {$shipment->state_or_province}", ', '),
                'status' => $shipment->status->getLabel(),
                'statusColor' => $shipment->status->getColor(),
            ])
            ->values()
            ->all();
    }

    /**
     * Open one of the Shipments the last scan could mean.
     */
    public function chooseShipment(int $shipmentId): void
    {
        if (! in_array($shipmentId, array_column($this->shipmentCandidates, 'id'), true)) {
            return;
        }

        $this->redirect('/pack/'.$shipmentId);
    }

    /**
     * Each command's barcode value, for the browser to run it on scan.
     *
     * @return array<string, string> Code => command name
     */
    public function scanCommandCodes(): array
    {
        return collect(ScanCommand::available())
            ->mapWithKeys(fn (ScanCommand $command): array => [ScanCode::forCommand($command) => $command->value])
            ->all();
    }

    /**
     * Act on a scanned PolyBag code other than a command the browser ran
     * itself. The code names its record exactly; what happens depends on
     * whether a Shipment is being packed (ADR-0007, decision 3).
     */
    public function openScanCode(string $scan): void
    {
        $code = ScanCode::parse($scan);
        $type = $code?->type;

        if ($code === null || $type === null) {
            $this->notifyError('Unrecognized Code', "'".trim($scan)."' starts with this install's barcode prefix, but is not a code PolyBag knows.");

            return;
        }

        match ($type) {
            ScanCodeType::Shipment => $this->openScannedShipment(Shipment::find($code->id), $code->scan),
            ScanCodeType::Package => $this->openScannedPackage(Package::find($code->id), $code->scan),
            // The browser applies an active box while packing; one reaching here is not that.
            ScanCodeType::BoxSize => $this->shipment === null
                ? $this->notifyError('No Shipment Loaded', 'Scan a pack slip before scanning a box.')
                : $this->notifyBoxSizeNotActive(BoxSize::find($code->id), $code->scan),
            ScanCodeType::Command => $this->notifyError('Unknown Command', "'{$code->scan}' is not a command PolyBag knows. Reprint the command sheet if it is an old one."),
            ScanCodeType::Action => $this->notifyError('Not Available', 'Custom scan actions are not available yet.'),
        };
    }

    private function notifyBoxSizeNotActive(?BoxSize $boxSize, string $code): void
    {
        if ($boxSize === null) {
            $this->notifyError('Box Size Not Found', "No box size has the code {$code}. It may have been deleted.");

            return;
        }

        $this->notifyError('Box Size Inactive', "{$boxSize->label} ({$code}) is inactive. Ask a manager to activate it under Box Sizes.");
    }

    private function openScannedShipment(?Shipment $shipment, string $code): void
    {
        if ($shipment === null) {
            $this->notifyError('Shipment Not Found', "No shipment has the code {$code}. It may have been deleted.");

            return;
        }

        if ($this->refusesSwitchTo($shipment, "{$code} is shipment {$shipment->shipment_reference}")) {
            return;
        }

        $this->redirect('/pack/'.$shipment->id);
    }

    /**
     * A Package code opens that Package and no other. Scan & Pack resumes a
     * Shipment's oldest draft, so it opens the scanned draft only when that is
     * the one; anything else goes to the Package's own page (ADR-0007, decision 3).
     */
    private function openScannedPackage(?Package $package, string $code): void
    {
        if ($package === null) {
            $this->notifyError('Package Not Found', "No package has the code {$code}. It may have been deleted.");

            return;
        }

        $named = "{$code} is Package #{$package->id}, for shipment {$package->shipment?->shipment_reference}";
        $resumedDraftId = $package->status === PackageStatus::Unshipped && $package->shipment
            ? app(PackageDraftWorkflow::class)->resumeForShipment($package->shipment)?->packageDraftId
            : null;
        $isResumedDraft = $resumedDraftId === $package->id;

        if ($this->shipment !== null) {
            $isResumedDraft && $package->shipment_id === $this->shipment->id
                ? $this->notifyInfo('Already Open', "{$named}, which is the one being packed.")
                : $this->notifyWarning('Another Package', "{$named}. Clear this shipment first, then scan it again.");

            return;
        }

        if ($isResumedDraft) {
            $this->redirect('/pack/'.$package->shipment_id);

            return;
        }

        if ($package->status === PackageStatus::Unshipped) {
            $this->notifyWarning('Opened on Its Own Page', "Scan & Pack resumes Package #{$resumedDraftId} for this shipment, not #{$package->id}.");
        }

        $this->redirect(PackageResource::getUrl('view', ['record' => $package]));
    }

    /**
     * While a Shipment is being packed, a scan naming another one does not
     * switch to it: progress saves on a debounce, and must land first.
     */
    private function refusesSwitchTo(?Shipment $target, string $named): bool
    {
        if ($this->shipment === null) {
            return false;
        }

        if ($target?->id === $this->shipment->id) {
            $this->notifyInfo('Already Open', "{$named}, which is the one being packed.");
        } else {
            $this->notifyWarning('Another Shipment', "{$named}. Clear this one first, then scan it again.");
        }

        return true;
    }

    /**
     * Reprint the label this session last bought.
     */
    public function reprintLastLabel(): void
    {
        $package = $this->lastLabelPackage('No Label to Reprint');

        if ($package === null) {
            return;
        }

        $result = app(PackageLabelWorkflow::class)->labelForReprint($package, auth()->user());

        if (! $result->success) {
            $this->notifyError($result->title, $result->message);

            return;
        }

        $this->dispatchPrint($result->printRequest);
        $this->notifySuccess($result->title, $result->message);
    }

    /**
     * The Package of the label this session last bought, or null after telling
     * the packer why there is none.
     */
    private function lastLabelPackage(string $title): ?Package
    {
        $package = app(SessionLastLabel::class)->package();

        if (is_string($package)) {
            $this->notifyError($title, $package);

            return null;
        }

        return $package;
    }

    /**
     * Void the label this session last bought, if this user bought it.
     */
    public function cancelLastLabel(): void
    {
        $package = $this->lastLabelPackage('No Label to Void');

        if ($package === null) {
            return;
        }

        $result = app(PackageLabelWorkflow::class)->voidOwnLabel($package, auth()->user());

        if ($result->success) {
            app(SessionLastLabel::class)->forget();
            $this->notifySuccess('Label Voided', $result->message);

            if ($result->warning !== null) {
                $this->notifyWarning('Sales Channel Not Updated', $result->warning);
            }

            return;
        }

        $this->notifyError($result->title, $result->message);
    }
}
