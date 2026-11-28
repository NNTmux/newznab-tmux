<?php

declare(strict_types=1);

namespace App\Services\Tmux;

/**
 * The NNTmux action menu (prefix + key): jump to a pane, restart the current
 * one, read its log, zoom.
 *
 * Key bindings belong to the tmux server, not to a session, so on a server
 * shared with other sessions the key exists there too.
 *
 * tmux expands formats in menu labels and commands when the menu opens, for the
 * pane it was opened from. "##" survives that as "#", for formats that must be
 * evaluated later (the pane chooser evaluates its own per listed pane).
 */
final class TmuxMenu
{
    /**
     * @return list<string> tmux arguments for `bind-key`
     */
    public static function bindCommand(string $key): array
    {
        $state = '#{'.TmuxPaneManager::STATE_OPTION.'}';
        $log = TmuxPaneManager::LOG_OPTION;

        // Only panes NNTmux created carry a role; label them by title and state instead of the running command.
        $chooser = "choose-tree -Z -f '##{".TmuxPaneManager::ROLE_OPTION."}' -F '"
            .'##{?pane_format,##{pane_title}##{?'.TmuxPaneManager::STATE_OPTION.', (##{'.TmuxPaneManager::STATE_OPTION.'}),},'
            ."##{?window_format,##{window_name},##{session_name}}}'";

        // A worker is stopped and left to the monitor, which starts it again by its
        // own rules (and re-attaches logging). Anything else re-runs its own command.
        $restart = 'confirm-before -p "Restart this pane? (y/n)" '
            ."\"if-shell -F '{$state}' 'respawn-pane -k true' 'respawn-pane -k'\"";

        $openLog = "display-popup -E -w 90% -h 90% 'less -R +G -- \"#{{$log}}\"'";

        return [
            'bind-key', '-N', 'NNTmux actions', $key,
            'display-menu', '-T', ' NNTmux ', '-x', 'C', '-y', 'C',
            'Jump to a pane', 'j', $chooser,
            'Zoom this pane', 'z', 'resize-pane -Z',
            '', // separator: an empty label takes no key or command
            'Restart this pane', 'r', $restart,
            // A label starting with "-" is shown disabled.
            "#{?{$log},Open this pane's log,-Open this pane's log (logging is off)}", 'l', $openLog,
        ];
    }
}
