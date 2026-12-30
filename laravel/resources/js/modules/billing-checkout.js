const checkoutUrl = 'https://checkout.razorpay.com/v1/checkout.js';

export function initializeBillingCheckout() {
    const form = document.querySelector('[data-razorpay-checkout]');
    if (!form || form.dataset.checkoutBound === '1') return;
    form.dataset.checkoutBound = '1';

    const button = form.querySelector('[data-razorpay-open]');
    const status = form.querySelector('[data-razorpay-status]');
    const { key, order, amount, currency, mode } = form.dataset;
    let confirming = false;

    const open = () => {
        if (typeof window.Razorpay !== 'function') {
            status.textContent = 'Razorpay checkout could not load. Try again.';
            button.disabled = false;
            return;
        }

        const checkout = new window.Razorpay({
            key, order_id: order, amount, currency, name: 'Atelier BOQ', description: mode === 'test' ? 'Test subscription payment' : 'Workspace subscription upgrade',
            modal: { ondismiss: () => { if (!confirming) button.disabled = false; } },
            handler: (response) => {
                if (confirming) return;
                confirming = true;
                for (const field of ['razorpay_order_id', 'razorpay_payment_id', 'razorpay_signature']) {
                    form.elements.namedItem(field).value = response[field] ?? '';
                }
                form.requestSubmit();
            },
        });
        checkout.on('payment.failed', () => {
            if (!confirming) status.textContent = 'Payment failed. You can retry on this same order.';
        });
        checkout.open();
    };

    button.addEventListener('click', () => {
        button.disabled = true;
        status.textContent = '';
        if (typeof window.Razorpay === 'function') {
            open();
            return;
        }

        const script = document.createElement('script');
        script.src = checkoutUrl;
        script.addEventListener('load', open, { once: true });
        script.addEventListener('error', () => { script.remove(); open(); }, { once: true });
        document.head.append(script);
    });
}
