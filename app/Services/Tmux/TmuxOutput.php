<?php

declare(strict_types=1);

namespace App\Services\Tmux;

use App\Facades\Yenc;
use App\Support\TerminalFrame;
use Illuminate\Support\Facades\Process;

/**
 * Tmux output functions for printing monitor data.
 *
 *
 * Class TmuxOutput
 */
class TmuxOutput extends Tmux
{
    /** Tables have a name column and two value columns, separated by one space. */
    private const int NAME_WIDTH = 16;

    private const int MAX_VALUE_WIDTH = 25;

    /** Below this a count such as "1,234,567(45%)" no longer fits its column. */
    private const int MIN_VALUE_WIDTH = 14;

    // 256-colour palette, matching the tmux theme defaults in config/tmux.php.
    private const int COLOUR_TITLE = 141;

    private const int COLOUR_TITLE_COMPRESSED = 221;

    private const int COLOUR_HEADING = 75;

    private const int COLOUR_LABEL = 75;

    private const int COLOUR_ROW = 114;

    private const int COLOUR_VALUE = 252;

    private const int COLOUR_RULE = 240;

    protected mixed $_colourMasks;

    private int $valueWidth = self::MAX_VALUE_WIDTH;

    private mixed $runVar;

    private mixed $tmpMasks;

    private ?string $gitVersion = null;

    private ?string $gitBranch = null;

    /**
     * TmuxOutput constructor.
     *
     * @throws \Exception
     */
    public function __construct()
    {
        parent::__construct();

        $this->_setColourMasks();
    }

    /**
     * @param  ?int  $paneWidth  Columns of the pane the frame is drawn in; null draws the tables at full width.
     * @param  ?int  $paneHeight  Rows of that pane; null draws every line, however tall the pane is.
     */
    public function updateMonitorPane(mixed &$runVar, ?int $paneWidth = null, ?int $paneHeight = null): void
    {
        $this->runVar = $runVar;
        $this->fitTablesTo($paneWidth);
        $this->tmpMasks = $this->_getFormatMasks(config('nntmux_nntp.compressed_headers'));

        $buffer = $this->_getHeader();

        if ($runVar['settings']['monitor'] > 0) {
            $buffer .= $this->_getMonitor();
        }

        if ((int) ($runVar['settings']['show_query'] ?? 0) === 1) {
            $buffer .= $this->_getQueries();
        }

        echo TerminalFrame::render($buffer, $paneHeight);
    }

    /**
     * Narrow the two value columns so a table fits the pane. The frame is drawn
     * without auto-wrap, so a table wider than the pane would silently lose its
     * right-hand column (the monitor pane is under 68 columns on a terminal
     * narrower than about 165).
     */
    private function fitTablesTo(?int $paneWidth): void
    {
        $valueWidth = $paneWidth === null
            ? self::MAX_VALUE_WIDTH
            : max(self::MIN_VALUE_WIDTH, min(self::MAX_VALUE_WIDTH, intdiv($paneWidth - self::NAME_WIDTH - 2, 2)));

        if ($valueWidth !== $this->valueWidth) {
            $this->valueWidth = $valueWidth;
            $this->_setColourMasks();
        }
    }

    protected function _getBackfill(): string
    {
        $buffer = sprintf($this->tmpMasks[3], 'Groups', 'Active', 'Backfill');
        $buffer .= $this->_getSeparator();

        if ($this->runVar['settings']['backfilldays'] === '1') {
            $buffer .= sprintf(
                $this->tmpMasks[4],
                'Activated',
                sprintf(
                    '%d(%d)',
                    $this->runVar['counts']['now']['active_groups'],
                    $this->runVar['counts']['now']['all_groups']
                ),
                sprintf(
                    '%d(%d)',
                    $this->runVar['counts']['now']['backfill_groups_days'],
                    $this->runVar['counts']['now']['all_groups']
                )
            );
        } else {
            $buffer .= sprintf(
                $this->tmpMasks[4],
                'Activated',
                sprintf(
                    '%d(%d)',
                    $this->runVar['counts']['now']['active_groups'],
                    $this->runVar['counts']['now']['all_groups']
                ),
                sprintf(
                    '%d(%d)',
                    $this->runVar['counts']['now']['backfill_groups_date'],
                    $this->runVar['counts']['now']['all_groups']
                )
            );
        }

        return $buffer;
    }

