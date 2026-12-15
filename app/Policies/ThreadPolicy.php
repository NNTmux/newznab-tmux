<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Forum\Thread;
use App\Models\User;

final class ThreadPolicy
{
    public function view(?User $user, Thread $thread): bool
    {
        return $user && ($this->ownsOrModerates($user, $thread) || (! $thread->trashed() && ! $thread->pending()));
    }

    public function reply(?User $user, Thread $thread): bool
    {
        return $user && ! $thread->trashed() && $this->view($user, $thread)
            && (! $thread->locked || $user->can('moderate-forum'));
    }

    public function rename(?User $user, Thread $thread): bool
    {
        return ! $thread->trashed() && $this->ownsOrModerates($user, $thread);
    }

    public function delete(?User $user, Thread $thread): bool
    {
        return $this->rename($user, $thread);
    }

    public function restore(?User $user, Thread $thread): bool
    {
        return $thread->trashed() && $this->ownsOrModerates($user, $thread);
    }

    private function ownsOrModerates(?User $user, Thread $thread): bool
    {
        return $user && ($user->id === $thread->author_id || $user->can('moderate-forum'));
    }
}
