import { readFile } from 'node:fs/promises';
import { expect, test } from '@playwright/test';

test('billing checkout loads only on demand and submits provider fields to the local form', async ({ page }) => {
    let scriptLoads = 0;
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route('https://checkout.razorpay.com/v1/checkout.js', async (route) => {
        scriptLoads += 1;
        await route.fulfill({
            contentType: 'text/javascript',
            body: `window.Razorpay = class {
                constructor(options) { this.options = options; }
                on(name, callback) { if (name === 'payment.failed') this.failed = callback; }
                open() {
                    if (!document.body.dataset.failedOnce) {
                        document.body.dataset.failedOnce = this.options.order_id;
                        this.failed({error:{description:'provider-only detail'}});
                        this.options.modal.ondismiss();
                        return;
                    }
                    this.options.handler({ razorpay_order_id: this.options.order_id,
                        razorpay_payment_id: 'pay_browserFixture', razorpay_signature: 'fixture-signature' });
                }
            };`,
        });
    });
    await page.setContent(`
        <form data-razorpay-checkout data-key="rzp_test_browserFixture" data-order="order_browserFixture"
            data-amount="10000" data-currency="INR">
            <input type="hidden" name="razorpay_order_id">
            <input type="hidden" name="razorpay_payment_id">
            <input type="hidden" name="razorpay_signature">
            <button type="button" data-razorpay-open>Open test checkout</button>
            <p data-razorpay-status role="status"></p>
        </form><output></output>`);
    await page.evaluate(() => {
        document.querySelector('form').addEventListener('submit', (event) => {
            event.preventDefault();
            document.querySelector('output').textContent = JSON.stringify(Object.fromEntries(new FormData(event.target)));
        });
    });
    const moduleText = await readFile(new URL('../../resources/js/modules/billing-checkout.js', import.meta.url), 'utf8');
    await page.addScriptTag({ type: 'module', content: `${moduleText}\ninitializeBillingCheckout(); document.body.dataset.checkoutReady = 'yes';` });
    await page.waitForFunction(() => document.body.dataset.checkoutReady === 'yes');

    expect(scriptLoads).toBe(0);
    await page.getByRole('button', { name: 'Open test checkout' }).click();
    await expect(page.getByRole('status').filter({ hasText: 'Payment failed' })).toHaveText('Payment failed. You can retry on this same order.');
    await expect(page.locator('output')).toBeEmpty();
    await page.getByRole('button', { name: 'Open test checkout' }).click();
    await expect(page.locator('output')).toHaveText(JSON.stringify({
        razorpay_order_id: 'order_browserFixture', razorpay_payment_id: 'pay_browserFixture', razorpay_signature: 'fixture-signature',
    }));
    expect(scriptLoads).toBe(1);
    expect(errors).toEqual([]);
});

test('manual cash omits transaction fields while bank transfer and UPI require both', async ({ page }) => {
    await page.setContent(`
        <form data-manual-payment>
            <label>Method <select data-manual-payment-method><option value="cash">Cash</option><option value="bank_transfer">Bank transfer</option><option value="upi">UPI</option></select></label>
            <fieldset data-manual-payment-proof><legend>Proof</legend><label>Transaction ID <input name="transaction_id"></label><label>Screenshot <input type="file" name="proof"></label></fieldset>
        </form>`);
    const moduleText = await readFile(new URL('../../resources/js/modules/manual-payments.js', import.meta.url), 'utf8');
    await page.addScriptTag({ type: 'module', content: `${moduleText}\ninitializeManualPayments();` });
    const method = page.getByLabel('Method');
    const proof = page.getByRole('group', { name: 'Proof', includeHidden: true });
    await expect(proof).toBeHidden();
    for (const option of ['bank_transfer', 'upi']) {
        await method.selectOption(option);
        await expect(proof).toBeVisible();
        await expect(page.getByLabel('Transaction ID')).toHaveAttribute('required', '');
        await expect(page.getByLabel('Screenshot')).toHaveAttribute('required', '');
    }
    await method.selectOption('cash');
    await expect(proof).toBeHidden();
    await expect(proof).toHaveAttribute('disabled', '');
    await expect(page.locator('[name="transaction_id"]')).toBeDisabled();
    await expect(page.locator('[name="proof"]')).toBeDisabled();
});
