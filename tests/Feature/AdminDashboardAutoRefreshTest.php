<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class AdminDashboardAutoRefreshTest extends TestCase
{
    public function test_initial_dashboard_embeds_an_escaped_snapshot_and_keeps_refresh_targets_for_empty_payments(): void
    {
        $dashboard = [
            'generated_at_time' => '12:30:00',
            'registrationStatus' => ['effective_status_label' => 'Invite', 'manual_status_label' => 'Closed', 'message' => 'Invitation only'],
            'stats' => [
                'releases' => 12534982, 'releases_today' => 1, 'users' => 50, 'users_today' => 2,
                'groups' => 24, 'active_groups' => 20, 'failed' => 4, 'reported' => 3,
                'soft_deleted_users' => 4, 'permanently_deleted_users' => 7,
            ],
            'recent_activity' => [['message' => '</script><script>alert(1)</script>']],
            'recent_payments' => [],
        ];
        $html = view('admin.dashboard', ['dashboard' => $dashboard, 'grafanaPanels' => []])->render();
        $this->assertStringContainsString('x-data="adminDashboard"', $html);
        $this->assertStringContainsString(route('admin.api.dashboard-data'), $html);
        $this->assertStringContainsString('12,534,982', $html);
        $this->assertStringContainsString('12:30:00', $html);
        $this->assertStringContainsString('Health every minute · Statistics every 15 min', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertSame(1, preg_match('~data-snapshot>(.*?)</script>~s', $html, $matches));
        $this->assertSame($dashboard, json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('x-show="payments.length"', $html);
        $this->assertStringContainsString('revenue.revenue_year', $html);
        $this->assertStringContainsString('revenue.revenue_30d', $html);
        $this->assertStringContainsString('data-chart="cpu"', $html);
        $this->assertStringContainsString('data-chart="ram"', $html);
        $this->assertStringContainsString('data-chart="downloads"', $html);
        $this->assertStringContainsString('data-chart="api_hits"', $html);

        $grafana = view('admin.dashboard', [
            'dashboard' => $dashboard,
            'grafanaPanels' => [['title' => 'CPU', 'url' => '/grafana/panel']],
        ])->render();
        $this->assertStringContainsString('x-data="grafanaPanels"', $grafana);
        $this->assertStringNotContainsString('data-chart="cpu"', $grafana);
        $this->assertStringNotContainsString('data-chart="ram"', $grafana);
        $this->assertStringContainsString('data-chart="downloads"', $grafana);
    }

    public function test_dashboard_warmer_runs_every_fifteen_minutes_without_overlapping(): void
    {
        $events = app(Schedule::class)->events();
        $warmer = collect($events)->first(
            static fn ($event): bool => str_contains($event->command ?? '', 'admin:warm-dashboard')
        );

        $this->assertNotNull($warmer);
        $this->assertSame('*/15 * * * *', $warmer->expression);
        $this->assertTrue($warmer->withoutOverlapping);
    }
}
