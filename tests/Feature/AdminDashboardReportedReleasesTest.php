<?php

namespace Tests\Feature;

use Tests\TestCase;

class AdminDashboardReportedReleasesTest extends TestCase
{
    /**
     * Test that the dashboard blade template contains reported releases widget markup.
     */
    public function test_dashboard_blade_contains_reported_releases_widget(): void
    {
        $content = view('partials.admin-dashboard.overview', ['dashboard' => ['stats' => [
            'releases' => 100, 'releases_today' => 2, 'users' => 10, 'users_today' => 1, 'active_groups' => 1,
            'groups' => 2, 'failed' => 0, 'reported' => 1234, 'soft_deleted_users' => 3, 'permanently_deleted_users' => 5,
        ]]])->render();
        $this->assertStringContainsString('Reported Releases', $content);
        $this->assertStringContainsString('1,234', $content);
        $this->assertStringContainsString(route('admin.release-reports'), $content);
        $this->assertStringContainsString('View reports', $content);
        $this->assertSame(6, substr_count($content, 'data-stat='));
    }

    /**
     * Test that the dashboard snapshot exposes the reported-releases count.
     *
     * The "stats" payload is built by AdminDashboardSnapshotService and
     * surfaced to the Blade view (and to the auto-refresh JSON endpoint)
     * through AdminPageController, so the assertions live on the service.
     */
    public function test_controller_stats_method_has_reported_key(): void
    {
        $servicePath = app_path('Services/AdminDashboardSnapshotService.php');

        $this->assertFileExists($servicePath);

        $content = (string) file_get_contents($servicePath);

        $this->assertStringContainsString("'reported'", $content);
        $this->assertStringContainsString('ReleaseReport::', $content);

        $controllerPath = app_path('Http/Controllers/Admin/AdminPageController.php');
        $controllerContent = (string) file_get_contents($controllerPath);

        // Controller still surfaces the snapshot stats payload to the view
        // and the JSON endpoint used by the auto-refresh JS.
        $this->assertStringContainsString("'stats' => \$payload['stats']", $controllerContent);
    }
}
