<?php

use App\Enums\AmazonChannelType;
use App\Enums\PostageSourceKind;
use App\Models\DataSource;
use App\Models\ShippingOffer;
use App\Services\AmazonBuyShippingService;

it('names the kind of source that sold it, as a rate names its own', function (Closure $offer, PostageSourceKind $kind): void {
    expect($offer()->fresh()->sourceKind())->toBe($kind);
})->with([
    'a carrier account' => [fn (): ShippingOffer => ShippingOffer::factory()->direct()->create(), PostageSourceKind::Direct],
    'Buy Shipping for an Amazon order' => [fn (): ShippingOffer => ShippingOffer::factory()->create([
        'postage_data_source_id' => DataSource::factory()->amazon()->create()->id,
        'purchase_context' => [AmazonBuyShippingService::CHANNEL_TYPE_KEY => AmazonChannelType::Amazon->value],
    ]), PostageSourceKind::Amazon],
    // Sold on an Amazon connection, but a direct sale (`carrier-catalog-reset/15`).
    'Amazon Shipping for another channel\'s order' => [fn (): ShippingOffer => ShippingOffer::factory()->create([
        'postage_data_source_id' => DataSource::factory()->amazon()->create()->id,
        'purchase_context' => [AmazonBuyShippingService::CHANNEL_TYPE_KEY => AmazonChannelType::External->value],
    ]), PostageSourceKind::Direct],
    'an Amazon connection that recorded no channel' => [fn (): ShippingOffer => ShippingOffer::factory()->create([
        'postage_data_source_id' => DataSource::factory()->amazon()->create()->id,
    ]), PostageSourceKind::Amazon],
    'a Shopify connection' => [fn (): ShippingOffer => ShippingOffer::factory()->create([
        'postage_data_source_id' => DataSource::factory()->shopify()->create()->id,
    ]), PostageSourceKind::Shopify],
]);
