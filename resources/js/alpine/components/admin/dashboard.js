import Alpine from '@alpinejs/csp';
import { dashboardCharts } from './dashboard-charts.js';
import { healthWidgets, statisticsWidgets } from './dashboard-widgets.js';

const MINUTE = 60_000;
const numbers = new Intl.NumberFormat();
const amounts = new Intl.NumberFormat(undefined, { maximumFractionDigits: 2 });

Alpine.data('adminDashboard', () => {
    let badges, charts, timer, onVisibility, request, dataUrl;
    let nextStats, nextHealth;
    let disposed = false;

    return {
        busy: false,
        statsError: false,
        healthError: false,
        trafficRange: 'hour',
        resourceRange: '24h',
        number: value => numbers.format(value ?? 0),
        amount: value => amounts.format(value ?? 0),
        get refreshLabel() {
            return this.busy ? 'Refreshing…' : 'Refresh';
        },
        get error() {
            if (this.statsError) return 'Could not refresh dashboard statistics. Displayed figures may be out of date.';
            if (this.healthError) return 'Could not refresh service health. Showing the last known status.';
            return '';
        },
        init() {
            dataUrl = this.$el.dataset.dataUrl;
            badges = JSON.parse(this.$el.dataset.badgeClasses);
            charts = dashboardCharts(this.$el);
            this.apply(JSON.parse(this.$el.querySelector('[data-snapshot]').textContent), true);

            onVisibility = () => {
                window.clearTimeout(timer);
                if (disposed || document.hidden || this.busy) return;
                const now = Date.now();
                if (now >= nextStats) this.refresh();
                else if (now >= nextHealth) this.refresh('health');
                else timer = window.setTimeout(onVisibility, Math.min(nextStats, nextHealth) - now);
            };
            document.addEventListener('visibilitychange', onVisibility);
            onVisibility();
        },
        apply(payload, full) {
            const health = healthWidgets(payload, badges);
            if (full) {
                Object.assign(this, statisticsWidgets(payload, badges));
                charts.update(payload, this.trafficRange, this.resourceRange);
                nextStats = Date.now() + 15 * MINUTE;
                this.statsError = false;
            }
            this.health = health;
            nextHealth = Date.now() + MINUTE;
            this.healthError = false;
        },
        async refresh(section = 'dashboard') {
            if (this.busy) return;
            this.busy = true;
            request = new AbortController();
            const timeout = window.setTimeout(() => request.abort(), 30_000);
            try {
                const url = new URL(dataUrl);
                url.searchParams.set('section', section);
                const response = await fetch(url, {
                    headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
                    signal: request.signal,
                });
                if (!response.ok) throw new Error('Refresh failed');
                const payload = await response.json();
                if (!payload.success) throw new Error('Invalid dashboard response');
                this.apply(payload, section === 'dashboard');
            } catch {
                if (section === 'health') {
                    this.healthError = true;
                    nextHealth = Date.now() + MINUTE;
                } else {
                    this.statsError = true;
                    nextStats = Date.now() + MINUTE;
                }
            } finally {
                window.clearTimeout(timeout);
                this.busy = false;
                onVisibility();
            }
        },
        setTraffic(range) {
            this.trafficRange = range;
            charts.select(this.trafficRange, this.resourceRange);
        },
        setResources(range) {
            this.resourceRange = range;
            charts.select(this.trafficRange, this.resourceRange);
        },
        destroy() {
            disposed = true;
            window.clearTimeout(timer);
            document.removeEventListener('visibilitychange', onVisibility);
            request?.abort();
            charts?.destroy();
        },
    };
});
