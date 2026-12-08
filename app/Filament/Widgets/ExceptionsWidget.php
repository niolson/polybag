<?php

namespace App\Filament\Widgets;

use App\Enums\Deliverability;
use App\Enums\LabelBatchItemStatus;
use App\Enums\LabelBatchStatus;
use App\Enums\PackageStatus;
use App\Enums\Role;
use App\Enums\ShipByDue;
use App\Enums\ShipmentStatus;
use App\Enums\TrackingStatus;
use App\Filament\Pages\UnmappedShippingReferences;
use App\Filament\Resources\LabelBatchResource;
use App\Filament\Resources\PackageResource;
use App\Filament\Resources\ShipmentResource;
use App\Models\LabelBatchItem;
use App\Models\Package;
use App\Models\Shipment;
use App\Services\PostageSources\UnresolvedPurchaseResolver;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Cache;

class ExceptionsWidget extends BaseWidget
{
    protected static ?int $sort = -3;

    protected int|string|array $columnSpan = 'full';

    protected ?string $pollingInterval = '300s';

    /**
     * Bump the version when a count is added or changes meaning: an entry cached
     * before it would lack the key or hold the old count. A count removed needs
     * no bump, since older entries hold every key still read.
     */
    public const CACHE_KEY = 'widget:exceptions:v6';

    /**
     * The cards a Packer sees: the open Shipments that have to ship or are stuck.
     * The rest are post-shipping Package exceptions and Manager work.
     */
    private const PACKER_CARDS = ['past_ship_by', 'undeliverable', 'needs_shipping_method'];

    public static function canView(): bool
    {
        return auth()->user()?->role?->isAtLeast(Role::Packer) ?? false;
    }

    protected function getStats(): array
    {
        $counts = Cache::remember(self::CACHE_KEY, 300, fn (): array => $this->queryCounts());

        $stats = [
            'past_ship_by' => Stat::make('Past Ship-By', $counts['past_ship_by'])
                ->description('Open shipments past their ship-by date')
                ->descriptionIcon('heroicon-m-calendar')
                ->color($counts['past_ship_by'] > 0 ? 'danger' : 'success')
                ->url(ShipmentResource::openShipmentsUrl(shipByDue: ShipByDue::Overdue)),
            'undeliverable' => Stat::make('Undeliverable Shipments', $counts['undeliverable'])
                ->description('Open shipments marked not deliverable')
                ->descriptionIcon('heroicon-m-x-circle')
                ->color($counts['undeliverable'] > 0 ? 'danger' : 'success')
                ->url(ShipmentResource::openShipmentsUrl(deliverability: Deliverability::No)),
            'failed_batch_items' => Stat::make('Failed Batch Items', $counts['failed_batch_items'])
                ->description('Last 7 days')
                ->descriptionIcon('heroicon-m-exclamation-triangle')
                ->color($counts['failed_batch_items'] > 0 ? 'danger' : 'success')
                ->url(LabelBatchResource::getUrl('index').'?status_tab='.LabelBatchStatus::CompletedWithErrors->value),
            'tracking_exceptions' => Stat::make('Tracking Exceptions', $counts['tracking_exceptions'])
                ->description('Shipped packages needing attention')
                ->descriptionIcon('heroicon-m-truck')
                ->color($counts['tracking_exceptions'] > 0 ? 'danger' : 'success')
                ->url(PackageResource::getUrl('index').'?status_tab='.PackageStatus::Shipped->value.'&tracking_tab='.TrackingStatus::Exception->value),
            'stuck_pre_transit' => Stat::make('Stuck Pre-Transit', $counts['stuck_pre_transit'])
                ->description('Pre-transit for more than 48 hours')
                ->descriptionIcon('heroicon-m-clock')
                ->color($counts['stuck_pre_transit'] > 0 ? 'warning' : 'success')
                ->url(PackageResource::getUrl('index').'?status_tab='.PackageStatus::Shipped->value.'&tracking_tab='.TrackingStatus::PreTransit->value),
            'needs_shipping_method' => Stat::make('Needs Shipping Method', $counts['needs_shipping_method'])
                ->description('Open shipments with no shipping method that can buy a label')
                ->descriptionIcon('heroicon-m-exclamation-circle')
                ->color($counts['needs_shipping_method'] > 0 ? 'warning' : 'success')
                ->url(ShipmentResource::needsShippingMethodUrl()),
            'unresolved_purchases' => Stat::make('Unfinished Label Purchases', $counts['unresolved_purchases'])
                ->description('Purchases waiting on a carrier answer before the package can ship')
                ->descriptionIcon('heroicon-m-question-mark-circle')
                ->color($counts['unresolved_purchases'] > 0 ? 'danger' : 'success')
                ->url(PackageResource::unresolvedPurchasesUrl()),
            'unmapped_references' => Stat::make('Unmapped Shipping References', $counts['unmapped_references'])
                ->description('Order references with no shipping method')
                ->descriptionIcon('heroicon-m-link')
                ->color($counts['unmapped_references'] > 0 ? 'warning' : 'success')
                ->url(UnmappedShippingReferences::getUrl()),
        ];

        if (! (auth()->user()?->role?->isAtLeast(Role::Manager) ?? false)) {
            $stats = array_intersect_key($stats, array_flip(self::PACKER_CARDS));
        }

        return array_values($stats);
    }

    private function queryCounts(): array
    {
        return [
            // The Shipments list's "Past ship-by date" filter uses the same scope.
            'past_ship_by' => Shipment::query()->dueToShip(includeToday: false)->count(),
            // Every open one, as its link lists them: a stuck order of any age is
            // what holds a breakdown's Oldest Waiting in the past.
            'undeliverable' => Shipment::query()
                ->where('status', ShipmentStatus::Open)
                ->where('deliverability', Deliverability::No)
                ->count(),
            'failed_batch_items' => LabelBatchItem::query()
                ->where('status', LabelBatchItemStatus::Failed)
                ->where('created_at', '>=', now()->subDays(7))
                ->count(),
            'unmapped_references' => UnmappedShippingReferences::unmappedCount(),
            'needs_shipping_method' => Shipment::query()->needingShippingMethod()->count(),
            'unresolved_purchases' => app(UnresolvedPurchaseResolver::class)->packagesNeedingAPersonCount(),
            'tracking_exceptions' => Package::query()
                ->where('status', PackageStatus::Shipped)
                ->where('tracking_status', TrackingStatus::Exception)
                ->count(),
            'stuck_pre_transit' => Package::query()
                ->where('status', PackageStatus::Shipped)
                ->where('tracking_status', TrackingStatus::PreTransit)
                ->where('shipped_at', '<=', now()->subHours(48))
                ->count(),
        ];
    }
}
