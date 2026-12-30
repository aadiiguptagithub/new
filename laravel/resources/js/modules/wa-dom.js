/**
 * Builds an element. Children are nodes or strings; strings become text nodes, never markup.
 * @param {string} tag
 * @param {Record<string, any>} [attributes] null and false are skipped, true means present
 */
export function el(tag, attributes = {}, ...children) {
    const node = document.createElement(tag);
    for (const [name, value] of Object.entries(attributes)) {
        if (value === null || value === undefined || value === false) continue;
        node.setAttribute(name, value === true ? '' : String(value));
    }
    node.append(...children.flat().filter((child) => child !== null && child !== undefined && child !== false));
    return node;
}

/** Uses the icon sheet that the panel layout already prints. */
export function icon(name) {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('class', 'icon');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('aria-hidden', 'true');
    const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
    use.setAttribute('href', `#i-${name}`);
    svg.append(use);
    return svg;
}

export function button(label, { variant = 'outline', size = '', iconName = '', iconOnly = false, ...attributes } = {}) {
    const classes = ['wa-btn', `wa-btn-${variant}`, iconOnly ? 'wa-btn-icon' : '', size ? `wa-btn-${size}` : ''].filter(Boolean).join(' ');
    return el('button', { type: 'button', class: classes, 'aria-label': iconOnly ? label : null, ...attributes },
        iconName ? icon(iconName) : null, iconOnly ? null : label);
}

/** *bold*, _italic_, ~strike~ and {{1}}, as WhatsApp shows them. */
export function formatText(text, samples = {}) {
    const fragment = document.createDocumentFragment();
    const pattern = /\*([^*\n]+)\*|(?<![\p{L}\p{N}_])_([^_\n]+)_(?![\p{L}\p{N}_])|~([^~\n]+)~|\{\{(\d+)\}\}/gu;
    let last = 0;
    for (const match of text.matchAll(pattern)) {
        fragment.append(text.slice(last, match.index));
        const [whole, bold, italic, strike, variable] = match;
        if (variable) fragment.append(el('span', { class: 'wa-variable' }, samples[variable] || whole));
        else {
            const node = el(bold ? 'strong' : italic ? 'em' : 's');
            node.append(formatText(bold ?? italic ?? strike, samples));
            fragment.append(node);
        }
        last = match.index + whole.length;
    }
    fragment.append(text.slice(last));
    return fragment;
}

export function avatar(name, size = 'md') {
    const initials = name.split(/[\s.]+/).filter(Boolean).slice(0, 2).map((part) => part[0]).join('').toUpperCase();
    const hue = [...name].reduce((sum, letter) => sum + letter.codePointAt(0), 0) % 6;
    return el('span', { class: 'wa-avatar', 'data-size': size, 'data-hue': hue, 'aria-hidden': 'true' }, initials);
}

export function fileSize(bytes) {
    return bytes >= 1048576 ? `${(bytes / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`;
}

/** Fills a phone preview. Same markup as the phone-preview Blade component. */
export function renderPhone(screen, { header = '', headerText = '', image = '', body = '', footer = '', buttons = [], samples = {} }) {
    if (!body && !header) {
        screen.replaceChildren(el('p', { class: 'wa-phone-blank' }, 'Your message appears here as you write it.'));
        return;
    }
    const bubble = el('div', { class: 'wa-bubble' });
    if (image) bubble.append(el('div', { class: 'wa-msg-photo' }, el('img', { src: image, alt: 'Header image' })));
    else if (header === 'text') bubble.append(el('p', { class: 'wa-bubble-title' }, headerText || 'Header text'));
    else if (header) bubble.append(el('div', { class: 'wa-bubble-media' }, icon({ image: 'image', video: 'play' }[header] ?? 'file'), el('span', {}, header[0].toUpperCase() + header.slice(1))));
    const text = el('p', { class: 'wa-bubble-body' });
    text.append(formatText(body, samples));
    bubble.append(text);
    if (footer) bubble.append(el('p', { class: 'wa-bubble-foot' }, footer));
    const rows = buttons.map((item) => el('li', {}, item.type === 'quick_reply' ? null : icon(item.type === 'phone' ? 'phone' : 'external'), item.label || 'Button'));
    screen.replaceChildren(bubble, ...(rows.length ? [el('ul', { class: 'wa-bubble-buttons' }, rows)] : []));
}
