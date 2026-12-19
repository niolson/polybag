<?php

namespace App\Console\Commands;

use App\Enums\OtdrProtectedOrders;
use App\Enums\PackageStatus;
use App\Enums\PostageSourceKind;
use App\Enums\Role;
use App\Enums\ShipmentStatus;
use App\Enums\UnlistedServices;
use App\Models\BoxSize;
use App\Models\CarrierService;
use App\Models\Channel;
use App\Models\Location;
use App\Models\Package;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodPostageSource;
use App\Models\User;
use App\Services\BatchLabelService;
use App\Services\ClientContext;
use App\Services\Demo\ExampleShippingRules;
use App\Services\SettingsService;
use App\Services\TrackingService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;
use JsonException;

/**
 * Loads a screenshot scene into a PolyBag running with fake carriers, for the
 * marketing screenshots the `screenshots` agent skill produces
 * (`.claude/skills/screenshots/`). A scene is a JSON file of curated products,
 * orders and settings, so a picture shows names and addresses chosen for it
 * rather than whatever a generator drew. Orders are Amazon orders
 * (`amazon_orders`), open Shipments from the scene's own sales channels
 * (`shipments`), or shipped history (`history`). `method_services` adds
 * catalog services to a method's list, by carrier and service code.
 *
 * Order dates are relative to now, so a scene loaded again weeks later still
 * has orders due today and tomorrow. Amazon's side runs through the fixture
 * connection of `demo:amazon-fixture`; the example rules are the demo's.
 * History is bought through Batch Ship with the clock set back to each day,
 * so it holds the Labels, quotes and Label Batches a real purchase writes,
 * then tracked through the fake carriers.
 *
 * Safe to run again: products and orders are found by SKU and order ID and
 * updated in place, and existing rules are left alone. History is bought
 * once: a scene loaded again leaves the history it finds.
 */
class DemoScreenshotData extends Command
{
    protected $signature = 'demo:screenshot-data
        {scene : Path to a scene JSON file}';

    protected $description = '[Internal] Load a curated screenshot scene: products, orders, shipped history, OTDR protection and example rules (needs FAKE_CARRIERS=true)';

    /** Where the expanded Amazon orders are written for `demo:amazon-fixture`. */
    private const ORDERS_PATH = 'amazon-fixture/screenshot-scene.json';

    public function handle(ClientContext $clients, SettingsService $settings): int
    {
        if (! config('app.fake_carriers')) {
            $this->components->error('FAKE_CARRIERS is off. A screenshot scene needs fake carriers, so nothing was loaded.');

            return self::FAILURE;
        }

        if (app()->isProduction()) {
            $this->components->error('This is a production install. Screenshot scenes are for a scratch install only.');

            return self::FAILURE;
        }

        $scene = $this->readScene((string) $this->argument('scene'));

        if ($scene === null) {
            return self::FAILURE;
        }

        $methodName = (string) ($scene['shipping_method'] ?? ExampleShippingRules::ROUTING_METHOD);
        $method = ShippingMethod::query()->where('name', $methodName)->first();

        if (! $method) {
            $this->components->error("No shipping method is named '{$methodName}'.");

            return self::FAILURE;
        }

        foreach ($scene['settings'] ?? [] as $key => $value) {
            $settings->set((string) $key, $value, is_bool($value) ? 'boolean' : null);
        }

        $clientId = $clients->default()->id;

        foreach ($scene['products'] ?? [] as $product) {
            Product::query()->updateOrCreate(
                ['client_id' => $clientId, 'sku' => $product['sku']],
                [
                    'name' => $product['name'],
                    'barcode' => $product['barcode'],
                    'weight' => $product['weight'],
                    'customs_value' => $product['value'],
                    'country_of_origin' => $product['country_of_origin'] ?? 'US',
                    'active' => true,
                ],
            );
        }

        $this->components->twoColumnDetail('Products', (string) count($scene['products'] ?? []));

        if (array_key_exists('otdr_protection', $scene)) {
            $this->allowAmazonPostage($method, $scene['otdr_protection']);
        }

        foreach ($scene['method_services'] ?? [] as $name => $services) {
            if (! $this->addMethodServices(ShippingMethod::query()->where('name', $name)->sole(), $services)) {
                return self::FAILURE;
            }
        }

        if (($scene['example_rules'] ?? false) === true) {
            foreach (app(ExampleShippingRules::class)->provision() as $name => $outcome) {
                $this->components->twoColumnDetail("Rule {$name}", $outcome);
            }
        }

        $now = CarbonImmutable::now(Location::timezone());

        foreach ($scene['shipments'] ?? [] as $order) {
            $this->upsertShipment($order, $clientId, $method, $now->subMinutes((int) ($order['placed_minutes_ago'] ?? 60)), $now);
        }

        if (isset($scene['shipments'])) {
            $this->components->twoColumnDetail('Open shipments', (string) count($scene['shipments']));
        }

        if (isset($scene['history']) && ! $this->buyHistory($scene['history'], $clientId, $method, $now)) {
            return self::FAILURE;
        }

        $orders = $scene['amazon_orders'] ?? [];

        if ($orders === []) {
            return self::SUCCESS;
        }

        $products = collect($scene['products'] ?? [])->keyBy('sku');
        $now = CarbonImmutable::now();

        Storage::disk('local')->put(self::ORDERS_PATH, (string) json_encode(
            array_map(fn (array $order): array => $this->amazonOrder($order, $products->all(), $now), $orders),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        ));

        return $this->call('demo:amazon-fixture', [
            'orders' => Storage::disk('local')->path(self::ORDERS_PATH),
            '--shipping-method' => $method->name,
            '--import' => true,
        ]);
    }

