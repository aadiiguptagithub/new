// A canvas cannot read CSS variables: this turns a theme colour into the #rrggbb it stands for now.
export function themeColor(element, name) {
    const probe = document.createElement('span');
    probe.style.color = `var(${name})`;
    element.append(probe);
    const pen = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
    pen.fillStyle = getComputedStyle(probe).color;
    probe.remove();
    pen.fillRect(0, 0, 1, 1);
    const channels = pen.getImageData(0, 0, 1, 1).data;

    return `#${[...channels].slice(0, 3).map(value => value.toString(16).padStart(2, '0')).join('')}`;
}

export function chartColors(element) {
    return {
        bar: themeColor(element, '--theme-btn-end'),
        barHover: themeColor(element, '--theme-btn-hover'),
        text: themeColor(element, '--theme-muted'),
        grid: themeColor(element, '--grey-200'),
    };
}
