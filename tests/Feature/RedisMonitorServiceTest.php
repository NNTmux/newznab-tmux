<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\RedisMonitorService;
use Tests\TestCase;

class RedisMonitorServiceTest extends TestCase
{
    /** Rows of a tmux window nobody is looking at: the 80x24 default, less the pane border. */
    private const int UNVIEWED_PANE_HEIGHT = 23;

    public function test_a_dashboard_taller_than_its_terminal_is_cut_to_fit_so_nothing_scrolls_into_the_scrollback(): void
    {
        $monitor = $this->monitorIn(['width' => 80, 'height' => self::UNVIEWED_PANE_HEIGHT]);

        $frame = $monitor->render(['redis_version' => '8.12.0']);

        $this->assertSame(self::UNVIEWED_PANE_HEIGHT - 1, substr_count($frame, "\n"), 'a newline on the last row would scroll the first line away');
        $this->assertStringContainsString('REDIS MONITOR v8.12.0', $frame);
        $this->assertStringNotContainsString('Persistence', $frame);
        $this->assertStringStartsWith("\033[?2026h\033[?7l\033[H\033[K", $frame);
        $this->assertStringEndsWith("\033[3J\033[?7h\033[?2026l", $frame);
    }

    public function test_the_dashboard_is_refitted_when_the_terminal_grows_between_two_draws(): void
    {
        $monitor = $this->monitorIn(['width' => 80, 'height' => self::UNVIEWED_PANE_HEIGHT]);
        $small = $this->lines($monitor->render([]));

        $monitor->size = ['width' => 190, 'height' => 60];
        $large = $this->lines($monitor->render([]));

        $this->assertSame(80, mb_strlen($small[0]));
        $this->assertSame(102, mb_strlen($large[0]), 'the box is capped at 100 columns plus its borders');
        $this->assertCount(self::UNVIEWED_PANE_HEIGHT, $small);
        $this->assertStringContainsString('Press Ctrl+C to exit', (string) end($large));
    }

    public function test_an_unreachable_redis_is_reported_in_a_frame_that_erases_the_previous_dashboard(): void
    {
        $monitor = $this->monitorIn(['width' => 120, 'height' => 40]);

        $frame = $monitor->render(null);

        $this->assertStringContainsString('CONNECTION FAILED', $frame);
        $this->assertStringContainsString('Cannot connect to Redis', $frame);
        $this->assertStringEndsWith("\n\033[J\033[3J\033[?7h\033[?2026l", $frame);
    }

    public function test_without_a_terminal_the_whole_dashboard_is_drawn_at_the_default_width(): void
    {
        $lines = $this->lines($this->monitorIn(null)->render([]));

        $this->assertSame(80, mb_strlen($lines[0]));
        $this->assertStringContainsString('Press Ctrl+C to exit', (string) end($lines));
    }

    /**
     * A monitor that believes it is drawing in a terminal of the given size.
     *
     * @param  array{width: int, height: int}|null  $size
     */
    private function monitorIn(?array $size): RedisMonitorService
    {
        $monitor = new class extends RedisMonitorService
        {
            /** @var array{width: int, height: int}|null */
            public ?array $size = null;

            protected function terminalSize(): ?array
            {
                return $this->size;
            }
        };
        $monitor->size = $size;

        return $monitor;
    }

    /**
     * The visible lines of a frame, without colours and cursor movement.
     *
     * @return list<string>
     */
    private function lines(string $frame): array
    {
        $plain = (string) preg_replace('/\033\[[0-9;?]*[A-Za-z]/', '', $frame);

        return explode("\n", rtrim($plain, "\n"));
    }
}