    /**
     * Add catalog services to `$method`'s list, alongside the ones it has, so
     * a scene can quote services its starter set leaves out.
     *
     * @param  list<array{carrier: string, service_code: string}>  $services
     */
    private function addMethodServices(ShippingMethod $method, array $services): bool
    {
        foreach ($services as $service) {
            $catalogService = CarrierService::query()
                ->where('service_code', $service['service_code'])
                ->whereHas('carrier', fn (Builder $carrier): Builder => $carrier->where('name', $service['carrier']))
                ->first();

            if (! $catalogService) {
                $this->components->error("No {$service['carrier']} service has the code '{$service['service_code']}'.");

                return false;
            }

            $method->carrierServices()->syncWithoutDetaching([$catalogService->id]);
            $this->components->twoColumnDetail("{$method->name}: {$catalogService->name}", 'listed');
        }

        return true;
    }

    /**
     * Let `$method` buy Amazon Buy Shipping, requiring OTDR protection on the
     * order kinds given.
     *
     * @param  list<string>  $protectedOrders  {@see OtdrProtectedOrders} values
     */
    private function allowAmazonPostage(ShippingMethod $method, array $protectedOrders): void
    {
        ShippingMethodPostageSource::query()->updateOrCreate(
            ['shipping_method_id' => $method->id, 'source_kind' => PostageSourceKind::Amazon],
            [
                'unlisted_services' => UnlistedServices::Any,
                'otdr_protection_orders' => array_map(OtdrProtectedOrders::from(...), $protectedOrders),
            ],
        );

        $this->components->twoColumnDetail("{$method->name}: Amazon Buy Shipping", 'OTDR protection for '.($protectedOrders === [] ? 'no orders' : implode(', ', $protectedOrders)));
    }

