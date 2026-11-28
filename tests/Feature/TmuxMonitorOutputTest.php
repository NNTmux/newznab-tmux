<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ConfigurationDomain;
use App\Services\Tmux\Tmux;
use App\Services\Tmux\TmuxMonitorService;
use App\Services\Tmux\TmuxOutput;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ConfigurationTestBuilder;
use Tests\TestCase;

class TmuxMonitorOutputTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'nntmux_nntp.server' => '127.0.0.1',
            'nntmux_nntp.use_alternate_nntp_server' => false,
        ]);
        DB::purge('sqlite');
        ConfigurationTestBuilder::updateRuntime(['tmux_running' => true]);
        ConfigurationTestBuilder::update(ConfigurationDomain::Tmux, ['post_mode' => 3, 'monitor_delay' => 1]);
        ConfigurationTestBuilder::update(ConfigurationDomain::Ingestion, ['collection_delay_hours' => 2]);
        Process::fake(['git *' => Process::result('test')]);
    }

    public function test_missing_query_setting_defaults_to_off_and_full_monitor_display_renders(): void
    {
        $this->assertSame(0, (new Tmux)->getMonitorSettings()['show_query']);

        $display = $this->renderMonitor();

        $this->assertStringContainsString('Monitor Running', $display);
        $this->assertStringContainsString('Collections', $display);
        $this->assertStringContainsString('PP Lists', $display);
        $this->assertStringNotContainsString('Query Block', $display);
    }

    public function test_display_is_redrawn_in_place_without_clearing_the_screen_first(): void
    {
        $display = $this->renderMonitor();

        $this->assertStringStartsWith("\033[?2026h\033[?7l\033[H\033[K", $display);
        $this->assertStringEndsWith("\n\033[J\033[3J\033[?7h\033[?2026l", $display);
        $this->assertGreaterThan(10, substr_count($display, "\n"));
        $this->assertSame(substr_count($display, "\n") - 1, substr_count($display, "\n\033[K"), 'every line must be erased before it is written');
    }

    public function test_a_frame_taller_than_the_pane_keeps_its_top_and_does_not_scroll(): void
    {
        $paneHeight = 12;

        $display = $this->renderMonitor(paneHeight: $paneHeight);

        $this->assertSame($paneHeight - 1, substr_count($display, "\n"), 'a newline on the last row would scroll the first line away');
        $this->assertStringContainsString('Monitor Running', $display);
        $this->assertStringContainsString('Binaries:', $display);
        $this->assertStringNotContainsString('PP Lists', $display);
        $this->assertStringNotContainsString("\033[J", $display);
        $this->assertStringEndsWith("\033[3J\033[?7h\033[?2026l", $display);
    }

    public function test_table_rules_are_whole_characters_as_wide_as_the_table_columns(): void
    {
        $display = $this->renderMonitor();

        $this->assertTrue(mb_check_encoding($display, 'UTF-8'));
        $this->assertSame(1, preg_match('/^\033\[K\033\[38;5;\d+m(─+)\033\[0m$/mu', $display, $rule));
        $heading = sprintf('%-16.16s %25s %25s', 'PP Lists', 'Unmatched', 'Matched');
        $this->assertStringContainsString($heading, $display);
        $this->assertSame(mb_strlen($heading), mb_strlen($rule[1]));
    }

    public function test_table_sizes_are_listed_one_per_line_so_they_fit_a_pane_of_any_width(): void
    {
        $display = $this->renderMonitor(counts: [
            'collections_table' => 12345, 'binaries_table' => 1234567, 'parts_table' => 98765432, 'missed_parts_table' => 42,
        ]);
        $plain = (string) preg_replace('/\033\[[0-9;?]*[A-Za-z]/', '', $display);

        $this->assertMatchesRegularExpression(
            '/^Collections:\s+12,345\s*\nBinaries:\s+1,234,567\s*\nParts:\s+98,765,432\s*\nParts in Repair:\s+42\s*$/m',
            $plain,
        );
        $this->assertDoesNotMatchRegularExpression('/^Collections\s+Binaries\s+Parts\s*$/m', $plain);
    }

    #[DataProvider('paneWidths')]
    public function test_tables_shrink_to_the_pane_instead_of_losing_their_right_hand_column(?int $paneWidth, int $valueWidth): void
    {
        $display = $this->renderMonitor(paneWidth: $paneWidth);

        $heading = sprintf("%-16.16s %{$valueWidth}s %{$valueWidth}s", 'PP Lists', 'Unmatched', 'Matched');
        $this->assertStringContainsString($heading, $display);
        $this->assertSame(1, preg_match('/^\033\[K\033\[38;5;\d+m(─+)\033\[0m$/mu', $display, $rule));
        $this->assertSame(mb_strlen($heading), mb_strlen($rule[1]));
        if ($paneWidth !== null && $paneWidth >= 46) {
            $this->assertLessThanOrEqual($paneWidth, mb_strlen($heading));
        }
    }

    /** @return iterable<string, array{?int, int}> */
    public static function paneWidths(): iterable
    {
        yield 'width unknown: full size' => [null, 25];
        yield 'wide pane: full size' => [106, 25];
        yield '160-column terminal' => [66, 24];
        yield '140-column terminal' => [56, 19];
        yield 'too narrow: counts keep room for their digits' => [36, 14];
    }

    public function test_display_accepts_older_monitor_state_without_optional_query_setting(): void
    {
        $this->assertStringContainsString('Monitor Running', $this->renderMonitor(omitQuerySetting: true));
    }

    public function test_lookup_switches_refresh_each_cycle_without_waiting_for_statistics_interval(): void
    {
        ConfigurationTestBuilder::update(ConfigurationDomain::Tmux, ['monitor_delay' => 300, 'post_non_mode' => 0, 'post_amazon_mode' => 0]);
        ConfigurationTestBuilder::update(ConfigurationDomain::Metadata, ['movie_lookup' => 0]);
        $monitor = new class extends TmuxMonitorService
        {
            public int $operationalRefreshes = 0;

            public int $slowRefreshes = 0;

            protected function refreshOperationalStatistics(): void
            {
                $this->operationalRefreshes++;
            }

            protected function refreshSlowStatistics(): void
            {
                $this->slowRefreshes++;
            }

            protected function updateConnectionCounts(): void {}
        };
        $monitor->initializeMonitor();
        $this->assertSame(0, $monitor->collectStatistics()['settings']['post_non']);

        DB::table('tmux_configurations')->update(['post_non_mode' => 1, 'post_amazon_mode' => 1]);
        DB::table('metadata_configurations')->update(['movie_lookup' => 1]);
        $updated = $monitor->collectStatistics();

        $this->assertSame(1, $updated['settings']['post_non']);
        $this->assertSame(1, $updated['settings']['post_amazon']);
        $this->assertSame(1, $updated['settings']['processmovies']);
        $this->assertSame(1, $monitor->operationalRefreshes);
        $this->assertSame(1, $monitor->slowRefreshes);

        DB::table('tmux_configurations')->update(['post_non_mode' => 0, 'post_amazon_mode' => 0]);
        $disabled = $monitor->collectStatistics();
        $this->assertSame(0, $disabled['settings']['post_non']);
        $this->assertSame(0, $disabled['settings']['post_amazon']);
    }

    #[DataProvider('querySettings')]
    public function test_retired_query_setting_is_ignored(string $value): void
    {
        DB::statement('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
        DB::table('settings')->insert(['name' => 'showquery', 'value' => $value]);

        $display = $this->renderMonitor();

        $this->assertStringNotContainsString('Query Block', $display);
    }

    /** @return iterable<string, array{string}> */
    public static function querySettings(): iterable
    {
        yield 'enabled' => ['1'];
        yield 'disabled' => ['0'];
    }

    /** @param array<string, int> $counts */
    private function renderMonitor(bool $omitQuerySetting = false, ?int $paneWidth = null, array $counts = [], ?int $paneHeight = null): string
    {
        $runVar = (new TmuxMonitorService)->initializeMonitor();
        $runVar['conncounts'] = ['primary' => ['active' => 0, 'total' => 0]];
        $runVar['counts']['now'] = [...$runVar['counts']['now'], ...$counts];
        if ($omitQuerySetting) {
            unset($runVar['settings']['show_query']);
        }
        $output = new TmuxOutput;
        $pdo = $this->createMock(PDO::class);
        $pdo->method('getAttribute')->with(PDO::ATTR_SERVER_INFO)->willReturn('Threads: 1 Questions: 1 Slow queries: 0 Opens: 1 Open tables: 1 Queries per second avg: 1');
        $output->pdo = $pdo;

        ob_start();
        try {
            $output->updateMonitorPane($runVar, $paneWidth, $paneHeight);

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
