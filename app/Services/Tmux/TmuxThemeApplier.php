<?php

declare(strict_types=1);

namespace App\Services\Tmux;

use App\Enums\TmuxPaneRole;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Applies TmuxTheme to one session and its windows.
 *
 * Nothing here is global, so a tmux server shared with the user's own sessions
 * keeps their look. The look is cosmetic: a failure is reported, never thrown.
 */
final class TmuxThemeApplier
{
    private ?string $lastError = null;

    public function __construct(private readonly TmuxSessionManager $sessions) {}

    public function apply(): bool
    {
        $this->lastError = null;
        if (! config('tmux.theme.enabled', true)) {
            return true;
        }

        try {
            $session = $this->sessions->target();
            $theme = new TmuxTheme(
                (array) config('tmux.theme', []),
                $this->serverVersion($session),
                (bool) config('tmux.fonts.use_nerd_fonts', true),
            );

            $this->setOptions($session, $theme->sessionOptions());
            $panes = (new TmuxPaneManager($this->sessions->sessionName()))->paneSnapshot();
            foreach (array_unique(array_column($panes, 'window')) as $window) {
                $this->setOptions($window, $theme->windowOptions());
            }
            $this->returnToMonitorOnAttach($session, $panes);
            $this->bindMenu((string) config('tmux.theme.menu_key', 'N'));
        } catch (Throwable $exception) {
            $this->lastError = $exception->getMessage();
        }

        return $this->lastError === null;
    }

    public function lastError(): ?string
    {
        return $this->lastError;
    }

    private function serverVersion(string $session): TmuxVersion
    {
        $result = Process::timeout(5)->run(TmuxCommand::arguments(['display-message', '-p', '-t', $session, '#{version}']));

        return TmuxVersion::parse($result->successful() ? $result->output() : '');
    }

    /**
     * "-q" makes tmux skip options this server does not know. If the batch
     * still fails, the options are sent one by one so a single rejected value
     * does not cost the rest.
     *
     * @param  array<string, string>  $options
     */
    private function setOptions(string $target, array $options): void
    {
        $commands = [];
        foreach ($options as $name => $value) {
            $commands[] = ['set-option', '-q', '-t', $target, $name, $value];
        }
        if ($commands === [] || Process::timeout(10)->run(TmuxCommand::sequence(...$commands))->successful()) {
            return;
        }

        foreach ($commands as $command) {
            $result = Process::timeout(5)->run(TmuxCommand::sequence($command));
            if (! $result->successful()) {
                $this->lastError = trim("{$command[4]}: ".trim($result->errorOutput()));
            }
        }
    }

    /**
     * Bound here, not in config/tmux.conf: tmux only reads that file when NNTmux starts the server.
     */
    private function bindMenu(string $key): void
    {
        if ($key === '') {
            return;
        }
        $result = Process::timeout(5)->run(TmuxCommand::sequence(TmuxMenu::bindCommand($key)));
        if (! $result->successful()) {
            $this->lastError = 'action menu: '.trim($result->errorOutput());
        }
    }

    /**
     * @param  array<string, array{role: string, window: string}>  $panes
     */
    private function returnToMonitorOnAttach(string $session, array $panes): void
    {
        foreach ($panes as $pane => $state) {
            if ($state['role'] !== TmuxPaneRole::Monitor->value) {
                continue;
            }
            $result = Process::timeout(5)->run(TmuxCommand::arguments([
                'set-hook', '-t', $session, 'client-attached', "select-window -t {$state['window']} ; select-pane -t {$pane}",
            ]));
            if (! $result->successful()) {
                $this->lastError = 'client-attached hook: '.trim($result->errorOutput());
            }

            return;
        }
    }
}
