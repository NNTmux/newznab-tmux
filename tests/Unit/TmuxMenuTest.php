<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Tmux\TmuxMenu;
use PHPUnit\Framework\TestCase;

class TmuxMenuTest extends TestCase
{
    public function test_it_binds_the_key_to_a_menu_of_label_key_command_entries(): void
    {
        $command = TmuxMenu::bindCommand('N');

        $this->assertSame(['bind-key', '-N', 'NNTmux actions', 'N', 'display-menu', '-T', ' NNTmux ', '-x', 'C', '-y', 'C'], array_slice($command, 0, 11));
        $entries = array_slice($command, 11);
        $this->assertSame(['Jump to a pane', 'j'], array_slice($entries, 0, 2));
        $this->assertSame(['Zoom this pane', 'z', 'resize-pane -Z', ''], array_slice($entries, 3, 4));
        $this->assertSame(['Restart this pane', 'r'], array_slice($entries, 7, 2));
        $this->assertSame('l', $entries[11]);
        $this->assertCount(13, $entries);
    }

    public function test_pane_chooser_formats_are_left_for_the_chooser_to_evaluate_per_pane(): void
    {
        $chooser = TmuxMenu::bindCommand('N')[13];

        $this->assertStringContainsString("-f '##{@nntmux_role}'", $chooser);
        $this->assertSame(0, preg_match('/(?<!#)#\{/', $chooser), 'a single "#{" would be expanded once, for the pane the menu was opened from');
    }

    public function test_restarting_a_worker_hands_it_back_to_the_monitor_after_confirmation(): void
    {
        $restart = TmuxMenu::bindCommand('N')[20];

        $this->assertStringStartsWith('confirm-before', $restart);
        $this->assertStringContainsString("if-shell -F '#{@nntmux_state}' 'respawn-pane -k true' 'respawn-pane -k'", $restart);
    }

    public function test_log_entry_is_disabled_for_a_pane_without_a_log(): void
    {
        $command = TmuxMenu::bindCommand('N');

        $this->assertSame("#{?@nntmux_log,Open this pane's log,-Open this pane's log (logging is off)}", $command[21]);
        $this->assertStringContainsString('less -R +G -- "#{@nntmux_log}"', $command[23]);
    }
}