    /**
     * @return array<int, mixed>
     */
    protected function _getFormatMasks(mixed $compressed): array
    {
        $index = ($compressed === true ? '2.1' : '2.0');

        return [
            1 => &$this->_colourMasks[1],
            2 => &$this->_colourMasks[$index],
            3 => &$this->_colourMasks[3],
            4 => &$this->_colourMasks[4],
        ];
    }

    protected function _getHeader(): string
    {
        $buffer = '';
        $state = ((int) $this->runVar['settings']['is_running'] === 1) ? 'Running' : 'Disabled';
        $this->gitVersion ??= trim(Process::run('git describe --tags')->output());
        $this->gitBranch ??= trim(Process::run('git branch --show-current')->output());

        $version = $this->gitVersion;
        $branch = $this->gitBranch;

        $buffer .= sprintf(
            $this->tmpMasks[2],
            "Monitor $state $version [".$branch.'] :',
            $this->relativeTime($this->runVar['timers']['timer1'])
        );

        $buffer .= sprintf(
            $this->tmpMasks[1],
            'USP Connections:',
            sprintf(
                '%d active (%d total) - %s:%d',
                $this->runVar['conncounts']['primary']['active'],
                $this->runVar['conncounts']['primary']['total'],
                $this->runVar['connections']['host'],
                $this->runVar['connections']['port']
            )
        );

        if ($this->runVar['constants']['alternate_nntp'] === '1') {
            $buffer .= sprintf(
                $this->tmpMasks[1],
                'USP Alternate:',
                sprintf(
                    '%d active (%d total) - %s:%s',
                    $this->runVar['conncounts']['alternate']['active'] ?? 0,
                    $this->runVar['conncounts']['alternate']['total'] ?? 0,
                    $this->runVar['connections']['host_a'] ?: 'N/A',
                    $this->runVar['connections']['port_a'] ?: 'N/A'
                )
            );
        }

        $buffer .= sprintf(
            $this->tmpMasks[1],
            'Newest Release:',
            $this->runVar['timers']['newOld']['newestrelname']
        );
        $buffer .= sprintf(
            $this->tmpMasks[1],
            'Release Added:',
            sprintf(
                '%s',
                (isset($this->runVar['timers']['newOld']['newestrelease'])
                    ? $this->relativeTime($this->runVar['timers']['newOld']['newestrelease'])
                    : 0)
            )
        );
        $buffer .= sprintf(
            $this->tmpMasks[1],
            'Predb Updated:',
            sprintf(
                '%s',
                (isset($this->runVar['timers']['newOld']['newestpre'])
                    ? $this->relativeTime($this->runVar['timers']['newOld']['newestpre'])
                    : 0)
            )
        );
        $buffer .= sprintf(
            $this->tmpMasks[1],
            sprintf(
                'Collection Age[%d]:',
                $this->runVar['constants']['delaytime']
            ),
            sprintf(
                '%s',
                (isset($this->runVar['timers']['newOld']['oldestcollection'])
                    ? $this->relativeTime($this->runVar['timers']['newOld']['oldestcollection'])
                    : 0)
            )
        );
        // One line each, not a three-column table: these fit a pane of any width.
        foreach (['Collections:' => 'collections_table', 'Binaries:' => 'binaries_table', 'Parts:' => 'parts_table', 'Parts in Repair:' => 'missed_parts_table'] as $label => $count) {
            $buffer .= sprintf(
                $this->tmpMasks[1],
                $label,
                number_format((int) ($this->runVar['counts']['now'][$count] ?? 0))
            );
        }

        if (((int) $this->runVar['settings']['post'] === 1 || (int) $this->runVar['settings']['post'] === 3) && (int) $this->runVar['constants']['sequential'] !== 2) {
            $buffer .= sprintf(
                $this->tmpMasks[1],
                'Postprocess:',
                'stale for '.$this->relativeTime($this->runVar['timers']['timer3'])
            );
        }

        $buffer .= sprintf(
            $this->tmpMasks[1],
            'yEnc Decoder:',
            Yenc::decoderName()
        );

        return $buffer.PHP_EOL;
    }

