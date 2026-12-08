// Pack station mid-flow: box scanned, every item checked off, live scale weight.
// At 16:9 a 1440-wide frame ends inside the item table; 1600 fits all five lines.
export const widths = { '16:9': 1600 };

export default async ({ go, php, freshPack, sidebar, scan, scale, shot }) => {
    const box = php('echo App\\Models\\BoxSize::where("label", "10x8x6")->value("id");');

    await go(`/pack/${freshPack('SO-20412')}`);
    await sidebar('collapsed');
    await scale(3.85);
    await scan(`%B${box}`);
    await scan('209337000015'); // trail socks ×2
    await scan('209337000015');
    await scan('209337000039'); // water bottle
    await scan('209337000053'); // headlamp
    await scan('209337000060'); // dry bag
    await scan('209337000077'); // first aid kit
    await shot('01-pack');
};
