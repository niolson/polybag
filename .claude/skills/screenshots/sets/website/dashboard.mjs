// Dashboard, Analytics tab, whole app frame with the sidebar: the stat
// cards, the shipped-per-day chart and the carrier mix. Generic scene. The
// site only uses it in JSON-LD, so it is not cropped.
export const ratio = '7:5';
export const widths = { '7:5': 1400 };

export default async ({ go, page, settle, shot }) => {
    await go('/?tab=analytics');
    // The charts are lazy: scroll through so they load, then back to the top.
    await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
    await settle();
    await page.evaluate(async () => {
        const chart = window.Livewire.all().find((c) => c.name.endsWith('ShippedShipmentsChart'));
        await chart?.$wire.set('filter', 'month');
    });
    await page.evaluate(() => window.scrollTo(0, 0));
    await settle();
    await page.waitForTimeout(1000); // chart animations
    await shot('dashboard');
};
