/* The thin line at the top edge: it starts with the click, so every click is answered at once. */
let line = null;
let running = null;

export function startProgress() {
    if (!line) {
        line = document.createElement('div');
        line.className = 'page-progress';
        line.setAttribute('aria-hidden', 'true');
        document.body.append(line);
    }
    running?.cancel();
    line.hidden = false;
    // It keeps slowing down towards the end and only finishes when the page is there.
    running = line.animate(
        [{ transform: 'scaleX(.06)' }, { transform: 'scaleX(.7)', offset: 0.12 }, { transform: 'scaleX(.96)' }],
        { duration: 9000, easing: 'cubic-bezier(.1, .6, .2, 1)', fill: 'forwards' },
    );
}

export function finishProgress() {
    if (!running) return;
    const from = getComputedStyle(line).transform;
    running.cancel();
    running = null;
    const end = line.animate([{ transform: from, opacity: 1 }, { transform: 'none', opacity: 1, offset: 0.6 }, { transform: 'none', opacity: 0 }], { duration: 280, easing: 'ease-out' });
    end.onfinish = () => { if (!running) line.hidden = true; };
}
