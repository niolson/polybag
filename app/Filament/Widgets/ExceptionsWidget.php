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
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\UnmappedShippingReferences;
use App\Filament\Resources\LabelBatchResource;
use App\Filament\Resources\PackageResource;
use App\Filament\Resources\ShipmentResource;
use App\Models\LabelBatchItem;
use App\Models\Package;
use App\Models\Shipment;
use App\Services\PostageSources\UnresolvedPurchaseResolver;
use App\Services\ShippingCostSpikeDetector;
use Filament\Widgets\Concerns\CanPoll;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Cache;

class ExceptionsWidget extends Widget
{
    use CanPoll;

    protected static ?int $sort = -3;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.exceptions';

    protected function getPollingInterval(): ?string
    {
        return '300s';
    }

    /**
     * Bump the version when a count is added or changes meaning: an entry cached
     * before it would lack the key or hold the old count. A count removed needs
     * no bump, since older entries hold every key still read.
     */
    public const CACHE_KEY = 'widget:exceptions:v7';

    /**
     * The checks a Packer sees: the open Shipments that have to ship or are stuck.
     * The rest are post-shipping Package exceptions and Manager work.
     */
    private const PACKER_CHECKS = ['past_ship_by', 'undeliverable', 'needs_shipping_method', 'on_hold'];

    public bool $showClear = false;

    public static function canView(): bool
    {
        return auth()->user()?->role?->isAtLeast(Role::Packer) ?? false;
    }

    public function toggleClear(): void
    {
        $this->showClear = ! $this->showClear;
    }

