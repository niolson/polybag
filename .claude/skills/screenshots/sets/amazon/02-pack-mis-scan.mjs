// The full-screen stop alert after a scan of something not on the order.
// Same frame as shot 1, so the two read as a pair.
export const widths = { '1:1': 1080 };

export default async ({ go, php, freshPack, sidebar, scan, scale, shot }) => {
    const box = php('echo App\\Models\\BoxSize::where("label", "10x10x10")->value("id");');

    await go(`/pack/${freshPack('114-3941826-7731452')}`);
    await sidebar('collapsed');
    await scale(1.85);
    await scan(`%B${box}`);
    await scan('204815001010'); // dripper, on the order
    await scan('204815001072'); // storage jars, not on the order
    await shot('02-pack-mis-scan');
};
