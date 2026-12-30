export async function initializeQuestionnaire() {
    const panel = document.querySelector('[data-questionnaire]');
    if (!panel) return;

    const status = panel.querySelector('[data-questionnaire-status]');
    const form = panel.querySelector('form');
    const tokenKey = `pq_tok:${location.pathname}`;
    const doneKey = `pq_done:${location.pathname}`;

    const setStatus = (text, tone = '') => {
        status.textContent = text;
        if (tone) {
            status.dataset.tone = tone;
        } else {
            delete status.dataset.tone;
        }
    };

    let token = location.hash.slice(1);
    if (location.hash) {
        history.replaceState(null, '', location.pathname + location.search);
    }

    if (/^[a-f0-9]{64}$/.test(token)) {
        try {
            sessionStorage.setItem(tokenKey, token);
            sessionStorage.removeItem(doneKey);
        } catch {
            // Ignore storage errors in restricted browsing modes.
        }
    } else {
        try {
            if (sessionStorage.getItem(doneKey) === '1') {
                setStatus('Thank you! Your answers have already been received by your studio.', 'success');
                return;
            }
            token = sessionStorage.getItem(tokenKey) || '';
        } catch {
            token = '';
        }
    }

    if (!/^[a-f0-9]{64}$/.test(token)) {
        setStatus('Open the complete link sent by your studio.', 'error');
        return;
    }

    const post = async (url, data) => {
        const result = await fetch(url, {
            method: 'POST',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
            cache: 'no-store',
            body: JSON.stringify({ token, ...data }),
        });
        if (!result.ok) {
            const problem = new Error('Unavailable');
            problem.status = result.status;
            problem.body = await result.json().catch(() => null);
            throw problem;
        }
        return result.json();
    };

    try {
        const data = await post(panel.dataset.fieldsUrl, {});
        panel.querySelector('h1').textContent = data.title;
        panel.querySelector('[data-questionnaire-studio]').textContent = data.studio;
        document.title = `${data.title} · ${data.studio}`;
        if (data.already_submitted) {
            try {
                sessionStorage.removeItem(tokenKey);
                sessionStorage.setItem(doneKey, '1');
            } catch {
                // Ignore storage errors.
            }
            setStatus('Thank you! Your answers have already been received by your studio.', 'success');
            return;
        }
        const wrapper = form.querySelector('[data-questionnaire-fields]');

        data.fields.forEach((field) => {
            const isLocationField = field.type === 'location'
                || (field.type === 'text' && /\b(property\s*location|site\s*address|site\s*location|map\s*pin|address)\b/i.test(field.label || ''));
            const label = document.createElement('label');
            label.className = 'field';
            label.textContent = field.label + (field.required ? ' *' : '');
            const tag = field.type === 'textarea' ? 'textarea' : (field.type === 'select' ? 'select' : 'input');
            const control = document.createElement(tag);
            control.name = field.key;
            control.required = field.required;
            if (isLocationField) {
                control.type = 'text';
                control.maxLength = 250;
                control.placeholder = 'Enter full site address, area & landmark…';
                control.autocomplete = 'street-address';
            } else if (field.type === 'select') {
                control.append(new Option('Select an option', ''));
                field.options.forEach((value) => { control.append(new Option(value, value)); });
            } else if (field.type === 'number') {
                control.type = 'number';
                control.min = '0';
                control.step = 'any';
            } else if (field.type === 'date') {
                control.type = 'date';
            } else if (field.type === 'textarea') {
                control.rows = 4;
                control.maxLength = 4000;
            } else {
                control.type = 'text';
                control.maxLength = 250;
            }
            label.append(control);
            wrapper.append(label);
        });
        form.hidden = false;
        setStatus('');
    } catch {
        setStatus('This questionnaire link is invalid or expired.', 'error');
        return;
    }

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const button = form.querySelector('button[type="submit"]');
        button.disabled = true;
        try {
            await post(panel.dataset.submitUrl, { answers: Object.fromEntries(new FormData(form)) });
            form.hidden = true;
            try {
                sessionStorage.removeItem(tokenKey);
                sessionStorage.setItem(doneKey, '1');
            } catch {
                // Ignore storage errors.
            }
            setStatus('Thank you! Your answers were received by your studio.', 'success');
        } catch (problem) {
            // A refused answer names its question ("Area (sq ft)" must be a number), so the client knows what to correct.
            const refused = problem.status === 422 && problem.body?.errors ? Object.entries(problem.body.errors) : [];
            form.querySelectorAll('[aria-invalid]').forEach((control) => control.removeAttribute('aria-invalid'));
            refused.forEach(([key]) => form.elements[key.replace(/^answers\./, '')]?.setAttribute('aria-invalid', 'true'));
            const reasons = refused.flatMap(([, messages]) => messages).slice(0, 4).join(' ');
            setStatus(reasons || (problem.status === 429
                ? 'Too many attempts. Please wait a minute and try again.'
                : 'Answers could not be saved. Check your entries and try again.'), 'error');
            status.scrollIntoView({ block: 'center' });
        } finally {
            button.disabled = false;
        }
    });
}
