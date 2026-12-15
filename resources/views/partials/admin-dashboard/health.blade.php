<section aria-labelledby="health-title" class="dashboard-panel">
    <div class="dashboard-heading">
        <h2 id="health-title"><i class="fas fa-heart-pulse" aria-hidden="true"></i>Service health</h2>
        <span class="text-sm text-fg-muted" x-text="health.summary"></span>
        <a class="dashboard-link ml-auto" href="{{ route('admin.status.index') }}">Manage services <i class="fas fa-arrow-right" aria-hidden="true"></i></a>
    </div>
    <div aria-live="polite">
        <div x-show="health.incidents.length" x-cloak class="mb-3 rounded-xl border border-warning-300 bg-warning-50 px-3 py-2 text-sm text-warning-950 dark:border-warning-800 dark:bg-warning-950/40 dark:text-warning-100">
            <h3 class="font-semibold" x-text="health.incidentLabel"></h3>
            <template x-for="incident in health.incidents" :key="incident.id">
                <div class="flex items-start justify-between gap-2 py-1">
                    <div class="min-w-0 wrap-anywhere">
                        <p x-text="incident.title"></p>
                        <p class="text-xs" x-text="incident.details"></p>
                    </div>
                    <span class="dashboard-badge" :class="incident.badge" x-text="incident.impact_label"></span>
                </div>
            </template>
        </div>
    </div>
    <ul class="dashboard-services grid gap-2">
        <template x-for="service in health.services" :key="service.slug">
            <li class="flex min-w-0 items-center justify-between gap-2 rounded-xl border border-line px-3 py-2">
                <div class="min-w-0">
                    <p class="wrap-anywhere text-sm font-semibold" x-text="service.name"></p>
                    <p class="text-xs tabular-nums text-fg-muted" x-text="service.uptime"></p>
                </div>
                <span class="dashboard-badge" :class="service.badge" x-text="service.status_label"></span>
            </li>
        </template>
    </ul>
    <p x-show="health.missing" x-text="health.missing" class="mt-2 text-xs text-fg-muted"></p>
</section>
