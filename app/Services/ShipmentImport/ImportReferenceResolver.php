<?php

namespace App\Services\ShipmentImport;

use App\Models\Channel;
use App\Models\ChannelAlias;
use App\Models\Client;
use App\Models\Product;
use App\Models\ShippingMethod;
use App\Models\ShippingMethodAlias;
use App\Services\ClientContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ImportReferenceResolver
{
    /** @var array<string, int> */
    private array $channelCache = [];

    /** @var array<string, ?int> */
    private array $shippingMethodCache = [];

    /** @var array<string, int> */
    private array $productCache = [];

    /** @var array<int, true> */
    private array $channelIds = [];

    /** @var array<int, true> */
    private array $shippingMethodIds = [];

    private ?int $warmedClientId = null;

    /**
     * Product upserts this run already applied, keyed by client, SKU and the
     * product fields the line writes. A drop sells one SKU on thousands of orders; the same line
     * again would read and save the same Product to no effect.
     *
     * @var array<string, int>
     */
    private array $appliedProductUpserts = [];

    public function warm(?Client $client = null): void
    {
        $client ??= app(ClientContext::class)->default();

        $this->channelCache = [];
        $this->shippingMethodCache = [];
        $this->productCache = [];
        $this->appliedProductUpserts = [];

        // A reference resolves through the client's aliases only. The source's
        // value is its own code, not a PolyBag key: matching it against IDs
        // would send an ERP's "1" to whichever method PolyBag numbered 1, over
        // the alias the client set for it, and hide it from the unmapped pages.
        ChannelAlias::where('client_id', $client->id)->get()->each(function (ChannelAlias $alias): void {
            $this->channelCache[self::codeKey($alias->reference)] = $alias->channel_id;
        });

        $this->channelIds = array_fill_keys(Channel::pluck('id')->all(), true);

        ShippingMethodAlias::where('client_id', $client->id)->get()->each(function (ShippingMethodAlias $alias): void {
            $this->shippingMethodCache[self::codeKey($alias->reference)] = $alias->shipping_method_id;
        });

        $this->shippingMethodIds = array_fill_keys(ShippingMethod::pluck('id')->all(), true);

        Product::where('client_id', $client->id)->pluck('id', 'sku')->each(function (int $id, string $sku): void {
            $this->productCache[$sku] = $id;
        });

        $this->warmedClientId = $client->id;
    }

    public function shippingMethodIdFor(array $data, ?Client $client = null): ?int
    {
        $code = self::codeKey($data['shipping_method_id'] ?? null);

        if ($code === '') {
            return null;
        }

        $this->ensureWarm($client);

        return $this->shippingMethodCache[$code] ?? null;
    }

    /**
     * A PolyBag shipping method ID taken from the source's own settings (the
     * Default Shipping Method a Shopify or Amazon connection is configured
     * with), when that method still exists. Never for an imported reference.
     */
    public function existingShippingMethodId(mixed $id, ?Client $client = null): ?int
    {
        return $this->existingId($id, $client, fn (): array => $this->shippingMethodIds);
    }

    /**
     * A PolyBag channel ID taken from the source's own settings (the Channel a
     * Shopify or Amazon connection is configured with), when that channel
     * still exists. Never for an imported reference.
     */
    public function existingChannelId(mixed $id, ?Client $client = null): ?int
    {
        return $this->existingId($id, $client, fn (): array => $this->channelIds);
    }

    /**
     * @param  callable(): array<int, true>  $ids
     */
    private function existingId(mixed $id, ?Client $client, callable $ids): ?int
    {
        if (! is_numeric($id) || (string) (int) $id !== trim((string) $id)) {
            return null;
        }

        $this->ensureWarm($client);

        return isset($ids()[(int) $id]) ? (int) $id : null;
    }

    public function channelIdFor(array $data, ?Client $client = null): ?int
    {
        $code = self::codeKey($data['channel_id'] ?? null);

        if ($code === '') {
            return null;
        }

        $this->ensureWarm($client);

        return $this->channelCache[$code] ?? null;
    }

    /**
     * A method or channel code as it is matched to an alias. The Unmapped pages
     * and the aliases' unique index use MySQL's comparison, which ignores case
     * and trailing spaces; an exact match here would leave an order unmapped
     * and off those pages.
     */
    private static function codeKey(mixed $code): string
    {
        return mb_strtolower(trim((string) $code));
    }

    /**
     * @return array{id: int|null, created: bool, updated: bool}
     */
    public function productIdFor(array $itemData, ?Client $client = null): array
    {
        $client ??= app(ClientContext::class)->default();
        $sku = $itemData['sku'] ?? null;

        // The same blank the Product model stores as NULL: a whitespace SKU would
        // otherwise make a new SKU-less Product on every import.
        if (blank($sku)) {
            return ['id' => null, 'created' => false, 'updated' => false];
        }

        // Looked up as a number, MySQL would match 12345 to a SKU of "12345-RED".
        $sku = (string) $sku;

        if (config('shipment-import.behavior.auto_update_products', true)) {
            // A blank is "no value", whichever source sent it: an empty column
            // (many ERP schemas, and SQL Server's NOT NULL DEFAULT '') must leave
            // a hand-entered part number or origin alone, as Shopify's empty
            // metafields do. `filled()` keeps `false`, so is_media survives.
            $weight = $itemData['weight'] ?? null;
            $updateData = array_filter([
                'name' => $itemData['name'] ?? $sku,
                'description' => $itemData['description'] ?? null,
                'barcode' => $itemData['barcode'] ?? null,
                // MySQL stores a padded number, but the model's decimal cast refuses it.
                'weight' => is_string($weight) ? trim($weight) : $weight,
                // Only a catalog sync sends one, from the store's price (`manual-ship-contents/03`).
                'customs_value' => $itemData['customs_value'] ?? null,
                'hs_tariff_number' => $itemData['hs_tariff_number'] ?? null,
                'country_of_origin' => $itemData['country_of_origin'] ?? null,
                'manufacturer_part_number' => $itemData['manufacturer_part_number'] ?? null,
                'gtin' => $itemData['gtin'] ?? null,
                'identifiers_checked_at' => $itemData['identifiers_checked_at'] ?? null,
                'is_media' => $this->mediaFlagFrom($itemData, $sku),
            ], filled(...));

            $upsertKey = $client->id."\0".$sku."\0".md5(serialize([$updateData, $this->fillOnlyFieldsFrom($itemData)]));

            if (isset($this->appliedProductUpserts[$upsertKey])) {
                return ['id' => $this->appliedProductUpserts[$upsertKey], 'created' => false, 'updated' => false];
            }

            $key = ['client_id' => $client->id, 'sku' => $sku];
            $product = Product::query()->where($key)->first();

            if ($product === null) {
                try {
                    $product = Product::query()->withSavepointIfNeeded(
                        fn (): Product => Product::create([...$key, ...$updateData, 'active' => true]),
                    );

                    $this->productCache[$sku] = $product->id;
                    $this->rememberProductUpsert($upsertKey, $product->id);

                    return ['id' => $product->id, 'created' => true, 'updated' => false];
                } catch (UniqueConstraintViolationException $e) {
                    // Another writer inserted the SKU after the read. A plain read would
                    // still miss it inside a MySQL transaction, whose snapshot predates
                    // that row; a locking read sees the latest committed one.
                    $product = Product::query()->where($key)->lockForUpdate()->first() ?? throw $e;
                }
            }

            foreach ($this->fillOnlyFieldsFrom($itemData) as $field) {
                if (filled($product->getAttribute($field))) {
                    unset($updateData[$field]);
                }
            }

            $product->fill(array_merge($updateData, ['active' => true]))->save();

            $this->productCache[$sku] = $product->id;
            $this->rememberProductUpsert($upsertKey, $product->id);

            return [
                'id' => $product->id,
                'created' => $product->wasRecentlyCreated,
                'updated' => ! $product->wasRecentlyCreated && $this->changedBeyondLookupStamp($product),
            ];
        }

        $this->ensureWarm($client);

        return [
            'id' => $this->productCache[$sku] ?? null,
            'created' => false,
            'updated' => false,
        ];
    }

    /**
     * Remember an applied upsert until the transaction it was written in rolls
     * back: a deadlocked page is retried with this resolver, and a remembered
     * write that was undone would be skipped on the retry.
     */
    private function rememberProductUpsert(string $key, int $productId): void
    {
        $this->appliedProductUpserts[$key] = $productId;

        if (DB::transactionLevel() > 0) {
            DB::afterRollBack(function (): void {
                $this->appliedProductUpserts = [];
            });
        }
    }

    /**
     * Whether the save changed anything but the record that a source looked the
     * Product up. A stamp alone is bookkeeping, not an update to report.
     */
    private function changedBeyondLookupStamp(Product $product): bool
    {
        return array_diff_key($product->getChanges(), array_flip([
            'identifiers_checked_at',
            $product->getUpdatedAtColumn(),
        ])) !== [];
    }

    /**
     * The product fields a source asks to write only when the Product has no value yet,
     * so its data fills gaps without replacing what someone entered by hand.
     *
     * @param  array<string, mixed>  $itemData
     * @return list<string>
     */
    private function fillOnlyFieldsFrom(array $itemData): array
    {
        $fields = $itemData['_fill_only'] ?? [];

        return is_array($fields) ? array_values(array_filter($fields, is_string(...))) : [];
    }

    /**
     * Read the seller's media declaration from a mapped `is_media` column. Null — the
     * field unmapped, the column NULL, or a value we cannot read — leaves the product's
     * flag as it is, so an import never clears a flag someone set by hand.
     *
     * @param  array<string, mixed>  $itemData
     */
    private function mediaFlagFrom(array $itemData, string $sku): ?bool
    {
        $value = $itemData['is_media'] ?? null;

        if ($value === null || is_bool($value)) {
            return $value;
        }

        $normalized = is_scalar($value) ? strtolower(trim((string) $value)) : null;

        if (in_array($normalized, ['1', 'true', 't', 'yes', 'y', 'on'], true)) {
            return true;
        }

        if (in_array($normalized, ['0', 'false', 'f', 'no', 'n', 'off'], true)) {
            return false;
        }

        Log::warning('Unrecognized media flag on import; product flag left unchanged', [
            'sku' => $sku,
            'value' => is_scalar($value) ? $value : get_debug_type($value),
        ]);

        return null;
    }

    private function ensureWarm(?Client $client = null): void
    {
        $client ??= app(ClientContext::class)->default();

        if ($this->warmedClientId !== $client->id) {
            $this->warm($client);
        }
    }
}
