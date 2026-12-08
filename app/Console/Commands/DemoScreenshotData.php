<?php

namespace App\Console\Commands;

use App\Enums\OtdrProtectedOrders;
use App\Enums\PostageSourceKind;
use App\Enums\UnlistedServices;
use App\Models\Product;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodPostageSource;
use App\Services\ClientContext;
use App\Services\Demo\ExampleShippingRules;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use JsonException;

/**
 * Loads a screenshot scene into a PolyBag running with fake carriers, for the
 * marketing screenshots the `screenshots` agent skill produces
 * (`.claude/skills/screenshots/`). A scene is a JSON file of curated products,
 * Amazon orders and settings, so a picture shows names and addresses chosen
 * for it rather than whatever a generator drew.
 *
 * Order dates are relative to now, so a scene loaded again weeks later still
 * has orders due today and tomorrow. Amazon's side runs through the fixture
 * connection of `demo:amazon-fixture`; the example rules are the demo's.
 *
 * Safe to run again: products and orders are found by SKU and order ID and
 * updated in place, and existing rules are left alone.
 */
class DemoScreenshotData extends Command
{
    protected $signature = 'demo:screenshot-data
        {scene : Path to a scene JSON file}';

    protected $description = '[Internal] Load a curated screenshot scene: products, Amazon orders, OTDR protection and example rules (needs FAKE_CARRIERS=true)';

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

        if (($scene['example_rules'] ?? false) === true) {
            foreach (app(ExampleShippingRules::class)->provision() as $name => $outcome) {
                $this->components->twoColumnDetail("Rule {$name}", $outcome);
            }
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

        $skus = collect($scene['products'] ?? [])->pluck('sku');
        $unknown = collect($scene['amazon_orders'] ?? [])
            ->flatMap(fn (array $order): array => array_column($order['lines'] ?? [], 'sku'))
            ->diff($skus)
            ->unique();

        if ($unknown->isNotEmpty()) {
            $this->components->error('Orders name SKUs the scene has no product for: '.$unknown->implode(', '));

            return null;
        }

        return $scene;
    }
}
