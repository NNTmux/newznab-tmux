<?php

declare(strict_types=1);

namespace App\Services\Search\Support;

use Throwable;

/**
 * Counts search-engine query failures within the current request or job.
 *
 * Drivers swallow query errors and return empty results so pages keep
 * rendering; this lets callers that cache results (the API row cache) tell a
 * genuine empty result from a failed query. Bound as a scoped singleton.
 */
final class SearchFailureTracker
{
    private int $failures = 0;

    private ?Throwable $lastCause = null;

    public function record(?Throwable $cause = null): void
    {
        $this->failures++;
        $this->lastCause = $cause ?? $this->lastCause;
    }

    public function count(): int
    {
        return $this->failures;
    }

    /**
     * The engine's own error for the most recent failure that had one.
     */
    public function lastCause(): ?Throwable
    {
        return $this->lastCause;
    }
}
