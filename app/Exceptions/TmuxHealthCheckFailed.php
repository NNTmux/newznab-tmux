<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Reported by `tmux:health-check` for every failing outcome. The outcome is
 * part of the message so the error tracker keeps one issue per cause.
 */
final class TmuxHealthCheckFailed extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public readonly string $outcome,
        public readonly string $session,
        private readonly array $details = [],
    ) {
        parent::__construct("Tmux health check failed: {$outcome}");
    }

    /**
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return ['outcome' => $this->outcome, 'session' => $this->session, ...$this->details];
    }
}