    /**
     * A scene order as an Orders API v2026-01-01 `Order`, the shape
     * `demo:amazon-fixture` loads.
     *
     * @param  array<string, mixed>  $order
     * @param  array<string, array<string, mixed>>  $products  by SKU
     * @return array<string, mixed>
     */
    private function amazonOrder(array $order, array $products, CarbonImmutable $now): array
    {
        $created = $now->subMinutes((int) ($order['placed_minutes_ago'] ?? 60));
        $shipBy = $this->businessDaysAfter($now, (int) ($order['ship_by_business_days'] ?? 1));
        $deliverBy = $this->businessDaysAfter($shipBy, (int) ($order['deliver_by_business_days'] ?? 3));
        $prime = (bool) ($order['prime'] ?? false);
        $recipient = $order['recipient'];

        return [
            'orderId' => $order['order_id'],
            'createdTime' => $created->utc()->toIso8601ZuluString(),
            'lastUpdatedTime' => $created->addMinute()->utc()->toIso8601ZuluString(),
            'programs' => $prime ? ['PRIME'] : [],
            'salesChannel' => ['channelName' => 'AMAZON', 'marketplaceId' => 'ATVPDKIKX0DER'],
            'buyer' => ['buyerEmail' => substr(md5((string) $order['order_id']), 0, 16).'@marketplace.amazon.com'],
            'recipient' => ['deliveryAddress' => array_filter([
                'name' => $recipient['name'],
                'addressLine1' => $recipient['address1'],
                'addressLine2' => $recipient['address2'] ?? null,
                'city' => $recipient['city'],
                'stateOrRegion' => $recipient['state'],
                'postalCode' => $recipient['postal_code'],
                'countryCode' => $recipient['country'] ?? 'US',
                'addressType' => ($recipient['residential'] ?? true) ? 'RESIDENTIAL' : 'COMMERCIAL',
            ], fn (mixed $value): bool => $value !== null)],
            'fulfillment' => [
                'fulfillmentStatus' => 'UNSHIPPED',
                'fulfilledBy' => 'MERCHANT',
                'fulfillmentServiceLevel' => $prime ? 'STANDARD' : 'FREE_ECONOMY',
                'shipByWindow' => ['earliestDateTime' => $created->utc()->toIso8601ZuluString(), 'latestDateTime' => $shipBy->utc()->toIso8601ZuluString()],
                'deliverByWindow' => ['earliestDateTime' => $deliverBy->subDay()->utc()->toIso8601ZuluString(), 'latestDateTime' => $deliverBy->utc()->toIso8601ZuluString()],
            ],
            'orderItems' => array_map(fn (array $line, int $index): array => [
                'orderItemId' => sprintf('%s%02d', substr(preg_replace('/\D/', '', (string) $order['order_id']) ?? '', -12), $index),
                'quantityOrdered' => (int) $line['quantity'],
                'programs' => ($line['transparency'] ?? false) ? ['TRANSPARENCY'] : [],
                'product' => ['sellerSku' => $line['sku'], 'title' => $products[$line['sku']]['name']],
                'fulfillment' => ['quantityFulfilled' => 0],
                'proceeds' => ['breakdowns' => [[
                    'type' => 'ITEM',
                    'subtotal' => ['amount' => number_format((float) $products[$line['sku']]['value'] * (int) $line['quantity'], 2, '.', ''), 'currencyCode' => 'USD'],
                ]]],
            ], $order['lines'], array_keys($order['lines'])),
        ];
    }

