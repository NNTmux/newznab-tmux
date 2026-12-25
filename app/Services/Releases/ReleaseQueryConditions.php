<?php

declare(strict_types=1);

namespace App\Services\Releases;

use App\Models\Category;
use App\Models\Release;
use App\Services\Api\V2\ApiReleaseFilters;
use Illuminate\Database\Eloquent\Builder;

/** Keep release predicates and positional bindings in the same order for pages and counts. */
final class ReleaseQueryConditions
{
    /** @var list<string> */
    private array $predicates = [];

    /** @var list<mixed> */
    public private(set) array $bindings = [];

    public function add(string $predicate, mixed ...$bindings): void
    {
        $this->predicates[] = $predicate;
        foreach ($bindings as $value) {
            $this->bindings[] = $value;
        }
    }

    /** @param Builder<Release> $matches */
    public function addMatches(Builder $matches): void
    {
        $subquery = $matches->toBase();
        $this->add('r.id IN ('.$subquery->toSql().')', ...$subquery->getBindings());
    }

    /**
     * @param  array<array-key, mixed>  $categories
     * @param  array<int, int>  $excluded
     */
    public function addCategories(array $categories, array $excluded, ?string $type = null): void
    {
        $category = preg_replace('/^(WHERE|AND)\s+/i', '', trim((string) Category::getCategorySearch($categories, $type)));
        if (! empty($category) && $category !== '1=1') {
            $this->add($category);
        }
        if ($excluded !== []) {
            $this->add('r.categories_id NOT IN ('.implode(',', array_map('intval', $excluded)).')');
        }
    }

    public function addBounds(int $maxAge, int $minSize, ?ApiReleaseFilters $filters = null, bool $indexFiltered = false): void
    {
        if (! $indexFiltered && $minSize > 0) {
            $this->add('r.size >= ?', $minSize);
        }
        if ($filters !== null) {
            [$predicate, $bindings] = $filters->sqlPredicate($maxAge);
            if ($predicate !== '') {
                $this->add($predicate, ...$bindings);
            }
        } elseif (! $indexFiltered && $maxAge > 0) {
            // Legacy callers use a strict cutoff relative to the database clock.
            $this->add('r.postdate > NOW() - INTERVAL ? DAY', $maxAge);
        }
    }

    public function predicate(): string
    {
        return implode(' AND ', $this->predicates);
    }

    public function where(): string
    {
        return 'WHERE '.$this->predicate();
    }
}
