// View Label Batch: today's finished Batch Ship run, every label bought,
// the total cost, and per-label tracking, carrier and service.
// Generic scene (the batch comes from its history). Content pane, 4:3.
export const ratio = '4:3';
export const widths = { '4:3': 1256 };

export default async ({ go, php, shot }) => {
    const batch = php('echo App\\Models\\LabelBatch::latest("id")->value("id");');
    // A batch is printed right after it is bought. Acknowledge its labels
    // through the label workflow, as the print bridge would, so the "ready
    // to print" notice does not push the labels out of frame.
    php(`$workflow = app(App\\Contracts\\PackageLabelWorkflow::class); foreach (App\\Models\\LabelBatch::findOrFail(${batch})->unprintedItems()->with("package")->get() as $item) { $workflow->markLabelPrinted($item->package); }`);

    await go(`/batch-shipments/${batch}`);
    await shot('label-batch', { content: true, aspect: '4:3' });
};
