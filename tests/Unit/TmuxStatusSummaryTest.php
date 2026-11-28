<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Tmux\TmuxStatusSummary;
use PHPUnit\Framework\TestCase;

class TmuxStatusSummaryTest extends TestCase
{
    public function test_a_healthy_monitor_only_reports_the_system_load(): void
    {
        $summary = TmuxStatusSummary::fromStatistics([
            'settings' => ['is_running' => 1],
            'killswitch' => ['pp' => false, 'coll' => false],
        ], 0.5);

        $this->assertSame('load 0.50', $summary);
    }

    public function test_it_leads_with_what_is_holding_processing_back(): void
    {
        $summary = TmuxStatusSummary::fromStatistics([
            'settings' => ['is_running' => 0],
            'killswitch' => ['pp' => true, 'coll' => true],
        ], 1.25);

        $this->assertSame('paused · post-processing limit reached · collection limit reached · load 1.25', $summary);
    }

    public function test_counts_are_left_to_the_monitor_pane(): void
    {
        $summary = TmuxStatusSummary::fromStatistics([
            'counts' => ['now' => ['releases' => 5, 'total_work' => 6, 'collections_table' => 7, 'binaries_table' => 8, 'parts_table' => 9]],
            'conncounts' => ['primary' => ['active' => 5, 'total' => 5]],
        ], 0.1);

        $this->assertSame('load 0.10', $summary);
    }

    public function test_nothing_to_report_gives_an_empty_summary(): void
    {
        $this->assertSame('', TmuxStatusSummary::fromStatistics([]));
    }
}
