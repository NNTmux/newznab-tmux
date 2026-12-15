const PAYMENT_STATES = {
    settled: { label: 'Settled', classes: 'bg-success-100 dark:bg-success-900 text-success-800 dark:text-success-200' },
    unsettled: { label: 'Unsettled', classes: 'bg-warning-100 dark:bg-warning-900 text-warning-800 dark:text-warning-200' },
    legacy: { label: 'Legacy', classes: 'bg-surface-sunken text-fg-muted' },
};

const CORE_SERVICES = { database: 'Database', redis: 'Redis', queue: 'Queue', disk: 'Disk' };

export function healthWidgets(payload, badges) {
    const services = payload.serviceStatuses.map(service => ({
        ...service,
        uptime: Number(service.uptime_percentage).toFixed(2) + '% uptime',
        badge: badges.service[service.status],
    }));
    const missing = Object.keys(CORE_SERVICES)
        .filter(slug => !services.some(service => service.slug === slug))
        .map(slug => CORE_SERVICES[slug]);
    const operational = services.filter(service => service.status === 'operational').length;
    const count = payload.activeIncidents.length;
    return {
        services: services.sort((a, b) => Number(a.status === 'operational') - Number(b.status === 'operational')),
        summary: (services.length ? `${operational} of ${services.length} operational` : 'No services configured')
            + (count ? '' : ' · No active incidents'),
        missing: missing.length ? 'Not configured · ' + missing.join(', ') : '',
        incidentLabel: `${count} active incident${count === 1 ? '' : 's'}` + (count > 5 ? ' · Showing the latest 5' : ''),
        incidents: payload.activeIncidents.slice(0, 5).map(incident => ({
            ...incident,
            badge: badges.impact[incident.impact],
            details: [incident.services.join(', '), incident.started_at_human, incident.is_auto && 'Auto'].filter(Boolean).join(' · '),
        })),
    };
}

function resourceDetails(metrics) {
    if (!metrics) return {};
    const { cpu, ram } = metrics;
    const load = cpu.load_average;
    return {
        cpu: Number(cpu.current).toFixed(1) + '%',
        cpuDetails: `${cpu.cores} cores · ${cpu.threads} threads`,
        ram: Number(ram.percentage).toFixed(1) + '%',
        ramDetails: `${Number(ram.used).toFixed(2)} GB of ${Number(ram.total).toFixed(2)} GB`,
        model: cpu.model === 'Unknown' ? '' : cpu.model,
        load: 'Load (1 / 5 / 15 min) · ' + ['1min', '5min', '15min'].map(key => load?.[key] ?? '—').join(' / '),
    };
}

export function statisticsWidgets(payload, badges) {
    const { stats, userStats, registrationStatus: reg } = payload;
    const period = reg.active_period ?? payload.nextRegistrationPeriod;
    const roles = userStats.users_by_role;
    const total = roles.reduce((sum, role) => sum + Number(role.count), 0);
    return {
        updated: payload.generated_at_time,
        stats: { ...stats, deleted: Number(stats.soft_deleted_users) + Number(stats.permanently_deleted_users) },
        registration: {
            ...reg,
            effectiveClass: badges.registration[reg.effective_status],
            manualClass: badges.registration[reg.manual_status],
            periodLabel: reg.active_period ? 'Active open period' : (period ? 'Next scheduled open period' : 'Scheduled open periods'),
            periodName: period?.name ?? 'No active or upcoming periods.',
            periodDates: period ? `${period.starts_at} – ${period.ends_at}` : '',
        },
        metrics: resourceDetails(payload.systemMetrics),
        summary: userStats.summary,
        roles: roles.map(({ role, count }) => ({
            name: role.charAt(0).toUpperCase() + role.slice(1),
            count,
            share: total ? (count / total * 100).toFixed(1) + '%' : '0%',
        })),
        downloaders: userStats.top_downloaders,
        activities: payload.recent_activity.map(activity => {
            let description = activity.message;
            if (activity.type === 'deleted' && activity.metadata?.deleted_by) {
                description += ` (by ${activity.metadata.deleted_by}${activity.metadata.permanent ? ', permanent' : ''})`;
            }
            return { ...activity, description, iconClass: 'fas fa-' + activity.icon };
        }),
        payments: payload.recent_payments.map(payment => ({
            ...payment,
            state: PAYMENT_STATES[payment.invoice_state] ?? PAYMENT_STATES.unsettled,
        })),
        revenue: payload.payment_stats ?? {},
    };
}
