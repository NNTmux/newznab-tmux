import { applyChartDefaults, observeTheme, seriesColors } from '../../lib/chart-theme.js';

const SERIES = {
    cpu: { label: 'CPU usage', tone: 'orange', percent: true },
    ram: { label: 'RAM usage', tone: 'cyan', percent: true },
    downloads: { label: 'Downloads', tone: 'success' },
    api_hits: { label: 'API/RSS hits', tone: 'violet' },
};

// Keep chart objects and the time series out of Alpine's reactive proxies.
export function dashboardCharts(root) {
    const charts = new Map();
    const visible = new Set();
    const latest = new Map();
    let data, traffic, resources, loading, stopTheme;
    let disposed = false;

    function loadChart() {
        loading ??= import('chart.js/auto').then(({ default: Chart }) => {
            if (!disposed) {
                applyChartDefaults(Chart);
                stopTheme = observeTheme(Chart, () => charts);
            }
            return Chart;
        });
        return loading;
    }

    async function render(container) {
        const key = container.dataset.chart;
        const { label, tone, percent } = SERIES[key];
        const points = percent
            ? data.systemMetrics?.[key]?.['history_' + resources]
            : data.userStats[key + '_per_' + traffic];
        latest.set(key, points);
        const placeholder = container.querySelector('[data-placeholder]');
        const canvas = container.querySelector('canvas');
        const range = percent
            ? (resources === '24h' ? 'hourly over 24 hours' : 'daily over 30 days')
            : (traffic === 'hour' ? 'hourly over 7 days' : 'per minute over the last hour');
        canvas.setAttribute('aria-label', `${label}, ${range}`);
        if (!points?.length) {
            charts.get(key)?.destroy();
            charts.delete(key);
            placeholder.textContent = 'No history available';
            placeholder.classList.remove('hidden');
            return;
        }

        try {
            const Chart = await loadChart();
            if (disposed || !visible.has(container) || latest.get(key) !== points) return;
            const labels = points.map(point => point.time);
            const values = points.map(point => percent ? point.value : point.count);
            const existing = charts.get(key);
            if (existing) {
                existing.data.labels = labels;
                existing.data.datasets[0].data = values;
                existing.update('none');
            } else {
                const chart = new Chart(canvas, {
                    type: 'line',
                    data: {
                        labels,
                        datasets: [{
                            label, data: values, ...seriesColors(tone, 0.14),
                            borderWidth: 2, pointRadius: 0, fill: true, tension: 0.2,
                        }],
                    },
                    options: {
                        responsive: true, maintainAspectRatio: false, animation: false,
                        interaction: { intersect: false, mode: 'index' },
                        plugins: { legend: { display: false } },
                        scales: {
                            x: { grid: { display: false }, ticks: { maxTicksLimit: 6, maxRotation: 0 } },
                            y: percent
                                ? { beginAtZero: true, suggestedMax: 100, ticks: { callback: value => value + '%' } }
                                : { beginAtZero: true, ticks: { precision: 0 } },
                        },
                    },
                });
                chart.$themeTone = { name: tone, fillAlpha: 0.14 };
                charts.set(key, chart);
            }
            placeholder.classList.add('hidden');
        } catch {
            stopTheme?.();
            loading = null;
            placeholder.textContent = 'Chart unavailable. Refresh to retry.';
            placeholder.classList.remove('hidden');
        }
    }

    const observer = new IntersectionObserver(entries => {
        for (const entry of entries) {
            if (entry.isIntersecting) {
                visible.add(entry.target);
                render(entry.target);
            } else {
                visible.delete(entry.target);
            }
        }
    }, { rootMargin: '100px' });
    root.querySelectorAll('[data-chart]').forEach(container => observer.observe(container));

    return {
        update(payload, trafficRange, resourceRange) {
            data = payload;
            this.select(trafficRange, resourceRange);
        },
        select(trafficRange, resourceRange) {
            traffic = trafficRange;
            resources = resourceRange;
            visible.forEach(render);
        },
        destroy() {
            disposed = true;
            observer.disconnect();
            stopTheme?.();
            charts.forEach(chart => chart.destroy());
            charts.clear();
        },
    };
}
