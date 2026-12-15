<?php

declare(strict_types=1);

namespace App\Support\Forum;

use Aimeos\Nestedset\Collection;

final class CategoryTreeBuilder
{
    public function build(Collection $categories): Collection
    {
        $categories->linkNodes();
        foreach ($categories as $category) {
            $category->setRelation('parent', null);
        }

        return $categories->whereNull('parent_id')->values();
    }
}
