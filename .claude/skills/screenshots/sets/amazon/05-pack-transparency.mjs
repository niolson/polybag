// Pack with a Transparency item: the code prompt open over the item list.
// A Pack page is short: narrower squares leave less empty space below it.
export const widths = { '1:1': 1080 };

export default async ({ go, php, freshPack, sidebar, scan, scale, shot }) => {
    const box = php('echo App\\Models\\BoxSize::where("label", "10x8x6")->value("id");');

    await go(`/pack/${freshPack('112-5068213-4419027')}`);
    await sidebar('collapsed'); // room for the Transparency column
    await scale(3.3);
    await scan(`%B${box}`);
    await scan('204815001058'); // food wraps
    await scan('204815001089'); // napkins, no Transparency
    await scan('204815001034'); // tumbler, needs a Transparency code
    await shot('05-pack-transparency');
};
