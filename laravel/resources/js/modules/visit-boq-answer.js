// Final Submit on a site visit: the client's answer about the BOQ decides which extra field is asked.
// "Will tell later" asks for the date, "No" asks for the reason. The field that is not asked is
// switched off, so it is neither required nor sent.

function sync(fieldset) {
    const chosen = fieldset.querySelector('input[name="boq_answer"]:checked')?.value || '';
    fieldset.querySelectorAll('[data-sv-boq-detail]').forEach((block) => {
        const asked = block.dataset.svBoqDetail === chosen;
        block.hidden = !asked;
        block.querySelectorAll('[name]').forEach((field) => {
            field.disabled = !asked;
            field.required = asked;
        });
    });
}

/** Shows the right field for an answer that is already chosen when the page opens (after a refused submit). */
export function syncVisitBoqAnswers(scope = document) {
    scope.querySelectorAll?.('[data-sv-boq-answer]').forEach(sync);
}

/** One listener for every visit form, including a visit opened in the pop-up after the page loaded. */
export function initializeVisitBoqAnswer() {
    document.addEventListener('change', (event) => {
        const target = event.target;
        if (!(target instanceof HTMLInputElement) || target.name !== 'boq_answer') return;
        const fieldset = target.closest('[data-sv-boq-answer]');
        if (fieldset) sync(fieldset);
    });
}
