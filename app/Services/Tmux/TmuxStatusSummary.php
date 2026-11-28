<?php

declare(strict_types=1);

namespace App\Services\Tmux;

/**
 * The monitor's line in the tmux status bar: what is holding processing back, and the system load.
 *
 * Counts (releases, queue, collections, NNTP connections) are deliberately not
 * repeated here; the monitor pane shows them. The monitor publishes this text
 * as a session option each cycle, so the status bar forks no shell commands.
 * An empty summary hides the segment.
 */
final class TmuxStatusSummary
{
    private const string SEPARATOR = " \u{b7} ";

    /**
     * @param  array<string, mixed>  $runVar  Monitor statistics; anything missing (first cycle) is left out.
     */
    public static function fromStatistics(array $runVar, ?float $loadAverage = null): string
    {
        $parts = [];

        if ((int) ($runVar['settings']['is_running'] ?? 1) !== 1) {
            $parts[] = 'paused';
        }
        if ($runVar['killswitch']['pp'] ?? false) {
            $parts[] = 'post-processing limit reached';
        }
        if ($runVar['killswitch']['coll'] ?? false) {
            $parts[] = 'collection limit reached';
        }
        if ($loadAverage !== null) {
            $parts[] = 'load '.number_format($loadAverage, 2);
        }

        return implode(self::SEPARATOR, $parts);
    }
}
