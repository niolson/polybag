// Ship: USPS, UPS and FedEx quotes side by side, with the rule badges. The
// 12.8 lb order trips "Heavy packages (10+ lbs): UPS Ground", so automation's
// choice and the cheaper rates it skipped are both labelled.
// 1600 wide, so the rates and the rules that matched fit above the fold.
export const widths = { '16:9': 1600 };

export default async ({ go, php, freshPack, scan, scale, shot, page }) => {
    const box = php('echo App\\Models\\BoxSize::where("label", "16x12x8")->value("id");');
    const shipment = freshPack('SO-20415');

    await go(`/pack/${shipment}`);
    await scale(13.4);
    await scan(`%B${box}`);
    await scan('209337000145'); // dutch oven
    await scan('209337000046'); // camp mugs ×2
    await scan('209337000046');

    const pkg = php(`echo App\\Models\\Package::where("shipment_id", ${shipment})->where("status", "unshipped")->value("id");`);
    await go(`/ship/${pkg}`);
    await page.getByText('Select Shipping Rate').first().waitFor();
    await shot('02-ship-rates');
};
