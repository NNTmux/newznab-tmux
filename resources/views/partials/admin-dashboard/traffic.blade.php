<section class="dashboard-panel" aria-labelledby="traffic-title">
    <div class="dashboard-heading">
        <h2 id="traffic-title"><i class="fas fa-chart-line" aria-hidden="true"></i>User activity</h2>
        <div role="group" aria-label="Traffic history" class="dashboard-switch ml-auto">
            <button type="button" :aria-pressed="trafficRange === 'minute'" @click="setTraffic('minute')">Last hour</button>
            <button type="button" :aria-pressed="trafficRange === 'hour'" @click="setTraffic('hour')">Last 7 days</button>
        </div>
    </div>
    <div class="dashboard-charts grid gap-5">
        @foreach(['downloads' => 'Downloads', 'api_hits' => 'API/RSS hits'] as $chart => $label)
            <div class="min-w-0">
                <h3 class="text-sm font-semibold">{{ $label }}</h3>
                <dl class="mt-2 flex flex-wrap gap-x-6 gap-y-2 text-xs text-fg-muted">
                    <div>
                        <dt>Today</dt>
                        <dd class="text-xl font-semibold tabular-nums text-fg" x-text="number(summary.{{ $chart }}_today)"></dd>
                    </div>
                    <div>
                        <dt>7 days including today</dt>
                        <dd class="text-xl font-semibold tabular-nums text-fg" x-text="number(summary.{{ $chart }}_week)"></dd>
                    </div>
                </dl>
                @include('partials.admin-dashboard.chart')
            </div>
        @endforeach
    </div>
</section>

<div class="dashboard-columns grid gap-4">
    <section class="dashboard-panel" aria-labelledby="roles-title">
        <div class="dashboard-heading">
            <h2 id="roles-title"><i class="fas fa-users" aria-hidden="true"></i>Users by role</h2>
            <span class="ml-auto text-sm text-fg-muted"><span x-text="number(stats.users)"></span> users</span>
        </div>
        <div class="overflow-x-auto">
            <table aria-labelledby="roles-title">
                <thead><tr><x-admin.th>Role</x-admin.th><x-admin.th align="right">Count</x-admin.th><x-admin.th align="right">Share</x-admin.th></tr></thead>
                <tbody>
                    <template x-for="role in roles">
                        <tr><td x-text="role.name"></td><td class="text-right" x-text="number(role.count)"></td><td class="text-right text-fg-muted" x-text="role.share"></td></tr>
                    </template>
                </tbody>
            </table>
            <p class="dashboard-empty" x-show="!roles.length">No users by role yet.</p>
        </div>
    </section>

    <section class="dashboard-panel" aria-labelledby="downloaders-title">
        <div class="dashboard-heading">
            <h2 id="downloaders-title"><i class="fas fa-ranking-star" aria-hidden="true"></i>Top downloaders</h2>
            <span class="ml-auto text-sm text-fg-muted">Last 7 days</span>
        </div>
        <div class="overflow-x-auto">
            <table aria-labelledby="downloaders-title">
                <thead><tr><x-admin.th>Rank</x-admin.th><x-admin.th>Username</x-admin.th><x-admin.th align="right">Downloads</x-admin.th></tr></thead>
                <tbody>
                    <template x-for="(user, index) in downloaders">
                        <tr><td class="text-fg-muted" x-text="index + 1"></td><td x-text="user.username"></td><td class="text-right" x-text="number(user.download_count)"></td></tr>
                    </template>
                </tbody>
            </table>
            <p class="dashboard-empty" x-show="!downloaders.length">No downloads in the last 7 days.</p>
        </div>
    </section>
</div>
