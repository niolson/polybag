// Generate Pick Batch: wave filters narrowed to today's Web Store ground
// orders, with the live preview of what the batch will hold.
export default async ({ go, php, page, settle, shot }) => {
    const channel = php('echo App\\Models\\Channel::where("name", "Web Store")->value("id");');
    const method = php('echo App\\Models\\ShippingMethod::where("name", "Standard Ground")->value("id");');

    await go(`/generate-pick-batch?channel_ids[]=${channel}&shipping_method_ids[]=${method}`);
    await page.evaluate(async () => {
        const form = window.Livewire.all().find((c) => c.name.endsWith('GeneratePickBatch'));
        await form.$wire.set('data.ship_by_due', 'today_or_overdue');
    });
    await settle();
    await shot('05-pick-batch');
};
