<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

class AdminDashboardSummaryWindowTest extends TestCase
{
    public function test_per_day_series_uses_same_source_layering(): void
    {
        $servicePath = app_path('Services/UserStatsService.php');
        $content = (string) file_get_contents($servicePath);

        // Both per-day series helpers must delegate to the shared builder so
        // the chart and headline summary stay consistent.
        $this->assertStringContainsString(
            'private function buildPerDaySeries(int $days, string $statColumn, callable $liveCurrentHourCounter): array',
            $content
        );
        $this->assertStringContainsString(
            "return \$this->buildPerDaySeries(\n            \$days,\n            'downloads_count',",
            $content
        );
        $this->assertStringContainsString(
            "return \$this->buildPerDaySeries(\n            \$days,\n            'api_hits_count',",
            $content
        );
    }

    public function test_dashboard_data_endpoint_returns_stats_and_registration(): void
    {
        $controllerPath = app_path('Http/Controllers/Admin/AdminPageController.php');

        $this->assertFileExists($controllerPath);

        $content = (string) file_get_contents($controllerPath);

        // Auto-refresh JS depends on these payload keys to update the
        // headline tiles and registration panel without a page reload.
        $this->assertStringContainsString("'stats' => \$payload['stats'],", $content);
        $this->assertStringContainsString("'registrationStatus' => \$registrationPayload,", $content);
        $this->assertStringContainsString("'nextRegistrationPeriod' => \$serializePeriod(\$payload['nextRegistrationPeriod']),", $content);
        $this->assertStringContainsString("'generated_at_time' => \$generatedAtCarbon->format('H:i:s'),", $content);
    }

    public function test_collect_stats_runs_every_fifteen_minutes(): void
    {
        $consolePath = base_path('routes/console.php');

        $this->assertFileExists($consolePath);

        $content = (string) file_get_contents($consolePath);

        $this->assertStringContainsString(
            "Schedule::command('nntmux:collect-stats')->everyFifteenMinutes()",
            $content,
            'The user activity stats collector should run every 15 minutes so '
            .'the hourly aggregate catches up shortly after each hour boundary.'
        );
    }

    public function test_registration_writes_invalidate_dashboard_snapshot(): void
    {
        $servicePath = app_path('Services/RegistrationStatusService.php');
        $content = (string) file_get_contents($servicePath);

        $this->assertStringContainsString('use Illuminate\\Support\\Facades\\Cache;', $content);
        $this->assertStringContainsString(
            'Cache::forget(AdminDashboardSnapshotService::CACHE_KEY);',
            $content
        );
        // Each public write path drops the snapshot.
        $this->assertSame(
            6,
            substr_count($content, '$this->forgetDashboardSnapshot();'),
            'updateManualStatus, createPeriod, updatePeriod, togglePeriod, '
            .'disableExpiredPeriods and deletePeriod must all forget the dashboard snapshot.'
        );
    }
}
