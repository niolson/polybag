// Test rules: a dry run of a heavy, high-value parcel against the example
// rules, showing which rules match and what they would do.
export default async ({ go, php, page, sidebar, settle, shot }) => {
    const method = php('echo App\\Models\\ShippingMethod::where("name", "Standard Ground")->value("id");');
    const channel = php('echo App\\Models\\Channel::where("name", "Web Store")->value("id");');

    await go(`/test-shipping-rules?shipping_method_id=${method}`);
    await sidebar('collapsed'); // wider result cards, so more of the trace fits
    await page.evaluate(async ({ channel }) => {
        const tester = window.Livewire.all().find((c) => c.name.endsWith('TestShippingRules'));
        await tester.$wire.set('data.channel_id', Number(channel), false);
        await tester.$wire.set('data.region', 'CO', false);
        await tester.$wire.set('data.postal_code', '80302', false);
        await tester.$wire.set('data.weight', 12.4, false);
        await tester.$wire.set('data.order_value', 342, false);
        await tester.$wire.set('data.item_count', 3, false);
        await tester.$wire.call('simulate');
    }, { channel });
    await settle();
    // The result, not the form: start the frame at what the rules did.
    await page.getByText(/Special Services Added/).first().evaluate((el) => {
        const top = el.closest('section') ?? el;
        window.scrollTo(0, top.getBoundingClientRect().top + window.scrollY - 80);
    });
    await shot('03-shipping-rules');
};
