<?php

namespace Tests\Feature;

use Tests\TestCase;

class AdminDashboardRegistrationStatusWidgetTest extends TestCase
{
    public function test_dashboard_blade_contains_registration_status_widget(): void
    {
        $html = view('partials.admin-dashboard.registration', ['dashboard' => [
            'registrationStatus' => [
                'effective_status_label' => 'Open',
                'manual_status_label' => 'Closed',
                'message' => 'Temporarily open',
            ],
        ]])->render();

        $this->assertStringContainsString('Site Registration Status', $html);
        $this->assertStringContainsString(route('admin.registrations.index'), $html);
        $this->assertStringContainsString('Open', $html);
        $this->assertStringContainsString('Closed', $html);
        $this->assertStringContainsString('Temporarily open', $html);
        $this->assertStringContainsString('registration.periodDates', $html);
        $this->assertStringContainsString('Manage Registrations', $html);
    }

    public function test_dashboard_controller_provides_registration_widget_data(): void
    {
        // The dashboard view receives `registrationStatus` / `nextRegistrationPeriod`
        // built by AdminDashboardSnapshotService, and the auto-refresh JSON
        // endpoint serialises the same payload for the client.
        $snapshotPath = app_path('Services/AdminDashboardSnapshotService.php');
        $controllerPath = app_path('Http/Controllers/Admin/AdminPageController.php');

        $this->assertFileExists($snapshotPath);
        $this->assertFileExists($controllerPath);

        $snapshotContent = (string) file_get_contents($snapshotPath);
        $controllerContent = (string) file_get_contents($controllerPath);

        // Snapshot builds the registration data used by the widget.
        $this->assertStringContainsString('RegistrationStatusService', $snapshotContent);
        $this->assertStringContainsString("'registrationStatus' => \$registrationStatus", $snapshotContent);
        $this->assertStringContainsString("'nextRegistrationPeriod' => \$nextRegistrationPeriod", $snapshotContent);
        $this->assertStringContainsString('getNextUpcomingPeriod', $snapshotContent);

        // Controller passes the snapshot fields through to the Blade view
        // and the JSON endpoint consumed by the auto-refresh JS.
        $this->assertStringContainsString("'nextRegistrationPeriod' => \$serializePeriod(\$payload['nextRegistrationPeriod'])", $controllerContent);
        $this->assertStringContainsString("'registrationStatus' => \$registrationPayload", $controllerContent);
    }
}