    /**
     * @return array{active: list<array<string, mixed>>, clear: list<array<string, mixed>>}
     */
    public function getItems(): array
    {
        $counts = Cache::remember(self::CACHE_KEY, 300, fn (): array => $this->queryCounts());
        $isManager = auth()->user()?->role?->isAtLeast(Role::Manager) ?? false;

        $checks = [
            'past_ship_by' => [
                'key' => 'past_ship_by',
                'label' => 'Past Ship-By',
                'description' => 'Open shipments past their ship-by date',
                'value' => number_format($counts['past_ship_by']),
                'active' => $counts['past_ship_by'] > 0,
                'severity' => 'danger',
                'icon' => 'heroicon-m-calendar',
                'url' => ShipmentResource::openShipmentsUrl(shipByDue: ShipByDue::Overdue),
            ],
            'undeliverable' => [
                'key' => 'undeliverable',
                'label' => 'Undeliverable Shipments',
                'description' => 'Open shipments marked not deliverable',
                'value' => number_format($counts['undeliverable']),
                'active' => $counts['undeliverable'] > 0,
                'severity' => 'danger',
                'icon' => 'heroicon-m-x-circle',
                'url' => ShipmentResource::openShipmentsUrl(deliverability: Deliverability::No),
            ],
            'unresolved_purchases' => [
                'key' => 'unresolved_purchases',
                'label' => 'Unfinished Label Purchases',
                'description' => 'Waiting on a carrier answer before shipping',
                'value' => number_format($counts['unresolved_purchases']),
                'active' => $counts['unresolved_purchases'] > 0,
                'severity' => 'danger',
                'icon' => 'heroicon-m-question-mark-circle',
                'url' => PackageResource::unresolvedPurchasesUrl(),
            ],
            'failed_batch_items' => [
                'key' => 'failed_batch_items',
                'label' => 'Failed Batch Items',
                'description' => 'Last 7 days',
                'value' => number_format($counts['failed_batch_items']),
                'active' => $counts['failed_batch_items'] > 0,
                'severity' => 'danger',
                'icon' => 'heroicon-m-exclamation-triangle',
                'url' => LabelBatchResource::getUrl('index').'?status_tab='.LabelBatchStatus::CompletedWithErrors->value,
            ],
            // Held orders still count in Past Ship-By and Open Shipments; this
            // card says how many are waiting on a person. Validation never
            // releases a hold, so a held order whose address now confirms
            // (most often fixed at the source) is pointed out here.
            'on_hold' => [
                'key' => 'on_hold',
                'label' => 'On Hold',
                'description' => 'Open shipments held for a person',
                'value' => number_format($counts['on_hold']),
                'active' => $counts['on_hold'] > 0,
                'severity' => 'warning',
                'icon' => 'heroicon-m-pause-circle',
                'url' => ShipmentResource::openShipmentsUrl(holdStatus: ShipmentResource::HOLD_STATUS_HELD),
                'secondary' => $counts['on_hold_address_confirmed'] > 0 ? [
                    'text' => number_format($counts['on_hold_address_confirmed']).' now '.($counts['on_hold_address_confirmed'] === 1 ? 'has' : 'have').' a confirmed address',
                    'url' => ShipmentResource::openShipmentsUrl(holdStatus: ShipmentResource::HOLD_STATUS_HELD, addressConfirmed: true),
                ] : null,
            ],
            'needs_shipping_method' => [
                'key' => 'needs_shipping_method',
                'label' => 'Needs Shipping Method',
                'description' => 'Open shipments with no usable shipping method',
                'value' => number_format($counts['needs_shipping_method']),
                'active' => $counts['needs_shipping_method'] > 0,
                'severity' => 'warning',
                'icon' => 'heroicon-m-exclamation-circle',
                'url' => ShipmentResource::needsShippingMethodUrl(),
            ],
            'unmapped_references' => [
                'key' => 'unmapped_references',
                'label' => 'Unmapped Shipping References',
                'description' => 'Order references with no shipping method',
                'value' => number_format($counts['unmapped_references']),
                'active' => $counts['unmapped_references'] > 0,
                'severity' => 'warning',
                'icon' => 'heroicon-m-link',
                'url' => UnmappedShippingReferences::getUrl(),
            ],
            'stuck_pre_transit' => [
                'key' => 'stuck_pre_transit',
                'label' => 'Stuck Pre-Transit',
                'description' => 'Pre-transit for more than 48 hours',
                'value' => number_format($counts['stuck_pre_transit']),
                'active' => $counts['stuck_pre_transit'] > 0,
                'severity' => 'warning',
                'icon' => 'heroicon-m-clock',
                'url' => PackageResource::getUrl('index').'?status_tab='.PackageStatus::Shipped->value.'&tracking_tab='.TrackingStatus::PreTransit->value,
            ],
            'tracking_exceptions' => [
                'key' => 'tracking_exceptions',
                'label' => 'Tracking Exceptions',
                'description' => 'Shipped packages needing attention',
                'value' => number_format($counts['tracking_exceptions']),
                'active' => $counts['tracking_exceptions'] > 0,
                'severity' => 'danger',
                'icon' => 'heroicon-m-truck',
                'url' => PackageResource::getUrl('index').'?status_tab='.PackageStatus::Shipped->value.'&tracking_tab='.TrackingStatus::Exception->value,
            ],
        ];

        if (! $isManager) {
            $checks = array_intersect_key($checks, array_flip(self::PACKER_CHECKS));
        } else {
            $costSummary = app(ShippingCostSpikeDetector::class)->summary();

            if ($costSummary->isSpike && $costSummary->recentAverage !== null && $costSummary->baselineAverage !== null && $costSummary->percentChange !== null) {
                $checks['avg_cost_spike'] = [
                    'key' => 'avg_cost_spike',
                    'label' => 'Avg Package Cost Spike',
                    'description' => '$'.number_format($costSummary->recentAverage, 2).'/pkg (7d) vs $'.number_format($costSummary->baselineAverage, 2).' prior 30d',
                    'value' => '+'.number_format($costSummary->percentChange, 0).'%',
                    'active' => true,
                    'severity' => 'danger',
                    'icon' => 'heroicon-m-arrow-trending-up',
                    'url' => Dashboard::getUrl(['tab' => 'analytics']),
                ];
            }
        }

        $active = [];
        $clear = [];

        foreach ($checks as $item) {
            if ($item['active']) {
                $active[] = $item;
            } else {
                $clear[] = $item;
            }
        }

        // Danger items surface ahead of warnings while preserving relative order.
        usort($active, fn (array $a, array $b): int => ($a['severity'] === 'danger' ? 0 : 1) <=> ($b['severity'] === 'danger' ? 0 : 1));

        return [
            'active' => $active,
            'clear' => $clear,
        ];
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
            'on_hold' => Shipment::query()->openHeld()->count(),
            'on_hold_address_confirmed' => Shipment::query()->openHeldWithConfirmedAddress()->count(),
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
