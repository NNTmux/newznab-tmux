<?php

declare(strict_types=1);

namespace App\Services\NameFixing;

final class DonorMatchSelector
{
    /**
     * @param  list<object>  $donors
     */
    public function select(array $donors, int $targetSize, int $tolerancePercent): ?object
    {
        if ($targetSize <= 0 || $donors === []) {
            return null;
        }

        $best = null;
        $bestRank = null;

        foreach ($donors as $donor) {
            $donorSize = (int) ($donor->relsize ?? $donor->size ?? 0);
            if ($donorSize <= 0) {
                continue;
            }

            $difference = abs($donorSize - $targetSize);
            $differencePercent = ($difference / $donorSize) * 100;

            if ($differencePercent > $tolerancePercent) {
                continue;
            }

            $rank = [$difference, (int) ($donor->releases_id ?? $donor->id ?? PHP_INT_MAX)];
            if ($bestRank === null || $rank < $bestRank) {
                $bestRank = $rank;
                $best = $donor;
            }
        }

        return $best;
    }
}
