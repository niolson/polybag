<?php

namespace App\Filament\Widgets;

use App\Enums\Deliverability;
use App\Enums\LabelBatchItemStatus;
use App\Enums\LabelBatchStatus;
use App\Enums\PackageStatus;
use App\Enums\Role;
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

    public static function canView(): bool
    {
        return auth()->user()?->role?->isAtLeast(Role::Manager) ?? false;
    }

    protected function getStats(): array
    {
        // Bump the version when a count is added: an entry cached before it would
        // lack the key. A count removed needs no bump, since older entries hold
        // every key still read.
        $counts = Cache::remember('widget:exceptions:v5', 300, fn (): array => $this->queryCounts());

        return [
            Stat::make('Past Ship-By', $counts['past_ship_by'])
                ->description('Open shipments past their ship-by date')
                ->descriptionIcon('heroicon-m-calendar')
                ->color($counts['past_ship_by'] > 0 ? 'danger' : 'success')
                ->url(ShipmentResource::openShipmentsUrl(shipByDue: 'overdue')),
            Stat::make('Undeliverable Shipments', $counts['undeliverable'])
                ->description('Last 90 days, not deliverable')
                ->descriptionIcon('heroicon-m-x-circle')
                ->color($counts['undeliverable'] > 0 ? 'danger' : 'success')
                ->url(ShipmentResource::getUrl('index').'?status_tab='.ShipmentStatus::Open->value.'&deliverability_tab='.Deliverability::No->value),
            Stat::make('Failed Batch Items', $counts['failed_batch_items'])
                ->description('Last 7 days')
                ->descriptionIcon('heroicon-m-exclamation-triangle')
                ->color($counts['failed_batch_items'] > 0 ? 'danger' : 'success')
                ->url(LabelBatchResource::getUrl('index').'?status_tab='.LabelBatchStatus::CompletedWithErrors->value),
            Stat::make('Tracking Exceptions', $counts['tracking_exceptions'])
                ->description('Shipped packages needing attention')
                ->descriptionIcon('heroicon-m-truck')
                ->color($counts['tracking_exceptions'] > 0 ? 'danger' : 'success')
                ->url(PackageResource::getUrl('index').'?status_tab='.PackageStatus::Shipped->value.'&tracking_tab='.TrackingStatus::Exception->value),
            Stat::make('Stuck Pre-Transit', $counts['stuck_pre_transit'])
                ->description('Pre-transit for more than 48 hours')
                ->descriptionIcon('heroicon-m-clock')
                ->color($counts['stuck_pre_transit'] > 0 ? 'warning' : 'success')
                ->url(PackageResource::getUrl('index').'?status_tab='.PackageStatus::Shipped->value.'&tracking_tab='.TrackingStatus::PreTransit->value),
            Stat::make('Needs Shipping Method', $counts['needs_shipping_method'])
                ->description('Open shipments with no shipping method that can buy a label')
                ->descriptionIcon('heroicon-m-exclamation-circle')
                ->color($counts['needs_shipping_method'] > 0 ? 'warning' : 'success')
                ->url(ShipmentResource::needsShippingMethodUrl()),
            Stat::make('Unfinished Label Purchases', $counts['unresolved_purchases'])
                ->description('Purchases waiting on a carrier answer before the package can ship')
                ->descriptionIcon('heroicon-m-question-mark-circle')
                ->color($counts['unresolved_purchases'] > 0 ? 'danger' : 'success')
                ->url(PackageResource::unresolvedPurchasesUrl()),
            Stat::make('Unmapped Shipping References', $counts['unmapped_references'])
                ->description('Order references with no shipping method')
                ->descriptionIcon('heroicon-m-link')
                ->color($counts['unmapped_references'] > 0 ? 'warning' : 'success')
                ->url(UnmappedShippingReferences::getUrl()),
        ];
    }

    private function queryCounts(): array
    {
        return [
            // The Shipments list's "Past ship-by date" filter uses the same scope.
            'past_ship_by' => Shipment::query()->dueToShip(includeToday: false)->count(),
            'undeliverable' => Shipment::query()
                ->where('status', ShipmentStatus::Open)
                ->where('deliverability', Deliverability::No)
                ->where('created_at', '>=', now()->subDays(90))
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
