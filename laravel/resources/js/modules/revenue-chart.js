import { BarController, BarElement, CategoryScale, Chart, LinearScale, LineController, LineElement, PointElement, Filler, Tooltip } from 'chart.js';
import { chartColors } from './theme-colors';

Chart.register(BarController, BarElement, CategoryScale, LinearScale, LineController, LineElement, PointElement, Filler, Tooltip);

const currency = new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR' });
const axisCurrency = new Intl.NumberFormat('en-IN', {
    style: 'currency', currency: 'INR', notation: 'compact', maximumFractionDigits: 1,
});

export function initializeRevenueChart(section) {
    const rows = Array.from(section.querySelectorAll('[data-revenue-amount]'));
    const amounts = rows.map(row => Number(row.dataset.revenueAmount) / 100);
    const plot = section.querySelector('.platform-revenue-chart');
    plot.hidden = false;
    const colors = chartColors(section);

    new Chart(plot.querySelector('canvas'), {
        type: 'bar',
        data: {
            labels: rows.map(row => row.querySelector('th').textContent),
            datasets: [{
                label: 'Recorded payments',
                data: amounts,
                backgroundColor: colors.bar,
                hoverBackgroundColor: colors.barHover,
                borderRadius: 6,
                maxBarThickness: 44,
            }],
        },
        options: {
            animation: false,
            maintainAspectRatio: false,
            font: { family: '"Outfit Variable", Arial, sans-serif', size: 12 },
            color: colors.text,
            interaction: { mode: 'index', intersect: false },
            plugins: { tooltip: { callbacks: { label: item => currency.format(item.parsed.y) } } },
            scales: {
                x: { grid: { display: false }, ticks: { color: colors.text, maxRotation: 0, autoSkip: false } },
                y: {
                    beginAtZero: true,
                    suggestedMax: amounts.some(Boolean) ? undefined : 100,
                    grid: { color: colors.grid },
                    border: { display: false },
                    ticks: { color: colors.text, maxTicksLimit: 5, callback: value => axisCurrency.format(value) },
                },
            },
        },
    });
}

const reportCount = new Intl.NumberFormat('en-IN');
const reportAxis = new Intl.NumberFormat('en-IN', { notation: 'compact', maximumFractionDigits: 1 });

export function initializeAnalyticsChart(section) {
    if (!section.isConnected) return;
    const timeline = section.dataset.analyticsChart === 'timeline';
    const rows = [...section.querySelectorAll('[data-analytics-count]')];
    if (timeline) rows.reverse();
    const plot = section.querySelector('.analytics-chart');
    const canvas = plot?.querySelector('canvas');
    if (!canvas || !rows.length) return;
    const colors = chartColors(section);
    const accent = colors.bar;
    const labels = rows.map(row => row.querySelector('[data-analytics-label]').textContent.trim());
    const values = rows.map(row => Number(row.dataset.analyticsCount));
    const onClick = (_event, points) => {
        if (timeline || !points.length) return;
        rows[points[0].index]?.querySelector('a[data-analytics-label]')?.click();
    };
    plot.hidden = false;

    const existing = Chart.getChart(canvas);
    if (existing) {
        existing.data.labels = labels;
        existing.data.datasets[0].label = canvas.dataset.analyticsSeries;
        existing.data.datasets[0].data = values;
        existing.data.datasets[0].pointRadius = rows.length > 35 ? 0 : 3;
        existing.options.onClick = onClick;
        existing.update('none');
        return;
    }

    const chart = new Chart(canvas, {
        type: timeline ? 'line' : 'bar',
        data: {
            labels,
            datasets: [{
                label: canvas.dataset.analyticsSeries,
                data: values,
                backgroundColor: timeline ? `${accent}29` : accent,
                hoverBackgroundColor: timeline ? undefined : colors.barHover,
                borderColor: accent,
                fill: timeline,
                pointRadius: rows.length > 35 ? 0 : 3,
                pointHoverRadius: 5,
                borderWidth: 2,
                tension: 0.25,
                borderRadius: 4,
                maxBarThickness: 30,
            }],
        },
        options: {
            animation: false,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            plugins: {
                tooltip: { callbacks: { label: item => item.dataset.label + ': ' + reportCount.format(item.parsed.y) } },
            },
            onClick,
            scales: {
                x: { ticks: { color: colors.text, maxRotation: 0, maxTicksLimit: 10 }, grid: { display: false } },
                y: {
                    beginAtZero: true,
                    grid: { color: colors.grid },
                    ticks: { color: colors.text, precision: 0, maxTicksLimit: 6, callback: value => reportAxis.format(value) },
                },
            },
        },
    });
    canvas.addEventListener('analytics:dispose', () => chart.destroy(), { once: true });
}
