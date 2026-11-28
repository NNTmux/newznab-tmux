<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Tmux\TmuxSessionManager;
use App\Services\Tmux\TmuxThemeApplier;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class TmuxThemeApplierTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['tmux.socket_name' => '', 'tmux.theme.enabled' => true]);
        Process::preventStrayProcesses();
    }

    public function test_options_are_scoped_to_the_session_and_each_of_its_windows(): void
    {
        $targets = [];
        Process::fake(function (PendingProcess $process) use (&$targets) {
            $command = $process->command;
            foreach (array_keys($command, 'set-option', true) as $index) {
                $this->assertSame(['-q', '-t'], array_slice($command, $index + 1, 2));
                $targets[$command[$index + 3]] = true;
            }

            return $this->tmuxAnswer($command);
        });

        $applier = new TmuxThemeApplier(new TmuxSessionManager('test-session'));

        $this->assertTrue($applier->apply(), (string) $applier->lastError());
        $this->assertSame(['$1', '@1', '@2'], array_keys($targets));
        Process::assertRan(fn (PendingProcess $process): bool => array_slice($process->command, 2, 4) === ['set-hook', '-t', '$1', 'client-attached']
            && end($process->command) === 'select-window -t @1 ; select-pane -t %1');
        Process::assertDidntRun(fn (PendingProcess $process): bool => in_array('-g', $process->command, true));
    }

    public function test_a_rejected_option_is_reported_without_losing_the_others(): void
    {
        $individuallySet = [];
        Process::fake(function (PendingProcess $process) use (&$individuallySet) {
            $command = $process->command;
            if (! in_array('set-option', $command, true)) {
                return $this->tmuxAnswer($command);
            }
            if (in_array(';', $command, true)) {
                return Process::result('', 'invalid value', 1);
            }
            $option = $command[6];
            $individuallySet[] = $option;

            return $option === 'pane-border-lines' ? Process::result('', 'unknown value: heavy', 1) : Process::result();
        });

        $applier = new TmuxThemeApplier(new TmuxSessionManager('test-session'));

        $this->assertFalse($applier->apply());
        $this->assertSame('pane-border-lines: unknown value: heavy', $applier->lastError());
        $this->assertContains('status-left', $individuallySet);
        $this->assertContains('pane-border-format', $individuallySet);
    }

    public function test_a_disabled_theme_leaves_the_session_alone(): void
    {
        config(['tmux.theme.enabled' => false]);
        Process::fake();

        $this->assertTrue((new TmuxThemeApplier(new TmuxSessionManager('test-session')))->apply());

        Process::assertNothingRan();
    }

    /**
     * @param  list<string>  $command
     */
    private function tmuxAnswer(array $command): mixed
    {
        return match (true) {
            in_array('#{session_id}', $command, true) => Process::result('$1'),
            in_array('#{version}', $command, true) => Process::result('3.8'),
            in_array('list-panes', $command, true) => Process::result("%1\tmonitor\t0\t\t10\t0\t@1\n%2\tbinaries\t1\t0\t11\t0\t@1\n%3\tpost_movies\t1\t0\t12\t0\t@2\n"),
            default => Process::result(),
        };
    }
}