    /**
     * An open Shipment from one of the scene's own sales channels, as an
     * import leaves it before address validation, found again by reference.
     * Its channel is made the first time a scene names it.
     *
     * @param  array<string, mixed>  $order  `reference`, `recipient` and `lines`; optionally `channel`, `shipping_method`, `ship_by_business_days` and `deliver_by_business_days`
     */
    private function upsertShipment(array $order, int $clientId, ShippingMethod $defaultMethod, CarbonImmutable $orderedAt, CarbonImmutable $from): Shipment
    {
        $recipient = $order['recipient'];
        [$firstName, $lastName] = array_pad(explode(' ', (string) $recipient['name'], 2), 2, '');
        $shipBy = $this->businessDaysAfter($from, (int) ($order['ship_by_business_days'] ?? 1));
        $deliverBy = $this->businessDaysAfter($shipBy, (int) ($order['deliver_by_business_days'] ?? 3));
        $products = Product::query()
            ->where('client_id', $clientId)
            ->whereIn('sku', array_column($order['lines'], 'sku'))
            ->get()
            ->keyBy('sku');
        $method = isset($order['shipping_method'])
            ? ShippingMethod::query()->where('name', $order['shipping_method'])->firstOrFail()
            : $defaultMethod;

        $shipment = Shipment::query()->firstOrNew(['client_id' => $clientId, 'shipment_reference' => (string) $order['reference']]);

        if (! $shipment->exists) {
            $shipment->status = ShipmentStatus::Open;
            $shipment->created_at = $orderedAt;
        }

        $shipment->fill([
            'location_id' => Location::getDefault()?->id,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'company' => $recipient['company'] ?? null,
            'address1' => $recipient['address1'],
            'address2' => $recipient['address2'] ?? null,
            'city' => $recipient['city'],
            'state_or_province' => $recipient['state'],
            'postal_code' => $recipient['postal_code'],
            'country' => $recipient['country'] ?? 'US',
            'residential' => $recipient['residential'] ?? true,
            'value' => round(collect($order['lines'])->sum(fn (array $line): float => (float) $products[$line['sku']]->customs_value * (int) $line['quantity']), 2),
            'currency' => 'USD',
            'shipping_method_id' => $method->id,
            'channel_id' => Channel::query()->firstOrCreate(['name' => (string) ($order['channel'] ?? 'Web Store')], ['active' => true])->id,
            'ordered_at' => $orderedAt,
            'ship_by' => $shipBy->toDateString(),
            'deliver_by' => $deliverBy->toDateString(),
        ])->save();

        foreach ($order['lines'] as $line) {
            $product = $products[$line['sku']];
            $shipment->shipmentItems()->updateOrCreate(
                ['product_id' => $product->id],
                ['quantity' => (int) $line['quantity'], 'value' => $product->customs_value],
            );
        }

        $shipment->shipmentItems()->whereNotIn('product_id', $products->pluck('id'))->delete();

        return $shipment;
    }

    /**
     * Weeks of shipped orders for the Dashboard, the reports and Label
     * Batches: each past weekday's orders are placed that morning and bought
     * together through Batch Ship that afternoon, with the clock set back to
     * then, so every row is one a real purchase writes. Orders, recipients
     * and daily counts are the scene's own, taken in turn.
     *
     * Bought once. History found from an earlier load is left alone: dates
     * would move only by rebuilding the database.
     *
     * @param  array<string, mixed>  $history  `days`, `box`, `reference_prefix`, `reference_start`, `packages_per_weekday` (today first, then back in time, repeating), `orders` and `recipients`
     */
    private function buyHistory(array $history, int $clientId, ShippingMethod $defaultMethod, CarbonImmutable $now): bool
    {
        $prefix = (string) $history['reference_prefix'];
        $start = (int) $history['reference_start'];

        if (Shipment::query()->where('client_id', $clientId)->where('shipment_reference', $prefix.$start)->exists()) {
            $this->components->twoColumnDetail('History', 'already loaded; rebuild the database to move it forward');

            return true;
        }

        // The weekdays to ship on, newest first, with how many orders each.
        $days = [];
        $counts = $history['packages_per_weekday'];

        for ($back = 0; $back < (int) $history['days']; $back++) {
            $day = $now->subDays($back);

            if (! $day->isWeekend()) {
                $boughtAt = $day->setTime(14, 30);
                $days[] = [
                    'day' => $day,
                    'bought_at' => $back === 0 && $boughtAt->greaterThan($now->subMinutes(45)) ? $now->subMinutes(45) : $boughtAt,
                    'count' => (int) $counts[count($days) % count($counts)],
                ];
            }
        }

        if ($days === []) {
            return true;
        }

        $user = User::query()->where('role', Role::Admin)->where('active', true)->orderBy('id')->first();
        $box = BoxSize::query()->where('label', $history['box'])->first();

        if (! $user || ! $box) {
            $this->components->error($user ? "No box size is labelled '{$history['box']}'." : 'History is bought by an admin, and there is none: create the screenshot user first.');

            return false;
        }

        // A history order never takes over another Shipment, such as one of the scene's open orders.
        $references = array_map(fn (int $n): string => $prefix.($start + $n), range(0, max(0, array_sum(array_column($days, 'count')) - 1)));
        $taken = Shipment::query()->where('client_id', $clientId)->whereIn('shipment_reference', $references)->pluck('shipment_reference');

        if ($taken->isNotEmpty()) {
            $this->components->error('History references are taken by other shipments ('.$taken->implode(', ').'): move reference_start.');

            return false;
        }

        // Placed oldest first, so references count up with time.
        $made = 0;
        $byDay = [];

        foreach (array_reverse($days) as $day) {
            $ids = [];

            for ($i = 0; $i < $day['count']; $i++, $made++) {
                $ids[] = $this->upsertShipment([
                    ...$history['orders'][$made % count($history['orders'])],
                    'reference' => $prefix.($start + $made),
                    'recipient' => $history['recipients'][$made % count($history['recipients'])],
                    'ship_by_business_days' => 0,
                ], $clientId, $defaultMethod, $day['bought_at']->subMinutes(90 + ($made * 37) % 300), $day['day'])->id;
            }

            $byDay[] = ['bought_at' => $day['bought_at'], 'ids' => $ids];
        }

        $this->callSilently('shipments:validate');

        // The labels are bought here and now, at each day's time, not by a worker later.
        config(['queue.default' => 'sync']);
        $bought = 0;
        $failed = 0;
        $frozenAt = Carbon::getTestNow();

        try {
            foreach ($byDay as $day) {
                Carbon::setTestNow($day['bought_at']);
                $batch = app(BatchLabelService::class)
                    ->createBatch(Shipment::query()->whereKey($day['ids'])->get(), $box, $user, 'pdf', null)
                    ->batch?->refresh();
                $bought += $batch->successful_shipments ?? 0;
                $failed += $batch->failed_shipments ?? 0;
            }
        } finally {
            Carbon::setTestNow($frozenAt);
        }

        // Each batch told its user it finished; weeks on, they have read them.
        $user->unreadNotifications()->update(['read_at' => $now]);

        // Tracked once, now: most of it delivered, the last few days' still on the way.
        Package::query()
            ->where('status', PackageStatus::Shipped)
            ->whereHas('shipment', fn ($query) => $query->whereIn('shipment_reference', $references))
            ->each(fn (Package $package) => app(TrackingService::class)->refreshPackage($package));

        $this->callSilently('stats:aggregate', [
            '--from' => end($days)['day']->toDateString(),
            '--to' => $now->toDateString(),
        ]);

        $this->components->twoColumnDetail('History', "{$bought} labels over ".count($days).' weekdays'.($failed > 0 ? ", {$failed} not bought" : ''));

        return true;
    }

