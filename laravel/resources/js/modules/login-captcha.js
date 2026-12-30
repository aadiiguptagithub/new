export function initializeLoginCaptcha() {
    const form = document.querySelector('[data-recaptcha-v3]');
    if (!form) return;

    const token = form.elements['g-recaptcha-response'];
    const status = form.querySelector('[data-captcha-status]');
    const action = form.dataset.recaptchaAction || 'login';
    let verifying = false;
    let submitting = false;
    token.value = '';

    form.addEventListener('submit', async event => {
        if (submitting) return;
        event.preventDefault();
        if (verifying) return;

        verifying = true;
        token.value = '';
        status.textContent = action === 'register' ? 'Verifying your registration…' : 'Verifying your sign-in…';
        let timer;
        try {
            const google = window.grecaptcha;
            if (!google?.ready || !google.execute) throw new Error('Verification provider is unavailable');
            const challenge = new Promise((resolve, reject) => {
                timer = setTimeout(() => reject(new Error('Verification timed out')), 10000);
                google.ready(() => {
                    Promise.resolve().then(() => google.execute(form.dataset.recaptchaV3, { action })).then(resolve, reject);
                });
            });
            const response = await challenge;
            if (!response || !form.isConnected) throw new Error('Missing verification token');
            // Let the original submit event finish even if the provider resolves immediately.
            await new Promise(resolve => setTimeout(resolve, 0));
            token.value = response;
            submitting = true;
            status.textContent = '';
            form.requestSubmit(event.submitter);
        } catch {
            status.textContent = 'Bot verification is unavailable. Try again.';
        } finally {
            clearTimeout(timer);
            submitting = false;
            verifying = false;
            token.value = '';
        }
    });
}
