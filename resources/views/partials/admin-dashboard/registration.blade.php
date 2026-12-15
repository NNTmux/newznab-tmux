<section aria-labelledby="registration-title" class="dashboard-panel">
    <div class="dashboard-heading">
        <h2 id="registration-title"><i class="fas fa-user-plus" aria-hidden="true"></i>Site Registration Status</h2>
    </div>
    <dl class="space-y-3 text-sm">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <dt>Effective status</dt>
            <dd class="dashboard-badge" :class="registration.effectiveClass" x-text="registration.effective_status_label">{{ $dashboard['registrationStatus']['effective_status_label'] }}</dd>
        </div>
        <div class="flex flex-wrap items-center justify-between gap-2">
            <dt>Manual baseline</dt>
            <dd class="dashboard-badge" :class="registration.manualClass" x-text="registration.manual_status_label">{{ $dashboard['registrationStatus']['manual_status_label'] }}</dd>
        </div>
    </dl>
    <p class="mt-3 text-sm text-fg-muted" x-text="registration.message">{{ $dashboard['registrationStatus']['message'] }}</p>
    <div class="my-4 rounded-xl bg-surface-sunken p-3 text-sm">
        <p class="font-semibold" x-text="registration.periodLabel"></p>
        <p class="wrap-anywhere" x-text="registration.periodName"></p>
        <p class="text-xs text-fg-muted" x-text="registration.periodDates"></p>
        <p x-show="registration.scheduled_override_active" x-cloak class="mt-1 text-xs font-semibold text-link">Scheduled override active</p>
    </div>
    <a href="{{ route('admin.registrations.index') }}" class="dashboard-link">Manage Registrations <i class="fas fa-arrow-right" aria-hidden="true"></i></a>
</section>
