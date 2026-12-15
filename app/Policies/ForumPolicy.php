<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;

final class ForumPolicy
{
    public function moderate(?User $user): bool
    {
        return $user?->hasRole('Admin') ?? false;
    }
}
