<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\DnzbFailure;
use App\Models\Payment;
use App\Models\Release;
use App\Models\ReleaseReport;
use App\Models\UsenetGroup;
use App\Models\User;
use App\Models\UserActivity;
use App\Services\Admin\PaymentStatsReport;
use Illuminate\Support\Facades\Cache;

/** Health checks invalidate their own caches every minute, independently of statistics. */
class AdminDashboardSnapshotService
{
    public const CACHE_KEY = 'admin:dashboard:snapshot:v4';

    private const METRICS_KEY = 'admin:dashboard:metrics:v1';

    /**
     * @var array{0: int, 1: int}
     */
    private const CACHE_TTL = [900, 960];

    public function __construct(
        private readonly UserStatsService $userStatsService,
        private readonly SystemMetricsService $systemMetricsService,
        private readonly RegistrationStatusService $registrationStatusService,
        private readonly SiteStatusService $siteStatusService,
        private readonly PaymentStatsReport $paymentStatsReport,
    ) {}

    /** @return array<string, mixed> */
    public function get(bool $includeMetrics = true): array
    {
        return $this->statistics($includeMetrics) + $this->health();
    }

    /** @return array<string, mixed> */
    public function statistics(bool $includeMetrics = true): array
    {
        $data = Cache::flexible(self::CACHE_KEY, self::CACHE_TTL, $this->build(...));
        if ($includeMetrics) {
            $data['systemMetrics'] = Cache::flexible(self::METRICS_KEY, self::CACHE_TTL, $this->buildSystemMetrics(...));
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public function health(): array
    {
        return [
            'serviceStatuses' => $this->siteStatusService->getEnabledServices(),
            'activeIncidents' => $this->siteStatusService->getActiveIncidents(),
        ];
    }

    /** @return array<string, mixed> */
    public function warm(bool $includeMetrics = true): array
    {
        // Build before replacing the existing flexible entries so readers can still use them.
        $data = $this->build();
        $metrics = $includeMetrics ? $this->buildSystemMetrics() : null;
        Cache::forget(self::CACHE_KEY);
        Cache::flexible(self::CACHE_KEY, self::CACHE_TTL, static fn (): array => $data);
        if ($metrics !== null) {
            Cache::forget(self::METRICS_KEY);
            Cache::flexible(self::METRICS_KEY, self::CACHE_TTL, static fn (): array => $metrics);
            $data['systemMetrics'] = $metrics;
        }

        return $data;
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
        Cache::forget(self::METRICS_KEY);
    }

    /**
     * @return array<string, mixed>
     */
    private function build(): array
    {
        $now = now();
        $registrationStatus = $this->registrationStatusService->resolve($now);
        $nextRegistrationPeriod = $registrationStatus['active_period'] === null
            ? $this->registrationStatusService->getNextUpcomingPeriod($now)
            : null;

        $stats = $this->buildStats();

        return [
            'generated_at' => $now->toIso8601String(),
            'stats' => $stats,
            'userStats' => $this->buildUserStats($stats['users']),
            'recent_activity' => $this->buildRecentActivity(),
            'recent_payments' => $this->buildRecentPayments(),
            'payment_stats' => $this->paymentStatsReport->dashboardStats($now->toImmutable()),
            'registrationStatus' => $registrationStatus,
            'nextRegistrationPeriod' => $nextRegistrationPeriod,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildStats(): array
    {
        $todayStart = now()->startOfDay();
        $tomorrowStart = $todayStart->copy()->addDay();

        $releasesCount = Release::query()->count();
        $activeUsersCount = User::query()->count();
        $groupsCount = UsenetGroup::query()->count();
        $failedCount = DnzbFailure::query()->count();

        $activeGroupsCount = UsenetGroup::where('active', 1)->count();
        $reportedCount = ReleaseReport::where('status', 'pending')->count();
        $softDeletedCount = User::onlyTrashed()->count();

        // Replaces previous whereJsonContains() count which couldn't use an index.
        $permanentlyDeletedCount = UserActivity::query()
            ->where('activity_type', 'deleted')
            ->where('is_permanent', true)
            ->count();

        // Half-open ranges instead of whereDate() so MariaDB can use the adddate/created_at indexes.
        $releasesToday = Release::query()
            ->where('adddate', '>=', $todayStart)
            ->where('adddate', '<', $tomorrowStart)
            ->count();
        $usersToday = User::query()
            ->where('created_at', '>=', $todayStart)
            ->where('created_at', '<', $tomorrowStart)
            ->count();

        return [
            'releases' => $releasesCount,
            'releases_today' => $releasesToday,
            'users' => $activeUsersCount,
            'users_today' => $usersToday,
            'groups' => $groupsCount,
            'active_groups' => $activeGroupsCount,
            'failed' => $failedCount,
            'reported' => $reportedCount,
            'soft_deleted_users' => $softDeletedCount,
            'permanently_deleted_users' => $permanentlyDeletedCount,
            'disk_free' => $this->systemMetricsService->getDiskSpace(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildUserStats(int $activeUsers): array
    {
        return $this->userStatsService->dashboardActivity($activeUsers) + [
            'users_by_role' => $this->userStatsService->getUsersByRole(),
            'downloads_per_minute' => $this->userStatsService->getDownloadsPerMinute(60),
            'api_hits_per_minute' => $this->userStatsService->getApiHitsPerMinute(60),
            'top_downloaders' => $this->userStatsService->getTopDownloaders(5),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSystemMetrics(): array
    {
        $cpuInfo = $this->systemMetricsService->getCpuInfo();
        $cpuUsage = $this->systemMetricsService->getCpuUsage();
        $ramUsage = $this->systemMetricsService->getRamUsage();
        $loadAverage = $this->systemMetricsService->getLoadAverage();

        return [
            'cpu' => [
                'current' => $cpuUsage,
                'label' => 'CPU Usage',
                'history_24h' => $this->systemMetricsService->getHourlyMetrics('cpu', 24),
                'history_30d' => $this->systemMetricsService->getDailyMetrics('cpu', 30),
                'cores' => $cpuInfo['cores'],
                'threads' => $cpuInfo['threads'],
                'model' => $cpuInfo['model'],
                'load_average' => $loadAverage,
            ],
            'ram' => [
                'used' => $ramUsage['used'],
                'total' => $ramUsage['total'],
                'percentage' => $ramUsage['percentage'],
                'label' => 'RAM Usage',
                'history_24h' => $this->systemMetricsService->getHourlyMetrics('ram', 24),
                'history_30d' => $this->systemMetricsService->getDailyMetrics('ram', 30),
            ],
        ];
    }

    /**
     * @return array<int, object>
     */
    private function buildRecentActivity(): array
    {
        $activities = UserActivity::orderBy('created_at', 'desc')
            ->limit(10)
            ->get();

        return $activities->map(static function ($activity): object {
            return (object) [
                'type' => $activity->activity_type,
                'message' => $activity->description,
                'icon' => $activity->icon,
                'icon_classes' => $activity->iconBadgeClasses(),
                'created_at' => $activity->created_at,
                'username' => $activity->username,
                'metadata' => $activity->metadata,
            ];
        })->all();
    }

    /**
     * Build the "Last 5 payments" widget payload (most recent records by id desc).
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildRecentPayments(): array
    {
        return Payment::query()
            ->orderByDesc('id')
            ->limit(5)
            ->get([
                'id',
                'created_at',
                'username',
                'email',
                'item_description',
                'invoice_amount',
                'payment_method',
                'payment_status',
                'invoice_status',
                'order_id',
            ])
            ->map(static function (Payment $payment): array {
                $createdAt = $payment->created_at;

                return [
                    'id' => (int) $payment->id,
                    'username' => (string) $payment->username,
                    'email' => (string) $payment->email,
                    'item_description' => (string) $payment->item_description,
                    'invoice_amount' => (string) $payment->invoice_amount,
                    'payment_method' => (string) $payment->payment_method,
                    'coin' => Payment::coinFor($payment->payment_method),
                    'payment_status' => (string) $payment->payment_status,
                    'invoice_state' => $payment->invoiceState(),
                    'invoice_status' => (string) ($payment->invoice_status ?? Payment::INVOICE_STATUS_PENDING),
                    'order_id' => (string) $payment->order_id,
                    'created_at' => $createdAt?->toIso8601String(),
                    'created_at_human' => $createdAt?->diffForHumans(),
                    'created_at_formatted' => $createdAt?->timezone(config('app.timezone'))->format('Y-m-d H:i'),
                ];
            })
            ->all();
    }
}
