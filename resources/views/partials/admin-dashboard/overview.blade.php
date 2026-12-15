@php
    $stats = $dashboard['stats'];
    $cards = [
        ['releases', 'Total Releases', 'fa-download', 'primary', 'admin.release-list'],
        ['users', 'Active Users', 'fa-users', 'success', 'admin.user-list'],
        ['active_groups', 'Active Groups', 'fa-layer-group', 'violet', 'admin.group-list-active'],
        ['failed', 'Failed Releases', 'fa-triangle-exclamation', 'danger', 'admin.failrel-list'],
        ['reported', 'Reported Releases', 'fa-flag', 'warning', 'admin.release-reports'],
        ['deleted', 'Deleted Users', 'fa-user-slash', 'orange', 'admin.deleted.users.index'],
    ];
    $stats['deleted'] = $stats['soft_deleted_users'] + $stats['permanently_deleted_users'];
@endphp
<section aria-label="Index overview" class="dashboard-overview grid gap-3">
    @foreach($cards as [$key, $label, $icon, $color, $route])
        <a href="{{ route($route) }}" class="group min-w-0 rounded-2xl focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-500">
            <x-admin.stat-card :label="$label" icon="fas {{ $icon }}" :color="$color" :stat-key="$key">
                <x-slot:value><span x-text="number(stats.{{ $key }})">{{ number_format($stats[$key]) }}</span></x-slot:value>
                <x-slot:footerSlot>
                    <div class="mt-2 flex items-center justify-between gap-2 text-xs text-fg-muted">
                        <span>
                            @switch($key)
                                @case('releases')
                                    <span x-text="number(stats.releases_today)">{{ number_format($stats['releases_today']) }}</span> today
                                    @break
                                @case('users')
                                    <span x-text="number(stats.users_today)">{{ number_format($stats['users_today']) }}</span> registered today
                                    @break
                                @case('active_groups')
                                    <span x-text="number(stats.groups)">{{ number_format($stats['groups']) }}</span> total groups
                                    @break
                                @case('failed')
                                    View failed releases
                                    @break
                                @case('reported')
                                    View reports
                                    @break
                                @case('deleted')
                                    <span x-text="number(stats.soft_deleted_users)">{{ number_format($stats['soft_deleted_users']) }}</span> soft deleted ·
                                    <span x-text="number(stats.permanently_deleted_users)">{{ number_format($stats['permanently_deleted_users']) }}</span> permanent
                                    @break
                            @endswitch
                        </span>
                        <i class="fas fa-arrow-right text-link" aria-hidden="true"></i>
                    </div>
                </x-slot:footerSlot>
            </x-admin.stat-card>
        </a>
    @endforeach
</section>