    protected function _getMonitor(): string
    {
        $buffer = $this->_getPaths();

        $buffer .= sprintf($this->tmpMasks[3], 'PP Lists', 'Unmatched', 'Matched');
        $buffer .= $this->_getSeparator();

        $buffer .= sprintf(
            $this->tmpMasks[4],
            'Nfo',
            sprintf(
                '%s(%s)',
                number_format((int) ($this->runVar['counts']['now']['processnfo'] ?? 0)),
                $this->runVar['counts']['diff']['processnfo']
            ),
            sprintf(
                '%s(%d%%)',
                number_format((int) ($this->runVar['counts']['now']['nfo'] ?? 0)),
                $this->runVar['counts']['percent']['nfo']
            )
        );
        $buffer .= sprintf(
            $this->tmpMasks[4],
            'PreDB',
            sprintf(
                '%s(%s)',
                number_format((int) ($this->runVar['counts']['now']['predb'] ?? 0) -
                    (int) ($this->runVar['counts']['now']['distinct_predb_matched'] ?? 0)),
                $this->runVar['counts']['diff']['distinct_predb_matched']
            ),
            sprintf(
                '%s(%d%%)',
                number_format((int) ($this->runVar['counts']['now']['predb_matched'] ?? 0)),
                $this->runVar['counts']['percent']['predb_matched']
            )
        );
        $buffer .= sprintf(
            $this->tmpMasks[4],
            'Renames',
            sprintf(
                '%s(%s)',
                number_format((int) ($this->runVar['counts']['now']['processrenames'] ?? 0)),
                $this->runVar['counts']['diff']['processrenames']
            ),
            sprintf(
                '%s(%d%%)',
                number_format((int) ($this->runVar['counts']['now']['renamed'] ?? 0)),
                $this->runVar['counts']['percent']['renamed']
            )
        );

        $buffer .= PHP_EOL;
        $buffer .= sprintf($this->tmpMasks[3], 'Category', 'In Process', 'In Database');
        $buffer .= $this->_getSeparator();

        $buffer .= sprintf(
            $this->tmpMasks[4],
            'Audio',
            sprintf(
                '%s(%s)',
                number_format((int) ($this->runVar['counts']['now']['processmusic'] ?? 0)),
                $this->runVar['counts']['diff']['processmusic']
            ),
            sprintf(
                '%s(%d%%)',
                number_format((int) ($this->runVar['counts']['now']['audio'] ?? 0)),
                $this->runVar['counts']['percent']['audio']
            )
        );
        $buffer .= sprintf(
            $this->tmpMasks[4],
            'Books',
            sprintf(
                '%s(%s)',
                number_format((int) ($this->runVar['counts']['now']['processbooks'] ?? 0)),
                $this->runVar['counts']['diff']['processbooks']
            ),
            sprintf(
                '%s(%d%%)',
                number_format((int) ($this->runVar['counts']['now']['books'] ?? 0)),
                $this->runVar['counts']['percent']['books']
            )
        );
        $buffer .= sprintf(
            $this->tmpMasks[4],
            'Console',
            sprintf(
                '%s(%s)',
                number_format((int) ($this->runVar['counts']['now']['processconsole'] ?? 0)),
                $this->runVar['counts']['diff']['processconsole']
            ),
            sprintf(
                '%s(%d%%)',
                number_format((int) ($this->runVar['counts']['now']['console'] ?? 0)),
                $this->runVar['counts']['percent']['console']
            )
        );
        $buffer .= sprintf(
            $this->tmpMasks[4],
            'Misc',
            sprintf(
                '%s(%s)',
                number_format((int) ($this->runVar['counts']['now']['work'] ?? 0)),
                $this->runVar['counts']['diff']['work']
            ),
            sprintf(
                '%s(%d%%)',
                number_format((int) ($this->runVar['counts']['now']['misc'] ?? 0)),
                $this->runVar['counts']['percent']['misc']
            )
        );
        $buffer .= sprintf(
            $this->tmpMasks[4],
            'Movie',
            sprintf(
                '%s(%s)',
                number_format((int) ($this->runVar['counts']['now']['processmovies'] ?? 0)),
                $this->runVar['counts']['diff']['processmovies']
            ),
            sprintf(
                '%s(%d%%)',
                number_format((int) ($this->runVar['counts']['now']['movies'] ?? 0)),
                $this->runVar['counts']['percent']['movies']
            )
        );
        $buffer .= sprintf(
            $this->tmpMasks[4],
            'PC',
            sprintf(
                '%s(%s)',
                number_format((int) ($this->runVar['counts']['now']['processgames'] ?? 0)),
                $this->runVar['counts']['diff']['processgames']
            ),
            sprintf(
                '%s(%d%%)',
                number_format((int) ($this->runVar['counts']['now']['pc'] ?? 0)),
                $this->runVar['counts']['percent']['pc']
            )
        );
        $buffer .= sprintf(
            $this->tmpMasks[4],
            'TV',
            sprintf(
                '%s(%s)',
                number_format((int) ($this->runVar['counts']['now']['processtv'] ?? 0)),
                $this->runVar['counts']['diff']['processtv']
            ),
            sprintf(
                '%s(%d%%)',
                number_format((int) ($this->runVar['counts']['now']['tv'] ?? 0)),
                $this->runVar['counts']['percent']['tv']
            )
        );
        $buffer .= sprintf(
            $this->tmpMasks[4],
            'XXX',
            sprintf(
                '%s(%s)',
                '0',
                '0'
            ),
            sprintf(
                '%s(%d%%)',
                number_format((int) ($this->runVar['counts']['now']['xxx'] ?? 0)),
                $this->runVar['counts']['percent']['xxx'] ?? 0
            )
        );
        $buffer .= $this->_getSeparator();

        $buffer .= sprintf(
            $this->tmpMasks[4],
            'Total',
            sprintf(
                '%s(%s)',
                number_format((int) ($this->runVar['counts']['now']['total_work'] ?? 0)),
                $this->runVar['counts']['diff']['total_work']
            ),
            sprintf(
                '%s(%s)',
                number_format((int) ($this->runVar['counts']['now']['releases'] ?? 0)),
                $this->runVar['counts']['diff']['releases']
            )
        );
        $buffer .= PHP_EOL;

        $buffer .= $this->_getBackfill();

        return $buffer;
    }

