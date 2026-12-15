@extends('layouts.admin')

@section('content')
<div x-data="adminDashboard" id="adminDashboard" class="admin-dashboard-page space-y-4"
     data-data-url="{{ route('admin.api.dashboard-data') }}"
     data-badge-classes="{{ json_encode([
         'service' => \App\Enums\ServiceStatusEnum::badgeClassMap(),
         'impact' => \App\Enums\IncidentImpactEnum::badgeClassMap(),
         'registration' => \App\Enums\RegistrationStatus::badgeClassMap(),
     ]) }}">
    <script type="application/json" nonce="{{ csp_nonce() }}" data-snapshot>@json($dashboard)</script>
    <x-admin.page-header title="Admin Dashboard" icon="fas fa-gauge-high">
        <x-slot:actions>
            <div class="text-xs text-fg-muted sm:text-right">
                <p>Statistics as of <time class="font-semibold tabular-nums text-fg" x-text="updated">{{ $dashboard['generated_at_time'] }}</time></p>
                <p>Health every minute · Statistics every 15 min</p>
            </div>
            <x-button variant="secondary" size="sm" icon="fas fa-rotate" @click="refresh()" ::disabled="busy">
                <span x-text="refreshLabel">Refresh</span>
            </x-button>
        </x-slot:actions>
    </x-admin.page-header>

    <div x-show="error" x-cloak role="alert" class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-danger-300 bg-danger-50 px-4 py-2 text-sm text-danger-800 dark:border-danger-800 dark:bg-danger-950 dark:text-danger-200">
        <span x-text="error"></span>
        <x-button variant="secondary" size="sm" @click="refresh()" ::disabled="busy">Try again</x-button>
    </div>

    @include('partials.admin-dashboard.health')
    @include('partials.admin-dashboard.overview')

    <div class="dashboard-resources grid items-start gap-4">
        @if(!empty($grafanaPanels))
            @include('admin.partials.grafana-panels')
        @else
            @include('partials.admin-dashboard.resources')
        @endif
        @include('partials.admin-dashboard.registration')
    </div>

    @include('partials.admin-dashboard.traffic')
    @include('partials.admin-dashboard.activity')
</div>
@endsection
