// Test rules: a dry run of a heavy, high-value Prime parcel against the
// example rules, showing which rules match and what they would do.
export default async ({ go, php, page, sidebar, settle, shot }) => {
    const method = php('echo App\\Models\\ShippingMethod::where("name", "Standard Ground")->value("id");');
    const amazon = php('echo App\\Models\\Channel::where("name", "like", "Amazon%")->value("id");');

    await go(`/test-shipping-rules?shipping_method_id=${method}`);
    await sidebar('collapsed'); // wider result cards, so more of the trace fits
    await page.evaluate(async ({ amazon }) => {
        const tester = window.Livewire.all().find((c) => c.name.endsWith('TestShippingRules'));
        await tester.$wire.set('data.channel_id', amazon ? Number(amazon) : null, false);
        await tester.$wire.set('data.region', 'WA', false);
        await tester.$wire.set('data.postal_code', '98122', false);
        await tester.$wire.set('data.weight', 12.4, false);
        await tester.$wire.set('data.order_value', 342, false);
        await tester.$wire.set('data.item_count', 3, false);
        await tester.$wire.set('data.amazon_programs', ['prime'], false);
        await tester.$wire.call('simulate');
    }, { amazon });
    await settle();
    // The result, not the form: start the frame at what the rules did, so the
    // routing chain and the first rows of the rule-by-rule trace fit too.
    await page.getByText(/Special Services Added/).first().evaluate((el) => {
        const top = el.closest('section') ?? el;
        window.scrollTo(0, top.getBoundingClientRect().top + window.scrollY - 80);
    });
    await shot('04-shipping-rules');
};
