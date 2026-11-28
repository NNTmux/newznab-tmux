<?php

declare(strict_types=1);

namespace App\Support;

/**
 * A screenful of text that replaces the previous one in place.
 *
 * For dashboards that redraw themselves in a terminal (the tmux monitor pane,
 * the Redis monitor). The cursor goes home and every line is overwritten,
 * instead of clearing the screen first, so nothing flickers; and the frame
 * never scrolls, so no part of it ends up in the scrollback.
 */
final class TerminalFrame
{
    /**
     * @param  string  $buffer  Lines to draw, separated by PHP_EOL
     * @param  ?int  $height  Rows available; null draws every line, however tall the terminal is
     */
    public static function render(string $buffer, ?int $height = null): string
    {
        $lines = explode(PHP_EOL, rtrim($buffer, PHP_EOL));

        // A frame taller than the terminal would scroll its first lines away; keep the top and drop the bottom.
        $shorterThanTerminal = $height === null || count($lines) < $height;
        if (! $shorterThanTerminal) {
            $lines = array_slice($lines, 0, max(1, $height));
        }

        // Each line is erased before it is written. Erasing after it would take the
        // last character of a line exactly as wide as the terminal, where the cursor rests.
        $eraseLine = "\033[K";
        $body = $eraseLine.implode(PHP_EOL.$eraseLine, $lines);
        if ($shorterThanTerminal) {
            $body .= PHP_EOL."\033[J"; // erase what is left of a longer previous frame
        }

        return "\033[?2026h"   // begin synchronized update (tmux 3.7+ holds the redraw until it ends; older versions ignore it)
            ."\033[?7l"        // no auto-wrap: a line wider than the terminal is cut, not folded
            ."\033[H"          // cursor home
            .$body
            ."\033[3J"         // drop scrollback from a frame drawn before the terminal size was known
            ."\033[?7h"
            ."\033[?2026l";
    }
}
