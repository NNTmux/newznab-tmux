{{-- Grafana panels shown in place of the Chart.js System Resources widget when monitoring is enabled. --}}
<div class="dashboard-panel"
     x-data="grafanaPanels"
     @if(! empty($grafanaTokenUrl)) data-token-url="{{ $grafanaTokenUrl }}" @endif>
    <div class="dashboard-heading justify-between">
        <h2>
            <i aria-hidden="true" class="fas fa-server"></i>
            System Resources
        </h2>
        <a href="{{ route('admin.monitoring') }}" class="dashboard-link">
            <i class="fas fa-chart-area mr-1" aria-hidden="true"></i>Full monitoring
        </a>
    </div>

    <p x-show="error" x-cloak x-text="error" class="mb-4 rounded-lg bg-danger-50 px-4 py-3 text-sm text-danger-800 dark:bg-danger-900/30 dark:text-danger-200"></p>

    <div class="dashboard-charts grid gap-3">
        @foreach($grafanaPanels as $panel)
            <div class="min-w-0 rounded-lg bg-surface-sunken p-1">
                <iframe data-src-base="{{ $panel['url'] }}"
                        title="Grafana: {{ $panel['title'] }}"
                        referrerpolicy="same-origin"
                        loading="lazy"
                        class="h-64 w-full rounded-md"></iframe>
            </div>
        @endforeach
    </div>
</div>
