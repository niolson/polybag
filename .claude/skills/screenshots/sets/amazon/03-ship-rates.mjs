// Ship: Buy Shipping offers (OTDR badges, "via Amazon") beside direct quotes,
// with the rule badges. The heavy order trips "Heavy packages (10+ lbs): UPS
// Ground", so automation's choice and what it skipped are both labelled.
const ORDER = process.env.SHIP_ORDER ?? '111-4417760-3368102';

export default async ({ go, php, freshPack, scan, scale, shot, page }) => {
    const box = php('echo App\\Models\\BoxSize::where("label", "16x12x8")->value("id");');
    const shipment = freshPack(ORDER);

    await go(`/pack/${shipment}`);
    await scale(11.4);
    await scan(`%B${box}`);
    for (const line of JSON.parse(php(`echo App\\Models\\ShipmentItem::where("shipment_id", ${shipment})->with("product")->get()->flatMap(fn ($i) => array_fill(0, $i->quantity, $i->product->barcode))->toJson();`))) {
        await scan(line);
    }

    const pkg = php(`echo App\\Models\\Package::where("shipment_id", ${shipment})->where("status", "unshipped")->value("id");`);
    await go(`/ship/${pkg}`);
    await page.getByText('Select Shipping Rate').first().waitFor();
    await shot('03-ship-rates');
};
