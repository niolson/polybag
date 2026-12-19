// Standard Ground's Amazon Buy Shipping postage source, opened for editing:
// automation buys only OTDR-protected labels for Prime orders.
// Amazon scene. Cropped to the modal.
export const ratio = '16:10';

export default async ({ go, php, page, settle, shot }) => {
    const method = php('echo App\\Models\\ShippingMethod::where("name", "Standard Ground")->value("id");');

    await go(`/shipping-methods/${method}/edit`);
    await page.getByRole('tab', { name: 'Postage Sources' }).click();
    await settle();
    await page.locator('tr', { hasText: 'Amazon Buy Shipping' }).getByRole('button', { name: 'Edit' }).click();
    await page.getByText('Only Buy OTDR-Protected Labels For').waitFor();
    await settle();
    await shot('amazon-method-otdr', { selector: '.fi-modal-window' });
};
