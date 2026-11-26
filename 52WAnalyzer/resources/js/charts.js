import {
    ArcElement,
    BarController,
    BarElement,
    CategoryScale,
    Chart,
    DoughnutController,
    Legend,
    LineController,
    LineElement,
    LinearScale,
    PointElement,
    Tooltip,
} from 'chart.js';

Chart.register(
    ArcElement, BarController, BarElement, CategoryScale, DoughnutController,
    Legend, LineController, LineElement, LinearScale, PointElement, Tooltip,
);

/**
 * Theme-aware chart bootstrap. Any <canvas data-chart='{"type":"bar","data":{...}}'>
 * is drawn automatically and redrawn when the light/dark class on <html> flips.
 */
const themeColors = () => {
    const dark = document.documentElement.classList.contains('dark');

    return {
        text: dark ? '#cbd5e1' : '#475569',
        grid: dark ? 'rgba(148, 163, 184, 0.15)' : 'rgba(100, 116, 139, 0.18)',
        surface: dark ? '#0f172a' : '#ffffff',
    };
};

const instances = new Map();

const buildConfig = (canvas) => {
    const config = JSON.parse(canvas.dataset.chart);
    const colors = themeColors();
    const isDoughnut = config.type === 'doughnut';

    config.options = {
        responsive: true,
        maintainAspectRatio: false,
        animation: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? false : undefined,
        ...config.options,
        plugins: {
            legend: { position: 'bottom', labels: { color: colors.text, boxWidth: 10, usePointStyle: true } },
            ...config.options?.plugins,
        },
    };

    if (isDoughnut) {
        config.options.cutout = config.options.cutout ?? '68%';
        config.data.datasets.forEach((dataset) => {
            dataset.borderColor = colors.surface;
        });
    } else {
        config.options.scales = {
            x: { ticks: { color: colors.text }, grid: { color: colors.grid }, ...config.options.scales?.x },
            y: { ticks: { color: colors.text }, grid: { color: colors.grid }, beginAtZero: true, ...config.options.scales?.y },
        };
    }

    return config;
};

const render = (canvas) => {
    instances.get(canvas)?.destroy();
    instances.set(canvas, new Chart(canvas, buildConfig(canvas)));
};

export const initCharts = () => {
    const canvases = document.querySelectorAll('canvas[data-chart]');
    canvases.forEach(render);

    if (canvases.length > 0) {
        new MutationObserver(() => canvases.forEach(render))
            .observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
    }
};
