<section class="dashboard-panel" aria-labelledby="resources-title">
    <div class="dashboard-heading">
        <h2 id="resources-title"><i class="fas fa-server" aria-hidden="true"></i>System Resources</h2>
        <div role="group" aria-label="Resource history" class="dashboard-switch ml-auto">
            <button type="button" :aria-pressed="resourceRange === '24h'" @click="setResources('24h')">24 hours</button>
            <button type="button" :aria-pressed="resourceRange === '30d'" @click="setResources('30d')">30 days</button>
        </div>
    </div>
    <div class="dashboard-charts grid gap-4">
        @foreach(['cpu' => 'CPU usage', 'ram' => 'RAM usage'] as $metric => $label)
            <div class="min-w-0">
                <h3 class="flex items-center justify-between gap-2 text-sm font-semibold">
                    {{ $label }} <span class="text-lg tabular-nums" x-text="metrics.{{ $metric }}"></span>
                </h3>
                <p class="text-xs text-fg-muted" x-text="metrics.{{ $metric }}Details"></p>
                @include('partials.admin-dashboard.chart', ['chart' => $metric])
            </div>
        @endforeach
    </div>
    <div class="mt-3 flex flex-wrap justify-between gap-1 border-t border-line pt-3 text-xs text-fg-muted">
        <span class="wrap-anywhere" x-text="metrics.model"></span>
        <span x-text="metrics.load"></span>
    </div>
</section>
