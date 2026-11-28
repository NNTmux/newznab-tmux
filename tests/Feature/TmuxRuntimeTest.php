<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\TmuxStart;
use App\Enums\TmuxMode;
use App\Enums\TmuxPaneRole;
use App\Services\Tmux\TmuxCommand;
use App\Services\Tmux\TmuxLayoutBuilder;
use App\Services\Tmux\TmuxPaneManager;
use App\Services\Tmux\TmuxSessionManager;
use App\Services\Tmux\TmuxTaskRunner;
use App\Services\Tmux\TmuxTheme;
use App\Services\Tmux\TmuxThemeApplier;
use App\Services\Tmux\TmuxVersion;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Process;
use Tests\Support\ConfigurationTestBuilder;
use Tests\TestCase;

class TmuxRuntimeTest extends TestCase
{
    private string $socket;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $version = new Process(['tmux', '-V']);
        $version->run();
        if (! $version->isSuccessful()) {
            $this->markTestSkipped('tmux is unavailable.');
        }
        $this->socket = 'nntmux-test-'.bin2hex(random_bytes(8));
        config(['tmux.socket_name' => $this->socket, 'tmux.config_file' => '/dev/null']);
    }

    protected function tearDown(): void
    {
        if (isset($this->socket)) {
            (new Process(['tmux', '-L', $this->socket, 'kill-server']))->run();
        }
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public function test_layouts_and_roles_survive_an_existing_server_with_remain_on_exit_off(): void
    {
        $this->tmux(['new-session', '-d', '-s', 'unrelated', 'sleep', '60']);
        $this->tmux(['set-option', '-gw', 'remain-on-exit', 'off']);
        foreach (TmuxMode::cases() as $mode) {
            $session = 'mode-'.$mode->value;
            $layout = new class(new TmuxSessionManager($session)) extends TmuxLayoutBuilder
            {
                protected function createOptionalWindows(): void {}
            };
            $this->assertTrue($layout->buildLayout($mode->value), (string) $layout->lastError());
            $panes = new TmuxPaneManager($session);
            $roles = array_column($panes->paneSnapshot(), 'role');
            $expected = array_map(static fn (TmuxPaneRole $role): string => $role->value, array_values($mode->tasks()));
            $this->assertEqualsCanonicalizing(['monitor', ...$expected], $roles);
            foreach ($mode->tasks() as $role) {
                $id = $panes->paneForRole($role);
                $this->assertTrue($panes->respawnPane($id, [PHP_BINARY, '-r', 'exit(0);']));
            }
            $this->await(function () use ($panes): bool {
                $panes->refresh();

                return array_filter($panes->paneSnapshot(), static fn (array $state): bool => ! $state['dead']) === [];
            });
            $this->assertCount(count($expected) + 1, $panes->paneSnapshot());
        }
        $this->assertTrue((new TmuxSessionManager('unrelated'))->sessionExists());
    }

    #[DataProvider('paneDiscoveryLocales')]
    public function test_pane_discovery_and_legacy_fallback_preserve_tabs_in_each_locale(string $locale): void
    {
        $previousEnvironment = [];
        foreach (['LC_ALL' => $locale, 'LANG' => 'C.UTF-8', 'TMUX' => null] as $name => $value) {
            $previousEnvironment[$name] = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
            putenv($value === null ? $name : $name.'='.$value);
            if ($value === null) {
                unset($_ENV[$name], $_SERVER[$name]);
            } else {
                $_ENV[$name] = $_SERVER[$name] = $value;
            }
        }

        try {
            $session = new TmuxSessionManager('locale-discovery');
            $paneId = $session->createSession();
            $this->assertNotNull($paneId, (string) $session->lastError());

            $output = new Process(TmuxCommand::arguments([
                'list-panes', '-t', $session->target(), '-F', "#{pane_id}\t#{pane_index}",
            ]));
            $output->mustRun();
            $this->assertSame($paneId."\t0\n", $output->getOutput());

            $panes = new TmuxPaneManager('locale-discovery');
            $this->assertSame('', $panes->paneSnapshot()[$paneId]['role']);
            $this->assertSame($paneId, $panes->paneForRole(TmuxPaneRole::Monitor, '0.0'));

            $discovered = new TmuxPaneManager('locale-discovery');
            $this->assertSame($paneId, $discovered->paneForRole(TmuxPaneRole::Monitor));
            $this->assertSame('monitor', $discovered->paneSnapshot()[$paneId]['role']);
            $this->assertSame(['0:0'], array_keys($session->listPanes()));
        } finally {
            foreach ($previousEnvironment as $name => [$value, $environmentValue, $serverValue]) {
                putenv($value === false ? $name : $name.'='.$value);
                if ($environmentValue === null) {
                    unset($_ENV[$name]);
                } else {
                    $_ENV[$name] = $environmentValue;
                }
                if ($serverValue === null) {
                    unset($_SERVER[$name]);
                } else {
                    $_SERVER[$name] = $serverValue;
                }
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function paneDiscoveryLocales(): iterable
    {
        yield 'C overrides UTF-8 LANG' => ['C'];
        yield 'UTF-8 locale' => ['C.UTF-8'];
    }

    public function test_theme_styles_only_the_nntmux_session_and_keeps_icon_titles(): void
    {
        config(['tmux.fonts.use_nerd_fonts' => true, 'tmux.theme.enabled' => true]);
        $this->tmux(['new-session', '-d', '-s', 'unrelated', 'sleep', '60']);
        $globalStatusStyle = $this->tmuxOutput(['show-options', '-g', '-v', 'status-style']);
        $sessions = new TmuxSessionManager('themed');
        $layout = new class($sessions) extends TmuxLayoutBuilder
        {
            protected function createOptionalWindows(): void {}
        };
        $this->assertTrue($layout->buildLayout(TmuxMode::Full->value), (string) $layout->lastError());
        $theme = new TmuxTheme((array) config('tmux.theme'), TmuxVersion::parse($this->tmuxOutput(['display-message', '-p', '#{version}'])), true);

        $applier = new TmuxThemeApplier($sessions);

        $this->assertTrue($applier->apply(), (string) $applier->lastError());
        foreach (['status-style', 'status-left', 'status-right', 'prefix2'] as $option) {
            $this->assertSame($theme->sessionOptions()[$option], $this->tmuxOutput(['show-options', '-v', '-t', '=themed:', $option]), $option);
        }
        $windows = array_unique(array_column((new TmuxPaneManager('themed'))->paneSnapshot(), 'window'));
        $this->assertCount(4, $windows);
        foreach ($windows as $window) {
            foreach (['pane-border-status', 'pane-border-format', 'remain-on-exit-format', 'allow-rename'] as $option) {
                $this->assertSame($theme->windowOptions()[$option], $this->tmuxOutput(['show-options', '-w', '-v', '-t', $window, $option]), $option);
            }
        }
        $this->assertSame($globalStatusStyle, $this->tmuxOutput(['show-options', '-g', '-v', 'status-style']));
        $this->assertSame('off', $this->tmuxOutput(['show-options', '-A', '-w', '-v', '-t', '=unrelated:', 'pane-border-status']));
        $this->assertStringContainsString('client-attached', $this->tmuxOutput(['show-hooks', '-t', '=themed:']));
        $this->assertStringContainsString('display-menu', $this->tmuxOutput(['list-keys', '-T', 'prefix', 'N']));
        $titles = $sessions->listPanes();
        $this->assertSame("\u{f0379} Monitor", $titles['0:0']);
        $this->assertContains("\u{f008} Movies", $titles);
    }

    public function test_pane_border_follows_a_worker_from_running_to_sleeping_to_idle(): void
    {
        $sessions = new TmuxSessionManager('badges');
        $pane = (string) $sessions->createSession();
        $panes = new TmuxPaneManager('badges');
        $this->assertTrue($panes->setPaneRole($pane, TmuxPaneRole::Binaries));
        $this->assertTrue($panes->setPaneTitle($pane, 'Binaries'));
        $theme = new TmuxTheme((array) config('tmux.theme'), TmuxVersion::parse($this->tmuxOutput(['display-message', '-p', '#{version}'])), false);
        foreach (['pane-border-format', 'remain-on-exit-format'] as $option) {
            $this->tmux(['set-option', '-w', '-t', $pane, $option, $theme->windowOptions()[$option]]);
        }
        $this->assertSame('Binaries ○ stopped', $this->paneBorder($pane));
        $runner = new TmuxTaskRunner('badges');
        $gate = $this->temporaryFile();
        unlink($gate);
        $worker = 'while [ ! -e '.escapeshellarg($gate).' ]; do sleep 0.05; done; exit 7';

        $this->assertTrue($panes->respawnPane($pane, ['bash', '-c', $runner->buildCommand($worker, ['sleep' => 30])]));
        $this->await(fn (): bool => $this->paneBorder($pane) === 'Binaries ● running');

        touch($gate);
        $this->await(fn (): bool => $this->paneBorder($pane) === 'Binaries ◐ sleeping ✖ exit 7');

        $this->assertTrue($panes->respawnPane($pane, ['true'], kill: true));
        $this->await(function () use ($panes, $pane): bool {
            $panes->refresh();

            return ! $panes->isAlive($pane);
        });
        $runner->beginCycle();
        $this->assertTrue($runner->runTask('Binaries', ['role' => TmuxPaneRole::Binaries, 'command' => 'true', 'enabled' => false]));
        $this->await(fn (): bool => $this->paneBorder($pane) === 'Binaries ○ idle: disabled in settings');
        // tmux writes the footer into the pane when the message exits, so the state must already be set by then.
        $this->await(fn (): bool => str_contains($this->tmuxOutput(['capture-pane', '-p', '-t', $pane]), 'idle since'));
    }

    public function test_status_bar_shows_the_published_summary_and_marks_a_failing_window(): void
    {
        $sessions = new TmuxSessionManager('status');
        $pane = (string) $sessions->createSession('Monitor');
        $panes = new TmuxPaneManager('status');
        $window = $panes->paneSnapshot()[$pane]['window'];
        $theme = new TmuxTheme((array) config('tmux.theme'), TmuxVersion::parse($this->tmuxOutput(['display-message', '-p', '#{version}'])), false);
        $this->tmux(['set-option', '-t', $sessions->target(), 'status-right', $theme->sessionOptions()['status-right']]);
        $this->tmux(['set-option', '-w', '-t', $window, 'window-status-format', $theme->windowOptions()['window-status-format']]);
        $rendered = fn (string $option): string => trim((string) preg_replace('/#\[[^\]]*\]/', '', $this->tmuxOutput(['display-message', '-p', '-t', $pane, "#{E:{$option}}"])));
        $this->assertSame('0 Monitor', $rendered('window-status-format'));
        $withoutSummary = $rendered('status-right');
        $this->assertStringNotContainsString('queue', $withoutSummary);
        $this->assertSame($this->tmuxOutput(['display-message', '-p', '-t', $pane, '#{window_width}x#{window_height}']), implode('x', (array) $panes->paneSize($pane)));
        $this->assertNull($panes->paneSize('%999999'));

        $this->assertTrue($panes->publishSummary('releases 10 · queue 5; done'));
        $this->assertTrue($panes->markWindowAlerts([$window], []));

        $this->assertStringStartsWith('releases 10 · queue 5; done', $rendered('status-right'));
        $this->assertSame('0 Monitor ✖', $rendered('window-status-format'));

        $this->assertTrue($panes->markWindowAlerts([], [$window]));
        $this->assertSame('0 Monitor', $rendered('window-status-format'));

        // Nothing to report: the segment disappears instead of leaving an empty gap.
        $this->assertTrue($panes->publishSummary(''));
        $this->assertSame($withoutSummary, $rendered('status-right'));
    }

    public function test_default_socket_session_is_visible_to_a_plain_tmux_client(): void
    {
        $directory = sys_get_temp_dir().'/'.$this->socket;
        mkdir($directory, 0700);
        $previous = getenv('TMUX_TMPDIR');
        $previousEnvironment = $_ENV['TMUX_TMPDIR'] ?? null;
        putenv('TMUX_TMPDIR='.$directory);
        $_ENV['TMUX_TMPDIR'] = $directory;
        config(['tmux.socket_name' => '']);
        $session = new TmuxSessionManager('plain-client');

        try {
            $this->assertNotNull($session->createSession(), (string) $session->lastError());
            $plainClient = new Process(['tmux', 'has-session', '-t', '=plain-client']);
            $plainClient->run();
            $this->assertTrue($plainClient->isSuccessful(), $plainClient->getErrorOutput());
        } finally {
            $session->killSession();
            putenv($previous === false ? 'TMUX_TMPDIR' : 'TMUX_TMPDIR='.$previous);
            if ($previousEnvironment === null) {
                unset($_ENV['TMUX_TMPDIR']);
            } else {
                $_ENV['TMUX_TMPDIR'] = $previousEnvironment;
            }
            $socketDirectory = $directory.'/tmux-'.posix_getuid();
            @unlink($socketDirectory.'/default');
            @rmdir($socketDirectory);
            rmdir($directory);
        }
    }

    public function test_empty_available_queue_preserves_active_worker_and_safe_respawn_refuses_races(): void
    {
        $session = new TmuxSessionManager('custom-session');
        $id = $session->createSession();
        $this->assertNotNull($id);
        $panes = new TmuxPaneManager('custom-session');
        $this->assertTrue($panes->setPaneRole($id, TmuxPaneRole::PostAdditional), (string) $panes->lastError());
        $marker = $this->temporaryFile();
        $this->assertTrue($panes->respawnPane($id, [PHP_BINARY, '-r', 'usleep(700000); file_put_contents($argv[1], "finished");', $marker]), (string) $panes->lastError());
        $runner = new TmuxTaskRunner('custom-session');
        $runner->beginCycle();
        $this->assertTrue($runner->runPaneTask('ppadditional', [], ['settings' => ['post' => 3], 'counts' => ['now' => ['work_available' => 0, 'processnfo' => 0]]]));
        $this->assertFalse($panes->respawnPane($id, [PHP_BINARY, '-r', 'exit(0);']));
        $this->await(function () use ($panes, $id, $marker): bool {
            $panes->refresh();

            return $panes->paneSnapshot()[$id]['dead'] && file_get_contents($marker) === 'finished';
        });
        $this->assertSame(0, $panes->paneSnapshot()[$id]['exit_code']);
    }

    public function test_exact_session_lookup_never_matches_a_prefix_and_retains_its_id(): void
    {
        $production = new TmuxSessionManager('nntmux-prod');
        $this->assertNotNull($production->createSession());
        $missing = new TmuxSessionManager('nntmux');
        $this->assertFalse($missing->sessionExists());
        $this->assertTrue($missing->killSession());
        $this->assertTrue($production->sessionExists());
        $target = $production->target();
        // Keep the private server alive so session IDs are not reset.
        $keeper = new TmuxSessionManager('keeper');
        $this->assertNotNull($keeper->createSession());
        $this->assertTrue($production->killSession());
        $replacement = new TmuxSessionManager('nntmux-prod');
        $this->assertNotNull($replacement->createSession());
        $this->assertSame($target, $production->target());
        $this->assertFalse($production->sessionExists());
        $this->assertTrue($production->killSession());
        $this->assertTrue($replacement->sessionExists());
    }

    public function test_native_logging_preserves_worker_exit_status_through_cooldown_and_repeated_pipe_setup(): void
    {
        $session = new TmuxSessionManager('logging');
        $id = $session->createSession();
        $this->assertNotNull($id);
        $panes = new TmuxPaneManager('logging');
        $log = $this->temporaryFile();
        $command = (new TmuxTaskRunner('logging'))->buildCommand('printf "worker stdout\\n"; printf "worker stderr\\n" >&2; sleep 0.2; exit 7', ['sleep' => 0]);
        $this->assertTrue($panes->respawnLoggedPane($id, ['bash', '-c', $command], $log), (string) $panes->lastError());
        $panes->refresh();
        $this->assertTrue($panes->logPane($id, $log));
        $this->assertTrue($panes->logPane($id, $log));
        $this->await(function () use ($panes, $id, $log): bool {
            $panes->refresh();

            return $panes->paneSnapshot()[$id]['dead'] && str_contains(file_get_contents($log), 'worker stderr');
        });
        $this->assertSame(7, $panes->paneSnapshot()[$id]['exit_code']);
        $this->assertSame(7, $panes->paneSnapshot()[$id]['last_exit']);
        $this->assertSame($log, $this->tmuxOutput(['display-message', '-p', '-t', $id, '#{@nntmux_log}']));
        $this->assertStringContainsString('worker stdout', file_get_contents($log));
        $this->assertStringContainsString(date('Y-m-d'), file_get_contents($log));
    }

    public function test_logging_remains_attached_across_repeated_batches(): void
    {
        $session = new TmuxSessionManager('repeated-logging');
        $id = $session->createSession();
        $this->assertNotNull($id);
        $panes = new TmuxPaneManager('repeated-logging');
        $log = $this->temporaryFile();
        for ($batch = 1; $batch <= 2; $batch++) {
            $panes->refresh();
            $this->assertTrue($panes->respawnLoggedPane($id, [PHP_BINARY, '-r', 'echo $argv[1];', 'batch-'.$batch], $log));
            $this->await(function () use ($panes, $id, $log, $batch): bool {
                $panes->refresh();

                return $panes->paneSnapshot()[$id]['dead'] && str_contains(file_get_contents($log), 'batch-'.$batch);
            });
        }
        $this->assertStringContainsString('batch-1', file_get_contents($log));
        $this->assertStringContainsString('batch-2', file_get_contents($log));
    }

    public function test_monitor_startup_acknowledges_readiness_in_a_custom_session(): void
    {
        $root = sys_get_temp_dir().'/nntmux monitor '.bin2hex(random_bytes(8));
        mkdir($root, 0700);
        $originalBase = base_path();
        $script = '<?php $socket = '.var_export($this->socket, true).'; $session = ""; $channel = ""; foreach ($argv as $arg) { if (str_starts_with($arg, "--session=")) { $session = substr($arg, 10); } if (str_starts_with($arg, "--ready-channel=")) { $channel = substr($arg, 16); } } file_put_contents(__DIR__."/selected", $session); $process = proc_open(["tmux", "-L", $socket, "wait-for", "-S", $channel], [STDIN, STDOUT, STDERR], $pipes); exit(proc_close($process));';
        file_put_contents($root.'/artisan', $script);
        $this->app->setBasePath($root);
        try {
            $session = new TmuxSessionManager('selected-session');
            $id = $session->createSession();
            $this->assertNotNull($id);
            $panes = new TmuxPaneManager('selected-session');
            $this->assertTrue($panes->setPaneRole($id, TmuxPaneRole::Monitor));
            $command = new TmuxStart;
            $command->setOutput(new OutputStyle(new ArrayInput([]), new BufferedOutput));
            (new \ReflectionMethod($command, 'startMonitor'))->invoke($command, 'selected-session');
            $this->assertSame('selected-session', file_get_contents($root.'/selected'));
        } finally {
            $this->app->setBasePath($originalBase);
            app('files')->deleteDirectory($root);
        }
    }

    public function test_direct_worker_arguments_directory_and_environment_are_literal(): void
    {
        $session = new TmuxSessionManager('literal-argv');
        $id = $session->createSession();
        $this->assertNotNull($id);
        $panes = new TmuxPaneManager('literal-argv');
        $marker = $this->temporaryFile();
        $value = 'literal spaces; $(token)';
        $this->assertTrue($panes->respawnPane($id, [PHP_BINARY, '-r', 'file_put_contents($argv[1], json_encode([getcwd(), getenv("NNTMUX_TEST_VALUE"), $argv[2]]));', $marker, $value], directory: '/tmp', environment: ['NNTMUX_TEST_VALUE' => $value]));
        $this->await(static fn (): bool => file_get_contents($marker) !== '');
        $this->assertSame(['/tmp', $value, $value], json_decode(file_get_contents($marker), true));
    }

    public function test_exit_hook_signals_and_heartbeat_are_scoped_to_the_selected_session(): void
    {
        $session = new TmuxSessionManager('hook-session');
        $id = $session->createSession();
        $this->assertNotNull($id);
        $panes = new TmuxPaneManager('hook-session');
        $this->assertTrue($panes->installExitHook());
        $this->assertTrue($panes->heartbeat());
        $this->assertEqualsWithDelta(time(), $panes->heartbeatTime(), 1);
        $this->assertTrue($panes->respawnPane($id, [PHP_BINARY, '-r', 'usleep(200000);']));
        $started = microtime(true);
        $panes->waitForExit(3);
        $this->assertLessThan(2, microtime(true) - $started);
    }

    #[DataProvider('drainingWorkerRoles')]
    public function test_waiting_stop_finishes_active_batches_before_closing_the_session(TmuxPaneRole $role): void
    {
        ConfigurationTestBuilder::updateRuntime(['tmux_running' => true]);
        $keeper = new TmuxSessionManager('unrelated');
        $this->assertNotNull($keeper->createSession(), (string) $keeper->lastError());
        $session = new TmuxSessionManager('draining');
        $pane = $session->createSession();
        $this->assertNotNull($pane);
        $panes = new TmuxPaneManager('draining');
        $this->assertTrue($panes->setPaneRole($pane, $role));
        $monitor = $panes->splitHorizontal($pane, 50);
        $this->assertNotNull($monitor);
        $this->assertTrue($panes->setPaneRole($monitor, TmuxPaneRole::Monitor));
        $this->assertTrue($panes->respawnPane($monitor, ['sleep', '60']));
        $scraper = $panes->splitVertical($monitor, 50);
        $this->assertNotNull($scraper);
        $this->assertTrue($panes->setPaneRole($scraper, TmuxPaneRole::IrcScraper));
        $this->assertTrue($panes->respawnPane($scraper, ['sleep', '60']));
        $marker = $this->temporaryFile();
        $runner = new TmuxTaskRunner('draining');
        $script = 'file_put_contents($argv[1], "started\n"); usleep(750000); file_put_contents($argv[1], "finished\n", FILE_APPEND);';
        $worker = implode(' ', array_map('escapeshellarg', [PHP_BINARY, '-r', $script, $marker]));
        $batch = (new \ReflectionMethod($runner, 'batchCommand'))->invoke($runner, [$worker, 'printf "batch complete\\n" >> '.escapeshellarg($marker)]);
        $this->assertTrue($panes->respawnPane($pane, ['bash', '-c', $runner->buildCommand($batch, ['sleep' => 0])]));
        $this->await(static fn (): bool => str_contains(file_get_contents($marker), 'started'));

        $started = microtime(true);
        $this->artisan('tmux:stop --session=draining --force --wait --timeout=5')->assertExitCode(0);

        $this->assertLessThan(4, microtime(true) - $started);
        $this->assertSame("started\nfinished\nbatch complete\n", file_get_contents($marker));
        $this->assertSame(0, (int) DB::table('processing_runtime_states')->value('tmux_running'));
        $this->assertSame(1, (int) DB::table('processing_runtime_states')->value('stop_requested'));
        $this->assertFalse($session->sessionExists());
        $this->assertTrue($keeper->sessionExists());
    }

    /** @return iterable<string, array{TmuxPaneRole}> */
    public static function drainingWorkerRoles(): iterable
    {
        yield 'parallel processing' => [TmuxPaneRole::PostAdditional];
        yield 'sequential processing' => [TmuxPaneRole::Sequential];
    }

    #[DataProvider('waitingStopTimeouts')]
    public function test_waiting_stop_closes_unfinished_panes_when_the_timeout_expires(TmuxPaneRole $role, int $timeout): void
    {
        ConfigurationTestBuilder::updateRuntime(['tmux_running' => true]);
        $keeper = new TmuxSessionManager('unrelated');
        $this->assertNotNull($keeper->createSession(), (string) $keeper->lastError());
        $session = new TmuxSessionManager('draining');
        $pane = $session->createSession();
        $this->assertNotNull($pane);
        $panes = new TmuxPaneManager('draining');
        $this->assertTrue($panes->setPaneRole($pane, $role));
        $marker = $this->temporaryFile();
        $script = 'file_put_contents($argv[1], "started\\n"); sleep(30); file_put_contents($argv[1], "finished\\n", FILE_APPEND);';
        $this->assertTrue($panes->respawnPane($pane, [PHP_BINARY, '-r', $script, $marker]));
        $this->await(static fn (): bool => str_contains(file_get_contents($marker), 'started'));

        $started = microtime(true);
        $this->artisan('tmux:stop', ['--session' => 'draining', '--force' => true, '--wait' => true, '--timeout' => $timeout])
            ->expectsOutput('Wait timeout reached; stopping remaining panes and closing the processing session.')
            ->assertExitCode(0);

        $elapsed = microtime(true) - $started;
        $this->assertGreaterThanOrEqual($timeout, $elapsed);
        $this->assertLessThan($timeout + 3, $elapsed);
        $this->assertSame("started\n", file_get_contents($marker));
        $this->assertFalse($session->sessionExists());
        $this->assertTrue($keeper->sessionExists());
        $this->assertSame(0, (int) DB::table('processing_runtime_states')->value('tmux_running'));
        $this->assertSame(1, (int) DB::table('processing_runtime_states')->value('stop_requested'));
    }

    /** @return iterable<string, array{TmuxPaneRole, int}> */
    public static function waitingStopTimeouts(): iterable
    {
        yield 'parallel processing' => [TmuxPaneRole::PostAdditional, 1];
        yield 'sequential processing' => [TmuxPaneRole::Sequential, 1];
        yield 'immediate stop' => [TmuxPaneRole::PostAdditional, 0];
    }

    public function test_stop_cancels_owned_workers_without_finishing_or_starting_queued_jobs(): void
    {
        if (! function_exists('pcntl_signal') || ! function_exists('posix_kill')) {
            $this->markTestSkipped('POSIX signals are unavailable.');
        }
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        ConfigurationTestBuilder::updateRuntime(['tmux_running' => true]);
        $keeper = new TmuxSessionManager('unrelated');
        $this->assertNotNull($keeper->createSession());
        $session = new TmuxSessionManager('draining');
        $pane = $session->createSession();
        $this->assertNotNull($pane);
        $panes = new TmuxPaneManager('draining');
        $this->assertTrue($panes->setPaneRole($pane, TmuxPaneRole::PostAdditional));
        $marker = $this->temporaryFile();
        $script = <<<'PHP'
require $argv[1].'/vendor/autoload.php';
$app = new Illuminate\Foundation\Application($argv[1]);
$app->instance('log', new Psr\Log\NullLogger);
Illuminate\Support\Facades\Facade::setFacadeApplication($app);
$runner = new class extends App\Services\Runners\BaseRunner {
    public function batch(string $marker): void {
        $commands = [];
        foreach ([1, 2, 3] as $number) {
            $commands[] = [PHP_BINARY, '-r', 'file_put_contents($argv[1], "child=".getmypid()."\n", FILE_APPEND); sleep(30); file_put_contents($argv[1], "completed=".$argv[2]."\n", FILE_APPEND);', $marker, (string) $number];
        }
        $this->runParallelCommands($commands, 1, 60);
    }
};
file_put_contents($argv[2], "started\n");
try {
    $runner->batch($argv[2]);
} catch (RuntimeException $exception) {
    file_put_contents($argv[2], "cancelled\n", FILE_APPEND);
}
PHP;
        $runner = new TmuxTaskRunner('draining');
        $worker = implode(' ', array_map('escapeshellarg', [PHP_BINARY, '-r', $script, base_path(), $marker]));
        $batch = (new \ReflectionMethod($runner, 'batchCommand'))->invoke($runner, [$worker, 'printf "late worker\\n" >> '.escapeshellarg($marker)]);
        $this->assertTrue($panes->respawnPane($pane, ['bash', '-c', $runner->buildCommand($batch, ['sleep' => 30])]));
        $this->await(static fn (): bool => str_contains(file_get_contents($marker), 'child='));
        preg_match('/child=(\d+)/', file_get_contents($marker), $match);
        $childPid = (int) $match[1];

        $this->artisan('tmux:stop --session=draining --force')->assertExitCode(0);

        $output = file_get_contents($marker);
        $this->assertStringContainsString("cancelled\n", $output);
        $this->assertStringNotContainsString('completed=', $output);
        $this->assertStringNotContainsString('late worker', $output);
        $this->assertSame(1, substr_count($output, 'child='));
        $this->assertFalse(posix_kill($childPid, 0), 'The owned child process must be gone when stop returns.');
        $this->assertSame(0, (int) DB::table('processing_runtime_states')->value('tmux_running'));
        $this->assertSame(1, (int) DB::table('processing_runtime_states')->value('stop_requested'));
        $this->assertFalse($session->sessionExists());
        $this->assertTrue($keeper->sessionExists());
    }

    /** @param list<string> $arguments */
    private function tmux(array $arguments): void
    {
        $process = new Process(TmuxCommand::arguments($arguments));
        $process->mustRun();
    }

    /** @param list<string> $arguments */
    private function tmuxOutput(array $arguments): string
    {
        $process = new Process(TmuxCommand::arguments($arguments));
        $process->mustRun();

        return rtrim($process->getOutput(), "\n");
    }

    /**
     * The pane border text as tmux would draw it, without the colour directives.
     */
    private function paneBorder(string $pane): string
    {
        $rendered = $this->tmuxOutput(['display-message', '-p', '-t', $pane, '#{E:pane-border-format}']);

        return trim((string) preg_replace('/#\[[^\]]*\]/', '', $rendered));
    }

    private function temporaryFile(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'nntmux-test-');
        $this->assertNotFalse($file);
        $this->files[] = $file;

        return $file;
    }

    private function await(callable $condition): void
    {
        $deadline = microtime(true) + 5;
        do {
            if ($condition()) {
                return;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        $this->fail('Timed out waiting for isolated tmux worker.');
    }
}
