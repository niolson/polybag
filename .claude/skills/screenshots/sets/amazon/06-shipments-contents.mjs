// Shipments: open Amazon orders with Prime badges and Ship By, and the
// Contents panel open to show identical orders grouped for batch labels.
export default async ({ go, page, sidebar, columns, settle, shot }) => {
    await go('/shipments');
    await sidebar('collapsed'); // the Amazon column needs the room
    await columns({ show: ['amazon'], hide: ['company', 'deliver_by', 'pack_slip'] });

    await page.evaluate(async () => {
        const list = window.Livewire.all().find((c) => c.name.endsWith('ListShipments'));
        if (!list.$wire.contentsSummaryOpen) await list.$wire.call('toggleContentsSummary');
    });
    await settle();
    await shot('06-shipments-contents');
};
