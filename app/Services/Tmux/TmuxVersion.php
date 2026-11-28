<?php

declare(strict_types=1);

namespace App\Services\Tmux;

/**
 * Version of a running tmux server, as reported by the `#{version}` format.
 *
 * Ask the server, not `tmux -V`: right after an upgrade the client binary is
 * newer than the server that is still running.
 */
final readonly class TmuxVersion
{
    /** Oldest tmux the processing engine supports (Debian 12 ships 3.3a). */
    public const string BASELINE = '3.3';

    private function __construct(private int $major, private int $minor) {}

    /**
     * Accepts `3.8`, `3.5a`, `next-3.9` and `master`; anything unreadable counts as the baseline.
     */
    public static function parse(string $reported): self
    {
        $reported = trim($reported);
        if ($reported === 'master') {
            return new self(PHP_INT_MAX, 0);
        }

        if (preg_match('/(\d+)\.(\d+)/', $reported, $matches) === 1) {
            return new self((int) $matches[1], (int) $matches[2]);
        }

        return self::parse(self::BASELINE);
    }

    public function atLeast(string $minimum): bool
    {
        $required = self::parse($minimum);

        return [$this->major, $this->minor] >= [$required->major, $required->minor];
    }
}
