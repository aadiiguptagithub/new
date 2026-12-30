// Previews of website forms in the panel: the popup designer and the preview drawer of the Lead Forms page.
import { drawFields, drawShell } from '../widget/form.js';
import { clearableChoices, startWizard } from '../widget/wizard.js';

/** A form to look at and click through: nothing in it is required, and nothing is sent. */
function startPreview(form, scroller = null) {
    form.querySelectorAll('[required]').forEach(control => { control.required = false; });
    form.addEventListener('submit', event => event.preventDefault());
    if (form.matches('[data-wizard]')) startWizard(form, scroller);
    clearableChoices(form);
}

function drawForm(widget) {
    const form = document.createElement('form');
    drawFields(form, widget).type = 'button';
    return form;
}

/** Fills the preview drawer with the form of the row it was opened from. */
export function showFormPreview(dialog, widget) {
    const { shell, body } = drawShell(widget);
    const form = drawForm(widget);
    body.append(form);
    dialog.querySelector('[data-shared-preview-widget]').replaceChildren(shell);
    startPreview(form, shell.closest('.drawer-body'));
}

function colorPicker(slot, value) {
    const item = document.createElement('label');
    item.className = 'ws-color-item';
    const input = document.createElement('input');
    Object.assign(input, { type: 'color', className: 'ws-color-well', name: `colors[${slot.key}]`, value });
    input.dataset.wsColorKey = slot.key;
    input.setAttribute('aria-label', slot.label);
    const text = document.createElement('span');
    text.className = 'ws-color-meta';
    const [name, hex] = ['ws-color-label', 'ws-color-hex'].map(className => Object.assign(document.createElement('span'), { className }));
    name.textContent = slot.label;
    hex.textContent = value.toUpperCase();
    hex.dataset.wsColorHex = '';
    text.append(name, hex);
    item.append(input, text);
    return item;
}

export function initializeWidgetStudio() {
    const studio = document.querySelector('[data-ws-studio]');
    if (!studio || studio.dataset.wsBound === '1') return;
    studio.dataset.wsBound = '1';
    const find = name => studio.querySelector(`[data-ws-${name}]`);
    const modal = document.getElementById('ws-live-popup-modal');
    const stage = find('browser-stage');
    const cta = find('header-cta');
    const colorForm = find('color-form');
    const colorGrid = find('color-grid');
    const designInput = find('color-design');
    const status = find('color-status');
    const slots = JSON.parse(colorForm.dataset.wsSlots);
    const palettes = JSON.parse(colorForm.dataset.wsPalettes);
    const widgets = JSON.parse(studio.dataset.wsWidgets);
    const cards = [stage, modal].map(place => place.querySelector('[data-ws-preview-card]'));

    /** The colours of a design, unsaved ones too, on its small picture and, when it is the chosen one, on both previews. */
    const paint = design => {
        const colors = palettes[design];
        const active = design === designInput.value;
        for (const shell of [studio.querySelector(`.ws-design-thumb [data-widget-design="${design}"]`), ...(active ? cards : [])]) {
            shell.removeAttribute('style');
            slots[design].forEach(slot => shell.style.setProperty(slot.var, colors[slot.key]));
        }
        studio.querySelector(`[data-ws-swatch="${design}"]`).style.background = colors[slots[design].find(slot => slot.swatch).key];
        if (!active) return;
        cta.style.background = colors.accent;
        cta.style.color = colors.btn_ink;
        // The dialog is as wide as the design wants to be.
        modal.style.setProperty('--pw-popup-width', getComputedStyle(cards[1]).getPropertyValue('--pw-width'));
    };
    const showPickers = design => {
        find('slot-count').textContent = `${slots[design].length} color pickers`;
        colorGrid.replaceChildren(...slots[design].map(slot => colorPicker(slot, palettes[design][slot.key].toLowerCase())));
    };
    const showType = type => cards.forEach(card => {
        const form = drawForm(widgets[type]);
        const inDialog = modal.contains(card);
        if (inDialog) form.querySelector('.pw-send').setAttribute('data-dialog-close', '');
        card.querySelector('.pw-body').replaceChildren(form);
        startPreview(form, inDialog ? modal.querySelector('.pw-scroll') : null);
    });

    studio.addEventListener('change', event => {
        if (event.target.matches('[data-ws-type]')) showType(event.target.value);
        if (!event.target.matches('[data-ws-design-radio]')) return;
        const design = event.target.value;
        [stage, ...cards].forEach(place => { place.dataset.widgetDesign = design; });
        cards.forEach(card => { card.querySelector('.pw-badge').textContent = event.target.dataset.wsBadge; });
        designInput.value = design;
        find('active-name').textContent = event.target.dataset.wsTitle;
        status.textContent = '';
        showPickers(design);
        paint(design);
    });
    colorGrid.addEventListener('input', event => {
        const { value, dataset } = event.target;
        palettes[designInput.value][dataset.wsColorKey] = value.toLowerCase();
        event.target.closest('.ws-color-item').querySelector('[data-ws-color-hex]').textContent = value.toUpperCase();
        status.textContent = 'Unsaved changes';
        paint(designInput.value);
    });
    colorForm.addEventListener('submit', async event => {
        event.preventDefault();
        const reset = event.submitter?.hasAttribute('data-ws-color-reset') ?? false;
        const input = new FormData(colorForm);
        if (reset) input.set('reset', '1');
        const buttons = [find('color-save'), find('color-reset')];
        buttons.forEach(button => { button.disabled = true; });
        status.textContent = reset ? 'Restoring defaults…' : 'Saving colors…';
        try {
            const response = await fetch(colorForm.action, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body: input });
            const data = await response.json();
            if (!response.ok) throw new Error(data.message || 'Could not save colors.');
            palettes[data.design] = data.colors;
            if (data.design === designInput.value) showPickers(data.design);
            paint(data.design);
            status.textContent = data.message || 'Colors saved!';
            document.dispatchEvent(new CustomEvent('panel:invalidate-cache'));
        } catch (error) {
            status.textContent = error instanceof Error ? error.message : 'Save failed';
        } finally {
            buttons.forEach(button => { button.disabled = false; });
        }
    });

    cards.forEach(card => startPreview(card.querySelector('form'), modal.contains(card) ? modal.querySelector('.pw-scroll') : null));
    paint(designInput.value);
}
