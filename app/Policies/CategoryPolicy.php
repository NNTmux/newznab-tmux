<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Forum\Category;
use App\Models\User;

final class CategoryPolicy
{
    public function view(?User $user, Category $category): bool
    {
        // Private categories have always been accessible to all signed-in members.
        return $user !== null;
    }

    public function createThread(?User $user, Category $category): bool
    {
        return $this->view($user, $category) && $category->accepts_threads;
    }
}
