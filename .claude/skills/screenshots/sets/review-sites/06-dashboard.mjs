// Dashboard: open orders by shipping method above the shipped-per-day chart
// (last 30 days, so the weekday rhythm shows) and the carrier mix. The
// charts load lazily, so the page is scrolled through before framing.
// 1600 wide: the table and the chart row need about 760 CSS pixels.
export const widths = { '16:9': 1600 };

export default async ({ go, page, settle, shot }) => {
    await go('/');
    await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
    await settle();
    await page.evaluate(async () => {
        const chart = window.Livewire.all().find((c) => c.name.endsWith('ShippedShipmentsChart'));
        await chart.$wire.set('filter', 'month');
    });
    await settle();
    await page.getByText('Open Shipments by Shipping Method').first().evaluate((el) => {
        const top = el.closest('section') ?? el;
        window.scrollTo(0, top.getBoundingClientRect().top + window.scrollY - 84);
    });
    await page.waitForTimeout(1000); // chart animations
    await shot('06-dashboard');
};