    protected function _getPaths(): string
    {
        $paths = array_values(array_unique(array_filter([
            $this->runVar['settings']['monitor_path'] ?? null,
            $this->runVar['settings']['monitor_path_a'] ?? null,
            $this->runVar['settings']['monitor_path_b'] ?? null,
        ], static fn (mixed $path): bool => is_string($path) && $path !== '' && file_exists($path))));

        // The header above already ends with a blank line.
        if ($paths === []) {
            return '';
        }

        $buffer = sprintf($this->tmpMasks[3], 'File System', 'Used', 'Free');
        $buffer .= $this->_getSeparator();

        foreach ($paths as $path) {
            $total = disk_total_space($path);
            $free = disk_free_space($path);
            if ($total === false || $free === false) {
                continue;
            }

            $name = basename($path) ?: '/';
            $buffer .= sprintf(
                $this->tmpMasks[4],
                $name,
                $this->decodeSize($total - $free),
                $this->decodeSize($free),
            );
        }

        return $buffer.PHP_EOL;
    }

    protected function _getQueries(): string
    {
        $buffer = PHP_EOL;
        $buffer .= sprintf($this->tmpMasks[3], 'Query Block', 'Time', 'Cumulative');
        $buffer .= $this->_getSeparator();
        $buffer .= sprintf(
            $this->tmpMasks[4],
            'Combined',
            sprintf(
                '%.3f %.3f %.3f %.3f %.3f %.3f %.3f',
                $this->runVar['timers']['query']['tmux_time'],
                $this->runVar['timers']['query']['split_time'],
                $this->runVar['timers']['query']['init_time'],
                $this->runVar['timers']['query']['proc1_time'],
                $this->runVar['timers']['query']['proc2_time'],
                $this->runVar['timers']['query']['proc3_time'],
                $this->runVar['timers']['query']['tpg_time']
            ),
            sprintf(
                '%.3f %.3f %.3f %.3f %.3f %.3f %.3f',
                $this->runVar['timers']['query']['tmux_time'],
                $this->runVar['timers']['query']['split1_time'],
                $this->runVar['timers']['query']['init1_time'],
                $this->runVar['timers']['query']['proc11_time'],
                $this->runVar['timers']['query']['proc21_time'],
                $this->runVar['timers']['query']['proc31_time'],
                $this->runVar['timers']['query']['tpg1_time']
            )
        );

        $info = $this->pdo->getAttribute(\PDO::ATTR_SERVER_INFO);
        $pieces = [];
        foreach ([
            ['Threads', '/.*\bThreads: (\d+)\b.*/'],
            ['Opens', '/.*\bOpens[^:]*?: (\d+)\b.*/'],
            ['Tables', '/.* tables: (\d+)\b.*/'],
            ['Slow', '/.*\bSlow[^:]*?: (\d+)\b.*/'],
            ['QPS', '/.*\bQueries[^:]*?: (\d+)\b.*/'],
        ] as $v) {
            $pieces[] = cli()->ansiString($v[0].' = ', 'green').
                cli()->ansiString(preg_replace($v[1], '$1', $info), 'yellow');
        }
        $buffer .= PHP_EOL.implode(', ', $pieces).PHP_EOL;

        return $buffer;
    }

