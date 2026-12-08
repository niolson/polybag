// Pack station mid-flow: box scanned, every item checked off, live scale weight.
// A Pack page is short: narrower squares leave less empty space below it.
export const widths = { '1:1': 1080 };

export default async ({ go, php, freshPack, sidebar, scan, scale, shot }) => {
    const box = php('echo App\\Models\\BoxSize::where("label", "10x10x10")->value("id");');

    await go(`/pack/${freshPack('114-3941826-7731452')}`);
    await sidebar('collapsed');
    await scale(4.85);
    await scan(`%B${box}`);
    await scan('204815001010'); // dripper
    await scan('204815001027'); // tea towels ×2
    await scan('204815001027');
    await scan('204815001058'); // food wraps
    await scan('204815001089'); // linen napkins
    await scan('204815001065'); // trivet
    await shot('01-pack-happy-path');
};
