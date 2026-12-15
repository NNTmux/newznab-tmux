<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\BasePageController;
use App\Services\AdminDashboardSnapshotService;
use App\Services\Monitoring\GrafanaEmbedService;
use App\Services\SystemMetricsService;
use App\Services\UserStatsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class AdminPageController extends BasePageController
{
    public function __construct(
        private readonly UserStatsService $userStatsService,
        private readonly SystemMetricsService $systemMetricsService,
        private readonly AdminDashboardSnapshotService $snapshot,
    ) {
        parent::__construct();
    }

    public function index(GrafanaEmbedService $grafana): View
    {
        $this->setAdminPrefs();

        $panels = $grafana->dashboardPanels();
        $dashboard = $this->dashboardPayload($this->snapshot->get($panels === []), true);

        return view('admin.dashboard', array_merge($this->viewData, [
            'meta_title' => 'Admin Dashboard',
            'meta_description' => 'Index health, users, releases and site activity',
            'dashboard' => $dashboard,
            'grafanaPanels' => $panels,
            'grafanaTokenUrl' => $grafana->tokenUrl(),
        ]));
    }

    /** Keep the original full response for callers that do not request a section. */
    public function getDashboardData(): JsonResponse
    {
        $section = request()->query('section');
        if ($section === 'health') {
            return response()->json(['success' => true] + $this->healthPayload($this->snapshot->health()));
        }

        $compact = $section === 'dashboard';
        $includeMetrics = ! $compact || app(GrafanaEmbedService::class)->dashboardPanels() === [];

        return response()->json($this->dashboardPayload($this->snapshot->get($includeMetrics), $compact));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function healthPayload(array $payload): array
    {
        $serviceStatuses = $payload['serviceStatuses']->map(static fn ($svc) => [
            'name' => $svc->name,
            'slug' => $svc->slug,
            'check_type' => $svc->check_type,
            'status' => $svc->status->value,
            'status_label' => $svc->status->label(),
            'uptime_percentage' => (float) $svc->uptime_percentage,
        ])->values();

        $activeIncidents = $payload['activeIncidents']->map(static fn ($incident) => [
            'id' => $incident->id,
            'title' => $incident->title,
            'impact' => $incident->impact->value,
            'impact_label' => $incident->impact->label(),
            'started_at' => $incident->started_at?->toIso8601String(),
            'started_at_human' => $incident->started_at?->diffForHumans(),
            'is_auto' => (bool) $incident->is_auto,
            'services' => $incident->services->pluck('name')->all(),
        ])->values();

        return [
            'serviceStatuses' => $serviceStatuses->all(),
            'activeIncidents' => $activeIncidents->all(),
        ];
    }

    /**
     * Share the same presentation data across the initial HTML and subsequent refreshes.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function dashboardPayload(array $payload, bool $compact): array
    {
        $recentActivity = array_map(static fn ($activity): array => [
            'type' => $activity->type,
            'message' => $activity->message,
            'icon' => $activity->icon,
            'icon_classes' => $activity->icon_classes ?? '',
            'created_at' => $activity->created_at?->toIso8601String(),
            'created_at_human' => $activity->created_at?->diffForHumans(),
            'username' => $activity->username,
            'metadata' => $activity->metadata,
        ], $payload['recent_activity']);

        $payments = $payload['recent_payments'] ?? [];
        if ($compact) {
            $payments = array_map(static fn (array $payment): array => Arr::only($payment, [
                'id', 'username', 'item_description', 'invoice_amount', 'coin', 'invoice_state', 'created_at_formatted',
            ]), $payments);
            $recentActivity = array_map(static fn (array $activity): array => Arr::only($activity, [
                'type', 'message', 'icon', 'icon_classes', 'created_at_human',
            ]) + [
                'metadata' => $activity['type'] === 'deleted'
                    ? Arr::only((array) $activity['metadata'], ['deleted_by', 'permanent'])
                    : [],
            ], $recentActivity);
        }

        $registrationStatus = $payload['registrationStatus'];
        $serializePeriod = static fn ($period): ?array => $period === null ? null : [
            'id' => $period->id,
            'name' => $period->name,
            'starts_at' => $period->starts_at?->format('Y-m-d H:i'),
            'ends_at' => $period->ends_at?->format('Y-m-d H:i'),
        ];

        $registrationPayload = [
            'manual_status' => $registrationStatus['manual_status'],
            'manual_status_label' => $registrationStatus['manual_status_label'],
            'effective_status' => $registrationStatus['effective_status'],
            'effective_status_label' => $registrationStatus['effective_status_label'],
            'scheduled_override_active' => (bool) $registrationStatus['scheduled_override_active'],
            'message' => $registrationStatus['message'],
            'active_period' => $serializePeriod($registrationStatus['active_period']),
        ];

        $generatedAt = $payload['generated_at'] ?? now()->toIso8601String();
        $generatedAtCarbon = Carbon::parse($generatedAt);

        return $this->healthPayload($payload) + [
            'success' => true,
            'generated_at' => $generatedAt,
            'generated_at_time' => $generatedAtCarbon->format('H:i:s'),
            'stats' => $payload['stats'],
            'registrationStatus' => $registrationPayload,
            'nextRegistrationPeriod' => $serializePeriod($payload['nextRegistrationPeriod']),
            'userStats' => $payload['userStats'],
            'systemMetrics' => $payload['systemMetrics'] ?? null,
            'recent_activity' => $recentActivity,
            'recent_payments' => $payments,
            'payment_stats' => $payload['payment_stats'] ?? null,
        ];
    }

    public function getRecentActivity(): JsonResponse
    {
        $payload = $this->snapshot->statistics(false);

        $activities = array_map(static fn ($activity): array => [
            'type' => $activity->type,
            'message' => $activity->message,
            'icon' => $activity->icon,
            'icon_classes' => $activity->icon_classes ?? '',
            'created_at' => $activity->created_at?->diffForHumans(),
            'username' => $activity->username,
            'metadata' => $activity->metadata,
        ], $payload['recent_activity']);

        return response()->json([
            'success' => true,
            'activities' => $activities,
        ]);
    }

    public function getUserActivityMinutes(): JsonResponse
    {
        $downloadsPerMinute = $this->userStatsService->getDownloadsPerMinute(60);
        $apiHitsPerMinute = $this->userStatsService->getApiHitsPerMinute(60);

        return response()->json([
            'downloads' => $downloadsPerMinute,
            'api_hits' => $apiHitsPerMinute,
        ]);
    }

    public function getCurrentMetrics(): JsonResponse
    {
        $cpuUsage = $this->systemMetricsService->getCpuUsage();
        $ramUsage = $this->systemMetricsService->getRamUsage();
        $cpuInfo = $this->systemMetricsService->getCpuInfo();
        $loadAverage = $this->systemMetricsService->getLoadAverage();

        return response()->json([
            'success' => true,
            'cpu' => [
                'current' => $cpuUsage,
                'cores' => $cpuInfo['cores'],
                'threads' => $cpuInfo['threads'],
                'model' => $cpuInfo['model'],
                'load_average' => $loadAverage,
            ],
            'ram' => [
                'used' => $ramUsage['used'],
                'total' => $ramUsage['total'],
                'percentage' => $ramUsage['percentage'],
            ],
        ]);
    }

    public function getHistoricalMetrics(): JsonResponse
    {
        $timeRange = request('range', '24h');

        if ($timeRange === '30d') {
            $cpuHistory = $this->systemMetricsService->getDailyMetrics('cpu', 30);
            $ramHistory = $this->systemMetricsService->getDailyMetrics('ram', 30);
        } else {
            $cpuHistory = $this->systemMetricsService->getHourlyMetrics('cpu', 24);
            $ramHistory = $this->systemMetricsService->getHourlyMetrics('ram', 24);
        }

        return response()->json([
            'success' => true,
            'cpu_history' => $cpuHistory,
            'ram_history' => $ramHistory,
            'range' => $timeRange,
        ]);
    }
}
