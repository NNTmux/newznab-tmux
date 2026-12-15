<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\AdminDashboardSnapshotService;
use App\Services\Monitoring\GrafanaEmbedService;
use Illuminate\Console\Command;

class WarmAdminDashboard extends Command
{
    protected $signature = 'admin:warm-dashboard';

    protected $description = 'Rebuild and re-cache the admin dashboard snapshot (Cache::flexible payload)';

    public function handle(AdminDashboardSnapshotService $snapshot, GrafanaEmbedService $grafana): int
    {
        $start = microtime(true);
        $snapshot->warm($grafana->dashboardPanels() === []);
        $elapsed = (int) ((microtime(true) - $start) * 1000);

        $this->info("Admin dashboard snapshot warmed in {$elapsed} ms.");

        return self::SUCCESS;
    }
}
