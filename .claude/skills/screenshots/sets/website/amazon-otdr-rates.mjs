// Ship, for an Amazon Prime order whose deliver-by is three business days
// out: Buy Shipping offers (Protected if late / Not protected) beside direct
// quotes that would arrive late, UPS Ground both ways. Cropped to the rate card.
// Amazon scene. 1600 wide makes the card about as wide as it is tall.
export const ratio = '16:10';
export const widths = { '16:10': 1600 };

export default async ({ go, php, freshPack, scan, scale, shot, page }) => {
    const box = php('echo App\\Models\\BoxSize::where("label", "10x10x10")->value("id");');
    const shipment = freshPack('114-3941826-7731452');

    await go(`/pack/${shipment}`);
    await scale(4.85);
    await scan(`%B${box}`);
    for (const barcode of JSON.parse(php(`echo App\\Models\\ShipmentItem::where("shipment_id", ${shipment})->with("product")->get()->flatMap(fn ($i) => array_fill(0, $i->quantity, $i->product->barcode))->toJson();`))) {
        await scan(barcode);
    }

    const pkg = php(`echo App\\Models\\Package::where("shipment_id", ${shipment})->where("status", "unshipped")->value("id");`);
    await go(`/ship/${pkg}`);
    await page.getByText('Select Shipping Rate').first().waitFor();
    await shot('amazon-otdr-rates', { selector: 'section.fi-section:has(h2:text-is("Select Shipping Rate"))', padding: 12 });
};
