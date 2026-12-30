// The eyes of the floating Aura button follow the pointer. They only move by transform (ai-assistant.css), once per
// frame at most; blinking is plain CSS. Whoever asked the system for less motion gets still eyes.

/** How far the eyes travel inside the face, in pixels. */
const REACH = { x: 8, y: 6 };
/** From this distance on, in pixels, the eyes look all the way to the side. */
const FAR = 240;

export function initializeAuraBot() {
    const bot = document.querySelector('[data-aura-bot]');
    if (!bot || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;

    let pointer = null;
    let frame = 0;

    const turn = (x, y) => {
        bot.style.setProperty('--look-x', `${x.toFixed(1)}px`);
        bot.style.setProperty('--look-y', `${y.toFixed(1)}px`);
    };

    const look = () => {
        frame = 0;
        if (!pointer) return turn(0, 0);
        const face = bot.getBoundingClientRect();
        const x = pointer.x - face.left - face.width / 2;
        const y = pointer.y - face.top - face.height / 2;
        const scale = Math.max(Math.hypot(x, y), FAR);
        turn((x / scale) * REACH.x, (y / scale) * REACH.y);
    };

    const lookAt = (point) => {
        pointer = point;
        frame ||= requestAnimationFrame(look);
    };
    const follow = (event) => lookAt({ x: event.clientX, y: event.clientY });

    document.addEventListener('pointermove', follow, { passive: true });
    document.addEventListener('pointerdown', follow, { passive: true });
    // The pointer left the window, or the finger the screen: look straight ahead again.
    document.documentElement.addEventListener('pointerleave', () => lookAt(null));
}
