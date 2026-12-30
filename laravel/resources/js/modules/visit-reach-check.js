// Reached Site far from the site pin: the visitor is asked why before the step is saved. The visit
// is never blocked, because the address itself may be wrong. The server makes the same check, so
// this only saves the visitor a refused attempt.

import { distanceMeters } from './gps';

let dialog = null;
let pending = null;

function distanceLabel(meters) {
    return meters >= 1000 ? `${(meters / 1000).toFixed(1)} km` : `${meters} m`;
}

function build() {
    const box = document.createElement('dialog');
    box.className = 'confirm-dialog sv-reach-dialog';
    box.setAttribute('aria-labelledby', 'sv-reach-dialog-title');
    box.innerHTML = `
        <form method="dialog" class="sv-reach-dialog-form" data-sv-reach-form>
            <div class="drawer-heading"><h2 id="sv-reach-dialog-title">You are not at the site address</h2></div>
            <div class="drawer-body">
                <p data-sv-reach-message></p>
                <div class="field">
                    <label for="sv-reach-dialog-reason">Why are you marking Reached here? *</label>
                    <textarea id="sv-reach-dialog-reason" class="sv-reach-dialog-reason" rows="3" maxlength="500" required placeholder="e.g. The address on the visit is wrong, the client met me at the gate…"></textarea>
                </div>
                <p class="muted">Your reason is shown to whoever reviews this visit.</p>
            </div>
            <div class="drawer-footer">
                <button type="button" class="button" data-sv-reach-cancel>Cancel</button>
                <button type="submit" class="button button-primary">Mark Reached</button>
            </div>
        </form>`;
    const reason = box.querySelector('textarea');
    box.querySelector('[data-sv-reach-cancel]').addEventListener('click', () => box.close('cancel'));
    box.querySelector('form').addEventListener('submit', (event) => {
        event.preventDefault();
        if (reason.value.trim() === '') {
            reason.reportValidity();
            return;
        }
        box.close('send');
    });
    box.addEventListener('close', () => {
        const asked = pending;
        pending = null;
        if (!asked) return;
        if (box.returnValue === 'send' && reason.value.trim() !== '') {
            asked.field.value = reason.value.trim();
            asked.form.requestSubmit();
            return;
        }
        // Cancelled: the next attempt takes a fresh GPS reading.
        asked.form.querySelectorAll('input[name="gps_lat"], input[name="gps_lng"], input[name="gps_accuracy"]').forEach((input) => {
            input.value = '';
        });
    });
    document.body.append(box);
    return box;
}

function ask(form, field, distance, rough) {
    dialog = dialog || build();
    pending = { form, field };
    dialog.returnValue = '';
    dialog.querySelector('textarea').value = '';
    const far = distance === null
        ? 'Your GPS is far from the site address of this visit.'
        : `Your GPS is about ${distanceLabel(distance)} from the site address of this visit.`;
    dialog.querySelector('#sv-reach-dialog-title').textContent = rough === null ? 'You are not at the site address' : 'Your phone does not know its exact place';
    dialog.querySelector('[data-sv-reach-message]').textContent = rough === null
        ? far
        : `The GPS is only correct to within ${distanceLabel(rough)}. Cancel, turn on precise location, stand in the open and try again, or write why you mark Reached now.`;
    dialog.showModal();
}

/** One listener for every Reached Site form, including a visit opened in the pop-up after the page loaded. */
export function initializeVisitReachCheck() {
    document.addEventListener('sv:gps-captured', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) return;
        const field = form.querySelector('[data-sv-reach-reason]');
        if (!field || field.value.trim() !== '') return;
        const siteLat = Number.parseFloat(field.dataset.siteLat ?? '');
        const siteLng = Number.parseFloat(field.dataset.siteLng ?? '');
        const hasPin = Number.isFinite(siteLat) && Number.isFinite(siteLng);
        const { lat, lng, accuracy } = event.detail;
        const distance = hasPin ? distanceMeters(lat, lng, siteLat, siteLng) : null;
        const limit = Number(field.dataset.farLimit || 500) + Math.min(Math.max(0, accuracy ?? 0), Number(field.dataset.farAllowance || 500));
        // data-ask: the server already refused this step once for being far, so the reason is asked whatever this phone works out.
        const isFar = distance !== null && distance > limit;
        const rough = !isFar && Number(accuracy ?? 0) > Number(field.dataset.roughLimit || 5000) ? Number(accuracy) : null;
        if (!isFar && rough === null && field.dataset.ask !== '1') return;
        event.preventDefault();
        ask(form, field, distance, rough);
    });
}