    /**
     * Rule under a table heading, as wide as the three table columns.
     *
     * Built outside the sprintf masks: their precision counts bytes and would cut a box-drawing character in half.
     */
    protected function _getSeparator(): string
    {
        return $this->tint(str_repeat("\u{2500}", self::NAME_WIDTH + 2 * ($this->valueWidth + 1)), self::COLOUR_RULE).PHP_EOL;
    }

    /**
     * Masks: 1 header line, 2.0/2.1 title (mauve without, yellow with compressed
     * headers), 3 table heading, 4 table row. The table columns follow the pane
     * width (fitTablesTo()).
     */
    protected function _setColourMasks(): void
    {
        $name = '%-'.self::NAME_WIDTH.'.'.self::NAME_WIDTH.'s';
        // No precision: a value longer than its column pushes the row out instead of losing digits.
        $values = "%{$this->valueWidth}s %{$this->valueWidth}s";

        $this->_colourMasks[1] = $this->tint('%-18s', self::COLOUR_LABEL).' '.$this->tint('%-60.60s', self::COLOUR_VALUE).PHP_EOL;
        $this->_colourMasks['2.0'] = $this->tint('%-20s', self::COLOUR_TITLE, bold: true).' '.$this->tint('%-33.33s', self::COLOUR_VALUE).PHP_EOL;
        $this->_colourMasks['2.1'] = $this->tint('%-20s', self::COLOUR_TITLE_COMPRESSED, bold: true).' '.$this->tint('%-33.33s', self::COLOUR_VALUE).PHP_EOL;
        $this->_colourMasks[3] = $this->tint("{$name} {$values}", self::COLOUR_HEADING, bold: true).PHP_EOL;
        $this->_colourMasks[4] = $this->tint($name, self::COLOUR_ROW).' '.$this->tint($values, self::COLOUR_VALUE).PHP_EOL;
    }

    /**
     * Colour text with one of the 256 terminal colours (the 8 basic ones of cli()->ansiString() are not enough here).
     */
    private function tint(string $text, int $colour, bool $bold = false): string
    {
        return "\033[".($bold ? '1;' : '')."38;5;{$colour}m{$text}\033[0m";
    }
}
