<?php

namespace App\Filament\Pages;

use App\Enums\PackageStatus;
use App\Enums\Role;
use App\Filament\Concerns\NotifiesUser;
use App\Filament\Concerns\RefreshesNavigationBadges;
use App\Filament\Support\NavigationBadgeCache;
use App\Models\Carrier;
use App\Models\CarrierAccount;
use App\Models\CarrierAccountScope;
use App\Models\DataSource;
use App\Models\Location;
use App\Models\Manifest;
use App\Models\Package;
use App\Models\PackageLabel;
use App\Services\Carriers\CarrierRegistry;
use App\Services\ManifestService;
use App\Services\SettingsService;
use App\Services\ShipDateService;
use App\Services\ShipmentImport\Sources\AmazonSource;
use App\Services\ShipmentImport\Sources\ShopifySource;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Enums\Size;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class EndOfDay extends Page implements HasTable
{
    use InteractsWithTable;
    use NotifiesUser;
    use RefreshesNavigationBadges;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-sun';

    protected static ?string $navigationLabel = 'End of Day';

    protected static ?string $title = 'End of Day';

    protected static \UnitEnum|string|null $navigationGroup = 'Ship';

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.pages.end-of-day';

    /** @var array<int, array{carrier_id: int, carrier: string, label: string, package_count: int, unmanifested_count: int, supports_manifest: bool, ship_date: string, next_ship_date: string, can_end_day: bool}> */
    public array $carrierSummary = [];

    public ?int $locationId = null;

    public static function canAccess(): bool
    {
        return auth()->user()->role->isAtLeast(Role::Manager);
    }

    /**
     * Labels a manifest would take today, across the carriers that run one —
     * the page's "not on a manifest" counts, for the person's location when
     * multi-location is on.
     */
    public static function getNavigationBadge(): ?string
    {
        $locationId = app(SettingsService::class)->get('multi_location_enabled', false)
            ? self::resolveInitialLocationId()
            : null;

        $count = NavigationBadgeCache::remember(NavigationBadgeCache::endOfDayUnmanifested($locationId), fn (): int => self::unmanifestedCount($locationId));

        return $count > 0 ? number_format($count) : null;
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Labels not on a manifest';
    }

    private static function unmanifestedCount(?int $locationId): int
    {
        $shipDateService = app(ShipDateService::class);
        $registry = app(CarrierRegistry::class);

        return Carrier::active()
            ->get()
            ->filter(fn (Carrier $carrier): bool => $registry->policyFor($carrier->name)?->supportsCarrierManifest() ?? false)
            ->sum(fn (Carrier $carrier): int => self::manifestablePackages(
                $carrier,
                $shipDateService->getShipDate($carrier, $locationId),
                $locationId,
            )->count());
    }

    public function mount(): void
    {
        $this->locationId = self::resolveInitialLocationId();
        $this->loadData();
    }

    /**
     * The person's own location when the picker offers it, else the first
     * active one, so `locationId` always matches an option. An inactive
     * location is offered while it still has labels to manifest: someone still
     * assigned there keeps shipping from it, and those labels need a form.
     */
    private static function resolveInitialLocationId(): ?int
    {
        $resolved = auth()->user()?->resolveLocation();

        if ($resolved !== null && ($resolved->active || self::unmanifestedCount($resolved->id) > 0)) {
            return $resolved->id;
        }

        $firstActiveId = Location::active()->orderBy('name')->value('id');

        return $firstActiveId !== null ? (int) $firstActiveId : null;
    }

    public function updatedLocationId(): void
    {
        $this->loadData();
        $this->resetPage($this->getTablePaginationPageName());
    }

    /**
     * One row per carrier this warehouse ships with: one with an active
     * account (a `CarrierAccount`, or for Amazon Shipping an Amazon connection
     * scoped to sell it), or with a label on its current ship date. A carrier
     * dates every label it is expected to carry, whichever source sold it
     * (ADR-0006, decision 1 as amended 2026-10-16), so a carrier with no
     * account, such as OnTrac reached through Amazon Buy Shipping, appears
     * once it has a label to date. So does the carrier a Shopify connection
     * dates its labels by.
     *
     * The package count is by carrier of record, from any source: a Shopify
     * `auto` label dated by USPS that Shopify put on UPS counts under UPS,
     * whose driver takes it. A label counts if its ship date is the carrier's
     * current one, or it was bought since the carrier's day was ended for the
     * current batch. The second test is for that `auto` label: its date came
     * from USPS's policy and need not equal UPS's current date.
     *
     * The manifest count stays by ship date and direct labels only, because
     * a manifest is created on our own carrier account for one ship date.
     */
    public function loadData(): void
    {
        $shipDateService = app(ShipDateService::class);
        $registry = app(CarrierRegistry::class);
        $multiLocation = (bool) app(SettingsService::class)->get('multi_location_enabled', false);
        $carriersWithAccount = $this->carrierIdsWithAccount();

        $this->carrierSummary = Carrier::active()
            ->orderBy('name')
            ->get()
            ->map(function (Carrier $carrier) use ($shipDateService, $registry, $multiLocation, $carriersWithAccount): ?array {
                $locationId = $multiLocation ? $this->locationId : null;
                $shipDate = $shipDateService->getShipDate($carrier, $locationId);
                $nextShipDate = $shipDateService->getNextPickupDay($carrier, $locationId);
                // The carrier-level question — does this carrier run a manifest
                // program? Whether a given package may go on one we create is
                // a postage-source question, enforced by boughtOnCarrierAccount()
                // on the manifest count below.
                $supportsManifest = $registry->policyFor($carrier->name)?->supportsCarrierManifest() ?? false;

                $batchStartedAt = $shipDateService->currentBatchStartedAt($carrier, $locationId);

                $packageCount = self::shippedPackages($carrier, $locationId)
                    ->where(fn (Builder $query): Builder => $query
                        ->whereDate('ship_date', $shipDate)
                        ->orWhere('shipped_at', '>', $batchStartedAt->setTimezone(config('app.timezone'))))
                    ->count();

                $unmanifestedCount = $supportsManifest
                    ? self::manifestablePackages($carrier, $shipDate, $locationId)->count()
                    : 0;

                if ($packageCount === 0 && $unmanifestedCount === 0 && ! in_array($carrier->id, $carriersWithAccount, true)) {
                    return null;
                }

                return [
                    'carrier_id' => $carrier->id,
                    'carrier' => $carrier->name,
                    'label' => $carrier->label(),
                    'package_count' => $packageCount,
                    'unmanifested_count' => $unmanifestedCount,
                    'supports_manifest' => $supportsManifest,
                    'ship_date' => $shipDate->format('M j'),
                    'next_ship_date' => $nextShipDate->format('M j'),
                    // Ending the day moves labels from today to the next pickup;
                    // once they are already dated for a later day (a weekend,
                    // past the cutoff, or ended already) it would change nothing.
                    'can_end_day' => $shipDate->isSameDay($shipDateService->today($locationId)),
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Carriers with an active account here: a `CarrierAccount`, or, for a
     * carrier whose account is a connection (Amazon Shipping), an active
     * Amazon connection with a scope to sell it. The carrier an active Shopify
     * connection that sells postage dates its labels by counts too, since
     * ending that carrier's day is how Shopify's day is ended.
     *
     * @return list<int>
     */
    private function carrierIdsWithAccount(): array
    {
        $ids = CarrierAccount::active()->distinct()->pluck('carrier_id')->map(fn ($id): int => (int) $id)->all();

        $shopifyDateCarrierIds = DataSource::query()
            ->where('active', true)
            ->where('source_type', ShopifySource::class)
            ->get()
            ->filter(fn (DataSource $source): bool => $source->sellsPostage())
            ->map(fn (DataSource $source): ?int => $source->shipDateCarrier()?->id)
            ->filter()
            ->all();

        $ids = [...$ids, ...$shopifyDateCarrierIds];

        $hasConnectionAccount = CarrierAccountScope::query()
            ->whereHas('dataSource', fn (Builder $query): Builder => $query
                ->where('active', true)
                ->where('source_type', AmazonSource::class)
                ->where('offers_off_amazon_shipping', true))
            ->exists();

        if ($hasConnectionAccount) {
            $connectionCarrierIds = Carrier::query()
                ->whereIn('name', CarrierRegistry::connectionCarrierNames())
                ->pluck('id')
                ->all();

            $ids = [...$ids, ...$connectionCarrierIds];
        }

        return array_values(array_unique($ids));
    }

    public function endShippingDayAction(): Action
    {
        return Action::make('endShippingDay')
            ->label('End Shipping Day')
            ->icon('heroicon-o-sun')
            ->size(Size::Small)
            ->color('gray')
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => 'End '.($this->summaryFor($arguments)['label'] ?? 'the').' shipping day?')
            ->modalDescription(function (array $arguments): string {
                $summary = $this->summaryFor($arguments);

                if (! $summary) {
                    return '';
                }

                $description = "New {$summary['label']} labels will be dated {$summary['next_ship_date']} instead of {$summary['ship_date']}.";

                // Counted now rather than read from the summary, which is as old
                // as the page. Ending the day leaves today's labels manifestable,
                // but only until midnight, when their mailing date passes.
                $carrier = Carrier::find($summary['carrier_id']);
                $unmanifested = $carrier && $summary['supports_manifest']
                    ? $this->manifestableNow($carrier)->count()
                    : 0;

                return $unmanifested > 0
                    ? $description.' '.self::unmanifestedWarning($unmanifested)
                    : $description;
            })
            ->modalSubmitActionLabel('End Shipping Day')
            ->action(fn (array $arguments) => $this->endShippingDay((int) ($arguments['carrier'] ?? 0)));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{carrier_id: int, carrier: string, label: string, package_count: int, unmanifested_count: int, supports_manifest: bool, ship_date: string, next_ship_date: string, can_end_day: bool}|null
     */
    private function summaryFor(array $arguments): ?array
    {
        return collect($this->carrierSummary)->firstWhere('carrier_id', (int) ($arguments['carrier'] ?? 0));
    }

    /**
     * The manifests made so far, newest first, for the selected Location when
     * multi-location is on. No carrier filter: only USPS runs a manifest.
     */
    public function table(Table $table): Table
    {
        $multiLocation = (bool) app(SettingsService::class)->get('multi_location_enabled', false);

        return $table
            ->query(fn (): Builder => Manifest::query()
                ->with('location')
                ->when($multiLocation && $this->locationId, fn (Builder $query): Builder => $query->where('location_id', $this->locationId)))
            ->heading('Manifests')
            ->columns([
                TextColumn::make('carrier')
                    ->label('Carrier')
                    ->formatStateUsing(fn (string $state): string => Carrier::labelForName($state))
                    ->weight(FontWeight::Medium),
                TextColumn::make('manifest_date')
                    ->label('Mailing Date')
                    ->date('M j'),
                TextColumn::make('manifest_number')
                    ->label('Manifest Number')
                    ->searchable()
                    ->formatStateUsing(fn (Manifest $record): string => self::manifestTitle($record, numberOnly: true))
                    ->fontFamily(fn (Manifest $record): ?FontFamily => $record->isExternal() ? null : FontFamily::Mono)
                    ->color(fn (Manifest $record): ?string => $record->isExternal() ? 'gray' : null)
                    ->copyable(fn (Manifest $record): bool => ! $record->isExternal())
                    ->copyMessage('Manifest number copied')
                    ->icon(fn (Manifest $record): ?Heroicon => $record->isExternal() ? null : Heroicon::OutlinedClipboardDocument)
                    ->iconPosition(IconPosition::After),
                TextColumn::make('package_count')
                    ->label('Packages'),
                TextColumn::make('created_at')
                    ->label('Generated')
                    ->formatStateUsing(fn (Manifest $record): string => $record->created_at
                        ->tz($record->location->timezone ?? Location::timezone())
                        ->format('M j, g:i A'))
                    ->color('gray'),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                Filter::make('manifest_date')
                    ->columns(2)
                    ->schema([
                        DatePicker::make('mailing_date_from')
                            ->label('Mailing Date From'),
                        DatePicker::make('mailing_date_until')
                            ->label('Mailing Date Until'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['mailing_date_from'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('manifest_date', '>=', $date))
                        ->when($data['mailing_date_until'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('manifest_date', '<=', $date)))
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];

                        if ($data['mailing_date_from'] ?? null) {
                            $indicators['mailing_date_from'] = 'Mailing date from '.$data['mailing_date_from'];
                        }

                        if ($data['mailing_date_until'] ?? null) {
                            $indicators['mailing_date_until'] = 'Mailing date until '.$data['mailing_date_until'];
                        }

                        return $indicators;
                    }),
            ])
            ->recordAction('viewLabels')
            ->recordActions([
                $this->viewLabelsAction(),
                Action::make('viewManifest')
                    ->label('View')
                    ->icon('heroicon-o-document-text')
                    ->button()
                    ->size(Size::ExtraSmall)
                    ->color('gray')
                    ->visible(fn (Manifest $record): bool => filled($record->image))
                    ->url(fn (Manifest $record): string => route('manifests.pdf', $record))
                    ->openUrlInNewTab(),
                Action::make('printManifest')
                    ->label('Print Manifest')
                    ->icon('heroicon-o-printer')
                    ->button()
                    ->size(Size::ExtraSmall)
                    ->color('gray')
                    ->visible(fn (Manifest $record): bool => filled($record->image))
                    ->action(fn (Manifest $record) => $this->printManifest($record->id)),
            ])
            ->paginated([10, 25, 50])
            ->defaultPaginationPageOption(10)
            ->emptyStateIcon('heroicon-o-clipboard-document')
            ->emptyStateHeading('No Manifests')
            ->emptyStateDescription('No manifests have been generated yet.');
    }

    /**
     * A manifest's Labels, from `package_labels.manifest_id`: a Label voided
     * after the form was made is still listed, marked voided, with its own
     * tracking number rather than the Package's current one.
     */
    private function viewLabelsAction(): Action
    {
        return Action::make('viewLabels')
            ->label('Labels')
            ->icon('heroicon-o-list-bullet')
            ->button()
            ->size(Size::ExtraSmall)
            ->color('gray')
            ->slideOver()
            ->modalWidth('3xl')
            ->modalHeading(fn (Manifest $record): string => self::manifestTitle($record))
            ->modalDescription(fn (Manifest $record): string => self::manifestDescription($record))
            ->modalContent(fn (Manifest $record): View => view('filament.pages.end-of-day.labels', [
                'labels' => $record->labels()
                    ->with(['package.shipment', 'carrierService'])
                    ->orderBy('tracking_number')
                    ->get(),
            ]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    /**
     * How a manifest is named on the page. A placeholder for parcels already
     * on a form made elsewhere has no number anyone should copy or hand to a
     * driver, so it is described instead. With `$numberOnly`, a real one is
     * its bare number, as in the Manifests table's number column.
     */
    private static function manifestTitle(Manifest $manifest, bool $numberOnly = false): string
    {
        if ($manifest->isExternal()) {
            return 'Already on a '.Carrier::labelForName($manifest->carrier).' form';
        }

        return $numberOnly ? (string) $manifest->manifest_number : "Manifest {$manifest->manifest_number}";
    }

    /**
     * Carrier, mailing date and Label count. `package_count` was fixed when
     * the form was made; once a Label on it is voided, the count says so
     * rather than leaving a mismatch to explain.
     */
    private static function manifestDescription(Manifest $manifest): string
    {
        $labels = $manifest->labels()->count();
        $voided = $manifest->labels()->voided()->count();

        $count = trans_choice('{1} 1 label|[0,*] :count labels', $labels, ['count' => $labels]);

        if ($voided > 0) {
            $count .= ", {$voided} since voided";
        }

        return Carrier::labelForName($manifest->carrier)
            .' · Mailing date '.CarbonImmutable::parse($manifest->manifest_date)->format('M j')
            .' · '.$count;
    }

    /**
     * The labels Generate Manifest would take for a carrier, opened from its
     * "unmanifested" count. Read through {@see manifestablePackages()} itself,
     * so the list cannot drift from what the manifest then takes.
     */
    public function viewUnmanifestedAction(): Action
    {
        return Action::make('viewUnmanifested')
            ->label(fn (array $arguments): string => ($this->summaryFor($arguments)['unmanifested_count'] ?? 0).' unmanifested')
            ->badge()
            ->color('warning')
            ->slideOver()
            ->modalWidth('3xl')
            ->modalHeading('Not on a Manifest')
            ->modalDescription(fn (array $arguments): string => ($this->summaryFor($arguments)['label'] ?? '').' labels the next manifest would take.')
            ->modalContent(fn (array $arguments): View => view('filament.pages.end-of-day.labels', [
                'labels' => $this->unmanifestedLabels((int) ($arguments['carrier'] ?? 0)),
            ]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    /**
     * The active Label of each package a manifest would take now.
     *
     * @return Collection<int, PackageLabel>
     */
    private function unmanifestedLabels(int $carrierId): Collection
    {
        $carrier = Carrier::find($carrierId);

        if (! $carrier) {
            return collect();
        }

        return $this->manifestableNow($carrier)
            ->with(['shipment', 'activeLabel.carrierService'])
            ->orderBy('ship_date')
            ->orderBy('tracking_number')
            ->get()
            ->map(fn (Package $package): ?PackageLabel => $package->activeLabel?->setRelation('package', $package))
            ->filter()
            ->values();
    }

    /**
     * The packages a manifest for this carrier would take now, at the selected
     * Location when multi-location is on.
     *
     * @return Builder<Package>
     */
    private function manifestableNow(Carrier $carrier): Builder
    {
        $multiLocation = (bool) app(SettingsService::class)->get('multi_location_enabled', false);
        $locationId = $multiLocation ? $this->locationId : null;
        $shipDate = app(ShipDateService::class)->getShipDate($carrier, $locationId);

        return self::manifestablePackages($carrier, $shipDate, $locationId);
    }

    /**
     * Active locations, and an inactive one while it has labels to manifest.
     * The selected location stays listed after its last label goes on a form,
     * or the picker would show another location's name over its counts.
     *
     * @return array<int, string>
     */
    public function getLocationsProperty(): array
    {
        return Location::query()
            ->orderBy('name')
            ->get()
            ->filter(fn (Location $location): bool => $location->active
                || $location->id === $this->locationId
                || self::unmanifestedCount($location->id) > 0)
            ->mapWithKeys(fn (Location $location): array => [
                $location->id => $location->active ? $location->name : "{$location->name} (inactive)",
            ])
            ->all();
    }

    public function endShippingDay(int $carrierId): void
    {
        $carrier = Carrier::find($carrierId);

        if (! $carrier) {
            return;
        }

        $shipDateService = app(ShipDateService::class);
        $multiLocation = (bool) app(SettingsService::class)->get('multi_location_enabled', false);
        $locationId = $multiLocation ? $this->locationId : null;

        $shipDateService->endShippingDay($carrier, $locationId);

        $nextDate = $shipDateService->getShipDate($carrier, $locationId);
        $this->loadData();
        $this->refreshNavigationBadges(NavigationBadgeCache::END_OF_DAY);

        $unmanifested = collect($this->carrierSummary)->firstWhere('carrier_id', $carrier->id)['unmanifested_count'] ?? 0;

        if ($unmanifested > 0) {
            $this->notifyWarning(
                'Shipping Day Ended',
                "{$carrier->label()} ship date advanced to {$nextDate->format('M j')}. ".self::unmanifestedWarning($unmanifested),
            );

            return;
        }

        $this->notifySuccess('Shipping Day Ended', "{$carrier->label()} ship date advanced to {$nextDate->format('M j')}.");
    }

    /**
     * The warning End Shipping Day gives before and after: today's labels can
     * still reach a form after the day ends, until midnight at the Location.
     */
    private static function unmanifestedWarning(int $count): string
    {
        return trans_choice('{1} 1 label is|[2,*] :count labels are', $count, ['count' => $count])
            .' not on a manifest yet. Generate the manifest before midnight.';
    }

    /**
     * Create the manifest for this carrier's labels, and with `$print` send
     * every form it made to the document printer. One run can make several:
     * one per ship date, and for USPS one SCAN form per account. The
     * `suppress_printing` setting overrides `$print`.
     */
    public function generateManifest(int $carrierId, bool $print = true): void
    {
        $carrier = Carrier::find($carrierId);

        if (! $carrier) {
            return;
        }

        $multiLocation = (bool) app(SettingsService::class)->get('multi_location_enabled', false);
        $locationId = $multiLocation ? $this->locationId : null;
        $shipDate = app(ShipDateService::class)->getShipDate($carrier, $locationId);
        $print = $print && ! $this->printingSuppressed();

        $packages = self::manifestablePackages($carrier, $shipDate, $locationId)->get();

        if ($packages->isEmpty()) {
            $this->notifyWarning('No Packages', "No packages to manifest for {$carrier->label()}.");

            return;
        }

        // One form per mailing date: labels still dated today after the
        // cutoff or End Shipping Day, and any already dated for the next pickup.
        foreach ($packages->groupBy(fn (Package $package): string => $package->ship_date->toDateString())->sortKeys() as $date => $datedPackages) {
            $response = app(ManifestService::class)->createManifest($carrier->name, $datedPackages, CarbonImmutable::parse($date), $locationId);

            if (! $response->success) {
                $this->notifyError('Manifest Error', $response->errorMessage ?? 'Failed to create manifest.');
                $this->loadData();

                return;
            }

            $printed = 0;

            if ($print) {
                foreach ($response->manifests as $manifest) {
                    if (! empty($manifest->image)) {
                        $this->dispatch('print-report', data: $manifest->image);
                        $printed++;
                    }
                }
            }

            $this->notifySuccess('Manifest Created', $this->manifestCreatedMessage($carrier, $response->manifests, $printed));
        }

        $this->loadData();
        $this->refreshNavigationBadges(NavigationBadgeCache::END_OF_DAY);
    }

    /**
     * @param  list<Manifest>  $manifests
     */
    private function manifestCreatedMessage(Carrier $carrier, array $manifests, int $printed): string
    {
        $count = count($manifests);
        $numbers = implode(', ', array_map(fn (Manifest $manifest): string => (string) $manifest->manifest_number, $manifests));
        $sent = $printed === $count ? ' and sent to the printer' : '';

        $message = $count === 1
            ? "Manifest {$numbers} created for {$carrier->label()}{$sent}."
            : "{$count} manifests created for {$carrier->label()}{$sent}: {$numbers}.";

        return $printed > 0 && $printed < $count
            ? "{$message} {$printed} of {$count} sent to the printer."
            : $message;
    }

    public function printingSuppressed(): bool
    {
        return (bool) app(SettingsService::class)->get('suppress_printing', false);
    }

    /**
     * Shipped labels this carrier carries, read by the carrier of record
     * rather than by the name a source reported. The location is null unless
     * multi-location is on.
     *
     * @return Builder<Package>
     */
    private static function shippedPackages(Carrier $carrier, ?int $locationId): Builder
    {
        return Package::query()
            ->where('normalized_carrier_id', $carrier->id)
            ->where('status', PackageStatus::Shipped)
            ->whereNotNull('tracking_number')
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId));
    }

    /**
     * The labels a manifest would take: bought on our own carrier account, on
     * no manifest yet, and dated from today through the carrier's current
     * ship date.
     *
     * The current ship date moves past today at the carrier's cutoff and when
     * someone ends the shipping day, and today's labels must still reach a
     * form then. Earlier dates are left out: their mailing date has passed.
     *
     * @return Builder<Package>
     */
    private static function manifestablePackages(Carrier $carrier, CarbonImmutable $shipDate, ?int $locationId): Builder
    {
        $today = app(ShipDateService::class)->today($locationId);

        return self::shippedPackages($carrier, $locationId)
            ->boughtOnCarrierAccount()
            ->whereNull('manifest_id')
            // A bare range rather than whereDate(), which wraps the column in
            // date() and so cannot use the (carrier, ship_date) index.
            ->where('ship_date', '>=', $today->min($shipDate)->toDateString())
            ->where('ship_date', '<', $shipDate->addDay()->toDateString());
    }

    public function printManifest(int $manifestId): void
    {
        $manifest = Manifest::find($manifestId);

        if (! $manifest || empty($manifest->image)) {
            $this->notifyError('Print Error', 'This manifest has no image to print.');

            return;
        }

        $this->dispatch('print-report', data: $manifest->image);

        $this->notifySuccess('Printing', "Manifest {$manifest->manifest_number} sent to printer.");
    }
}
