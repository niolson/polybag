// Batch Ship: today's finished label batch, bought within the shipping
// methods' rules across carriers, with its total.
// 1600 wide, so the totals and most of the batch's labels fit.
export const widths = { '16:9': 1600 };

export default async ({ go, php, sidebar, shot }) => {
    const batch = php('echo App\\Models\\LabelBatch::latest("id")->value("id");');

    await go(`/batch-shipments/${batch}`);
    await sidebar('collapsed');
    await shot('04-batch-ship');
};
