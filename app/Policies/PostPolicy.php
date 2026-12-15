<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Forum\Post;
use App\Models\User;

final class PostPolicy
{
    public function view(?User $user, Post $post): bool
    {
        return $user && $user->can('view', $post->thread)
            && ($this->ownsOrModerates($user, $post) || (! $post->trashed() && ! $post->pending()));
    }

    public function edit(?User $user, Post $post): bool
    {
        return $this->ownsOrModerates($user, $post) && ! $post->trashed() && ! $post->thread->trashed()
            && $user->can('view', $post->thread);
    }

    public function delete(?User $user, Post $post): bool
    {
        return $this->edit($user, $post) && $post->sequence !== 1 && $post->id !== $post->thread->first_post_id;
    }

    public function restore(?User $user, Post $post): bool
    {
        return $this->ownsOrModerates($user, $post) && $post->sequence !== 1 && $post->trashed() && $post->id !== $post->thread->first_post_id
            && ! $post->thread->trashed() && $user->can('view', $post->thread);
    }

    private function ownsOrModerates(?User $user, Post $post): bool
    {
        return $user && ($user->id === $post->author_id || $user->can('moderate-forum'));
    }
}
