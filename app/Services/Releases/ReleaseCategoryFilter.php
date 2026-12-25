<?php

declare(strict_types=1);

namespace App\Services\Releases;

use App\Services\Categorization\SecondaryCategories;

/** Predicates for the releases alias r. Correlated lookups preserve one row per release. */
final class ReleaseCategoryFilter
{
    /** @param array<array-key, mixed> $ids */
    public static function needsSecondary(array $ids): bool
    {
        foreach ([SecondaryCategories::MOVIES, SecondaryCategories::TV] as $group) {
            if (array_intersect($ids, $group) !== [] && array_diff($group, $ids) !== []) {
                return true;
            }
        }

        return false;
    }

    /** @param array<array-key, mixed> $ids */
    public static function sql(array $ids, bool $exclude = false): string
    {
        if ($ids === []) {
            return $exclude ? '1=1' : '1=0';
        }

        $values = implode(',', array_map('intval', $ids));
        $primary = 'r.categories_id '.($exclude ? 'NOT IN' : 'IN')." ({$values})";
        if (! self::needsSecondary($ids)) {
            return $primary;
        }

        $exists = "EXISTS (SELECT 1 FROM release_categories rc WHERE rc.releases_id = r.id AND rc.categories_id IN ({$values}))";

        return $exclude ? "({$primary} AND NOT {$exists})" : "({$primary} OR {$exists})";
    }
}
