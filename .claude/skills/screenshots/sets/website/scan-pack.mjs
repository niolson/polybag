// Pack mid-order: box scanned with its dimensions, live scale weight, and a
// five-line order part-way packed (socks 1 of 2), so Packed and Not Packed
// sit side by side. Generic scene: this shot is on the Shopify page too.
// Content pane only, trimmed to 5:4. The sidebar is collapsed so the item
// table is not scrolled sideways inside its card, and 1120 wide leaves the
// 5:4 frame tall enough for all five lines.
export const ratio = '1:1';
export const widths = { '1:1': 1120 };

export default async ({ go, php, freshPack, sidebar, scan, scale, shot }) => {
    const box = php('echo App\\Models\\BoxSize::where("label", "10x8x6")->value("id");');
    // The catalog shows Auto Ship off. It is a per-user preference; the
    // scratch instance has one user.
    php('App\\Models\\User::query()->update(["auto_ship_enabled" => false]);');

    await go(`/pack/${freshPack('SO-20412')}`);
    await sidebar('collapsed');
    await scale(2.35);
    await scan(`%B${box}`);
    await scan('209337000039'); // water bottle
    await scan('209337000015'); // trail socks, 1 of 2
    await scan('209337000053'); // headlamp
    await shot('scan-pack', { content: true, aspect: '5:4' });
};