    /**
     * The end of the day `$days` business days after `$from`; zero is the
     * end of `$from` itself.
     */
    private function businessDaysAfter(CarbonImmutable $from, int $days): CarbonImmutable
    {
        $day = $from->setTime(23, 59, 59);

        while ($days > 0) {
            $day = $day->addDay();

            if (! $day->isWeekend()) {
                $days--;
            }
        }

        return $day;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readScene(string $path): ?array
    {
        if (! is_file($path)) {
            $this->components->error("No file at {$path}.");

            return null;
        }

        try {
            $scene = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $this->components->error("{$path} is not valid JSON: {$e->getMessage()}");

            return null;
        }

        if (! is_array($scene)) {
            $this->components->error("{$path} must hold a JSON object.");

            return null;
        }

        $orders = collect([...$scene['amazon_orders'] ?? [], ...$scene['shipments'] ?? [], ...$scene['history']['orders'] ?? []]);
        $unknown = $orders
            ->flatMap(fn (array $order): array => array_column($order['lines'] ?? [], 'sku'))
            ->diff(collect($scene['products'] ?? [])->pluck('sku'))
            ->unique();

        if ($unknown->isNotEmpty()) {
            $this->components->error('Orders name SKUs the scene has no product for: '.$unknown->implode(', '));

            return null;
        }

        $unknownMethods = $orders->pluck('shipping_method')
            ->merge(array_keys($scene['method_services'] ?? []))
            ->filter()
            ->unique()
            ->diff(ShippingMethod::query()->pluck('name'));

        if ($unknownMethods->isNotEmpty()) {
            $this->components->error('The scene names shipping methods that do not exist: '.$unknownMethods->implode(', '));

            return null;
        }

        return $scene;
    }
}
