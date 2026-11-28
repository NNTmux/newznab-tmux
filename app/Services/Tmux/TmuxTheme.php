<?php

declare(strict_types=1);

namespace App\Services\Tmux;

/**
 * The look of the NNTmux session: status bar, window tabs and pane borders.
 *
 * Pure description; TmuxThemeApplier sends it to tmux scoped to one session, so
 * other sessions on a shared server keep their own look. The lists are complete
 * on purpose: an option left out would inherit whatever the server's global is.
 *
 * Glyphs are written as "\u{...}" escapes. Editors and tools have silently
 * stripped raw private-use characters from this code before.
 */
final readonly class TmuxTheme
{
    private const string SEPARATOR_RIGHT = "\u{e0b0}";

    private const string SEPARATOR_LEFT = "\u{e0b2}";

    private const string ICON_SESSION = "\u{f120}";

    private const string ICON_WINDOWS = "\u{f2d0}";

    private const string ICON_CLOCK = "\u{f017}";

    private const string ICON_CALENDAR = "\u{f073}";

    // Plain Unicode shapes, present in ordinary monospace fonts.
    private const string MARK_RUNNING = "\u{25cf}";

    private const string MARK_SLEEPING = "\u{25d0}";

    private const string MARK_IDLE = "\u{25cb}";

    private const string MARK_FAILED = "\u{2716}";

    private const string DOT = "\u{b7}";

    private const array DEFAULT_COLORS = [
        'base' => 'colour234',
        'surface' => 'colour236',
        'overlay' => 'colour238',
        'muted' => 'colour245',
        'subtext' => 'colour250',
        'text' => 'colour255',
        'accent' => 'colour75',
        'green' => 'colour114',
        'yellow' => 'colour221',
        'red' => 'colour210',
    ];

    /** @var array<string, string> */
    private array $colors;

    private string $borderLines;

    private int $historyLimit;

    private int $statusInterval;

    private bool $scrollbars;

    /**
     * @param  array{colors?: array<string, string>, border_lines?: string, history_limit?: int, status_interval?: int, scrollbars?: bool}  $config
     */
    public function __construct(array $config, private TmuxVersion $version, private bool $useNerdFonts)
    {
        $this->colors = array_merge(self::DEFAULT_COLORS, $config['colors'] ?? []);
        $this->borderLines = $config['border_lines'] ?? 'heavy';
        $this->historyLimit = (int) ($config['history_limit'] ?? 6000);
        $this->statusInterval = (int) ($config['status_interval'] ?? 5);
        $this->scrollbars = (bool) ($config['scrollbars'] ?? true);
    }

    /**
     * Options that belong to the session.
     *
     * @return array<string, string>
     */
    public function sessionOptions(): array
    {
        $accent = $this->colors['accent'];
        $base = $this->colors['base'];

        return [
            'status' => 'on',
            'status-position' => 'bottom',
            'status-justify' => 'left',
            'status-interval' => (string) $this->statusInterval,
            'status-style' => "bg={$base},fg={$this->colors['text']}",
            'status-left-length' => '50',
            'status-right-length' => '160',
            'status-left' => $this->statusLeft(),
            'status-right' => $this->statusRight(),
            // Since tmux 3.7 a message only covers the whole status line when its style has a fill.
            'message-style' => "bg={$accent},fg={$base},bold".($this->version->atLeast('3.7') ? ",fill={$accent}" : ''),
            'message-command-style' => "bg={$this->colors['surface']},fg={$this->colors['text']}",
            'prefix2' => 'C-a',
            'mouse' => 'on',
            'history-limit' => (string) $this->historyLimit,
            'visual-activity' => 'off',
        ];
    }

    /**
     * Options that belong to each window (and the panes inside it).
     *
     * @return array<string, string>
     */
    public function windowOptions(): array
    {
        $accent = $this->colors['accent'];
        $base = $this->colors['base'];
        $surface = $this->colors['surface'];
        $overlay = $this->colors['overlay'];

        $options = [
            'window-status-separator' => ' ',
            'window-status-style' => "bg={$surface},fg={$this->colors['subtext']}",
            'window-status-current-style' => "bg={$accent},fg={$base},bold",
            'window-status-activity-style' => "bg={$surface},fg={$this->colors['yellow']}",
            'window-status-bell-style' => "bg={$surface},fg={$this->colors['red']},bold",
            'window-status-format' => $this->inactiveWindowTab(),
            'window-status-current-format' => $this->windowTab($base, $accent, 'bold'),
            'mode-style' => "bg={$accent},fg={$base},bold",
            // Every pane prints constantly, so activity flags would light up every tab.
            'monitor-activity' => 'off',
            'aggressive-resize' => 'on',
            // Pane titles and window names are ours; programs such as htop must not rewrite them.
            'allow-rename' => 'off',
            'automatic-rename' => 'off',
            'allow-set-title' => 'off',
            'pane-border-status' => 'top',
            'pane-border-lines' => $this->borderLines,
            'pane-border-indicators' => 'colour',
            'pane-border-style' => "fg={$overlay}",
            'pane-active-border-style' => "fg={$accent}",
            'pane-border-format' => $this->paneBorderFormat(),
            'remain-on-exit-format' => $this->exitedPaneFormat(),
            'popup-style' => "bg={$base},fg={$this->colors['text']}",
            'popup-border-style' => "fg={$accent}",
            'popup-border-lines' => 'rounded',
            'menu-style' => "bg={$base},fg={$this->colors['text']}",
            'menu-selected-style' => "bg={$accent},fg={$base},bold",
            'menu-border-style' => "fg={$accent}",
            'menu-border-lines' => 'rounded',
        ];

        if ($this->scrollbars && $this->version->atLeast('3.6')) {
            // "auto-hide" overlays the pane (3.8); before that only "modal" avoids narrowing every pane.
            $options['pane-scrollbars'] = $this->version->atLeast('3.8') ? 'auto-hide' : 'modal';
            $options['pane-scrollbars-style'] = "fg={$this->colors['muted']},bg={$surface}";
        }

        return $options;
    }

    private function statusLeft(): string
    {
        $accent = $this->colors['accent'];
        $base = $this->colors['base'];
        $surface = $this->colors['surface'];

        return $this->style($base, $accent, 'bold').' '.$this->icon(self::ICON_SESSION).'#S '
            .$this->style($accent, $surface, 'nobold').$this->glyph(self::SEPARATOR_RIGHT)
            .$this->style($this->colors['text'], $surface).' '.$this->icon(self::ICON_WINDOWS).'#{session_windows} '
            .($this->useNerdFonts ? '' : 'windows ')
            .$this->style($surface, $base).$this->glyph(self::SEPARATOR_RIGHT).' ';
    }

    private function statusRight(): string
    {
        $accent = $this->colors['accent'];
        $base = $this->colors['base'];
        $surface = $this->colors['surface'];

        // The monitor publishes the summary each cycle (TmuxStatusSummary); nothing is forked from the status bar.
        $summary = '#{?'.TmuxPaneManager::SUMMARY_OPTION.','
            .$this->style($this->colors['subtext'], $base).' #{'.TmuxPaneManager::SUMMARY_OPTION.'} ,}';

        return $summary
            .$this->style($surface, $base).$this->glyph(self::SEPARATOR_LEFT)
            .$this->style($this->colors['subtext'], $surface).' '.$this->icon(self::ICON_CLOCK).'%H:%M '
            .$this->style($accent, $surface).$this->glyph(self::SEPARATOR_LEFT)
            .$this->style($base, $accent, 'bold').' '.$this->icon(self::ICON_CALENDAR).'%d %b ';
    }

    /**
     * A tab turns red while a worker in that window reports a failed run (TmuxTaskRunner sets the window option).
     */
    private function inactiveWindowTab(): string
    {
        return '#{?'.TmuxPaneManager::ALERT_OPTION.','
            .$this->windowTab($this->colors['base'], $this->colors['red'], 'bold').','
            .$this->windowTab($this->colors['subtext'], $this->colors['surface']).'}';
    }

    private function windowTab(string $foreground, string $background, string ...$attributes): string
    {
        $base = $this->colors['base'];

        return $this->style($base, $background).$this->glyph(self::SEPARATOR_RIGHT)
            .$this->style($foreground, $background, ...$attributes)
            .' #I #W#{?'.TmuxPaneManager::ALERT_OPTION.', '.self::MARK_FAILED.',} '
            .$this->style($background, $base, 'nobold').$this->glyph(self::SEPARATOR_RIGHT);
    }

    /**
     * Title plus a state badge. Workers report their state through pane user
     * options (TmuxTaskRunner::buildCommand); panes without one, such as the
     * monitor and the optional tools, only get a badge when they have exited.
     */
    private function paneBorderFormat(): string
    {
        $state = '#{'.TmuxPaneManager::STATE_OPTION.'}';
        $muted = $this->foreground($this->colors['muted'], 'nobold');
        $failed = $this->foreground($this->colors['red'], 'bold').' '.self::MARK_FAILED;

        $alive = "#{?#{==:{$state},running},".$this->foreground($this->colors['green'], 'nobold').' '.self::MARK_RUNNING.' running,'
            ."#{?#{==:{$state},sleeping},".$this->foreground($this->colors['yellow'], 'nobold').' '.self::MARK_SLEEPING.' sleeping,}}';
        $exited = "#{?#{==:{$state},idle},{$muted} ".self::MARK_IDLE.' idle: #{'.TmuxPaneManager::REASON_OPTION.'},'
            ."{$muted} ".self::MARK_IDLE.' stopped}';
        $failure = "#{?#{&&:#{pane_dead},#{pane_dead_signal}},{$failed} signal #{pane_dead_signal},"
            .'#{?'.TmuxPaneManager::EXIT_OPTION.",{$failed} exit #{".TmuxPaneManager::EXIT_OPTION.'},'
            ."#{?#{&&:#{pane_dead},#{pane_dead_status}},{$failed} exit #{pane_dead_status},}}}";

        return '#{?pane_active,'.$this->foreground($this->colors['accent'], 'bold').','.$this->foreground($this->colors['muted']).'}'
            ." #{pane_title}#{?pane_dead,{$exited},{$alive}}{$failure} #[default]";
    }

    /**
     * Replaces tmux's "Pane is dead (...)" line at the bottom of an exited pane.
     */
    private function exitedPaneFormat(): string
    {
        $time = '#{t/f/%H#:%M#:%S:pane_dead_time}';

        return $this->foreground($this->colors['muted'])
            .' #{?#{==:#{'.TmuxPaneManager::STATE_OPTION."},idle},idle since {$time},finished {$time}}"
            .'#{?pane_dead_status, '.self::DOT.' exit #{pane_dead_status},}'
            .'#{?pane_dead_signal, '.self::DOT.' signal #{pane_dead_signal},} ';
    }

    /**
     * One style directive per attribute: a comma inside `#[...]` would end the
     * branch of a surrounding `#{?...}` conditional.
     */
    private function style(string $foreground, string $background, string ...$attributes): string
    {
        return $this->foreground($foreground, ...$attributes)."#[bg={$background}]";
    }

    private function foreground(string $foreground, string ...$attributes): string
    {
        return "#[fg={$foreground}]".implode('', array_map(static fn (string $attribute): string => "#[{$attribute}]", $attributes));
    }

    private function glyph(string $glyph): string
    {
        return $this->useNerdFonts ? $glyph : '';
    }

    private function icon(string $glyph): string
    {
        return $this->useNerdFonts ? $glyph.' ' : '';
    }
}
