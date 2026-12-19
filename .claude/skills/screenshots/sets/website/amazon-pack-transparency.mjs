// Pack, Amazon Prime order: one tumbler already packed with its Transparency
// code, the second scanned, and the code prompt open over the item list.
// Amazon scene. Content pane only, trimmed to 2:1. At 1440 a 2:1 pane ends
// above the item rows; 1760 at 16:9 leaves the prompt centered with the
// tumbler's row and its Transparency column visible below it.
export const ratio = '16:9';
export const widths = { '16:9': 1760 };

const CODE = 'AZ:7QK2M9XWPL4RTV8NHD3JB6CF5YG';

export default async ({ go, php, freshPack, scan, scale, shot }) => {
    const box = php('echo App\\Models\\BoxSize::where("label", "10x8x6")->value("id");');

    await go(`/pack/${freshPack('112-5068213-4419027')}`);
    await scale(3.3);
    await scan(`%B${box}`);
    await scan('204815001089'); // napkins, no Transparency
    await scan('204815001058'); // food wraps
    await scan('204815001034'); // tumbler 1 of 2: the prompt opens
    await scan(CODE, '[x-ref="transparencyInput"]');
    await scan('204815001034'); // tumbler 2 of 2: the prompt again
    await shot('amazon-pack-transparency', { content: true, aspect: '2:1' });
};
