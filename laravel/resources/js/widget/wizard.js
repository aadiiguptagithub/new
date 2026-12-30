// The steps of an enquiry form, on the hosted page, in the popup and in the previews. The popup script carries this file
// as it is (without the word "export"), so it must not import anything. Without scripts all steps are on the page.

/** Starts the steps of one [data-wizard] form. Returns show(name), which opens the step of a field. */
export function startWizard(form, scroller = null) {
    const steps = [...form.querySelectorAll('[data-wizard-step]')];
    const bars = [...form.querySelectorAll('.pw-progress-bar > *')];
    const text = form.querySelector('.pw-progress-text');
    let current = Math.max(0, steps.findIndex(step => step.classList.contains('is-current')));

    const go = (index, focus = true) => {
        form.classList.toggle('is-moving', focus);
        form.style.setProperty('--pw-from', index < current ? '-14px' : '14px');
        current = index;
        steps.forEach((step, at) => step.classList.toggle('is-current', at === index));
        bars.forEach((bar, at) => bar.classList.toggle('is-done', at <= index));
        form.classList.toggle('is-first', index === 0);
        form.classList.toggle('is-last', index === steps.length - 1);
        const title = steps[index].querySelector('.pw-step-title');
        if (text) text.textContent = `Step ${index + 1} of ${steps.length}`;
        if (!focus) return;
        title?.focus({ preventScroll: true });
        const top = (scroller ?? form).getBoundingClientRect().top;
        if (scroller) scroller.scrollTop += form.getBoundingClientRect().top - top - 16;
        else if (top < 0) form.scrollIntoView({ block: 'start' });
    };
    const next = () => {
        const wrong = [...steps[current].elements].find(control => !control.checkValidity());
        if (wrong) wrong.reportValidity();
        else if (current < steps.length - 1) go(current + 1);
    };

    form.addEventListener('click', event => {
        if (event.target.closest('[data-wizard-next]')) next();
        else if (event.target.closest('[data-wizard-back]') && current > 0) go(current - 1);
    });
    form.addEventListener('keydown', event => {
        if (event.key !== 'Enter' || event.isComposing || !event.target.matches('input, select') || current === steps.length - 1) return;
        event.preventDefault();
        next();
    });
    // The browser cannot point at a field in a step that is closed: open that step first.
    form.addEventListener('invalid', event => {
        const index = steps.findIndex(step => step.contains(event.target));
        if (index < 0 || index === current || steps[current].querySelector(':invalid')) return;
        go(index, false);
        event.target.focus();
    }, true);

    return name => {
        const index = steps.findIndex(step => step.querySelector(`[name="${name}"]`));
        if (index >= 0 && index !== current) go(index);
    };
}

/** An answer that is not required can be taken back: a second click on the chosen card clears it. */
export function clearableChoices(form) {
    form.addEventListener('mousedown', event => {
        const radio = event.target.closest('.pw-choice')?.querySelector('input');
        if (radio) radio.dataset.was = radio.checked && !radio.required ? '1' : '';
    });
    form.addEventListener('click', event => {
        if (event.target.type !== 'radio' || event.target.dataset.was !== '1') return;
        event.target.checked = false;
        event.target.dataset.was = '';
    });
}
