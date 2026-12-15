<?php

declare(strict_types=1);

namespace App\Services\Forum;

use App\Models\Forum\Post;
use App\Models\Forum\Thread;
use App\Models\Forum\ThreadRead;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class DiscussionQuery
{
    /** @return Builder<Thread> */
    public function threads(User $user): Builder
    {
        $query = Thread::query()->with(['author.role', 'category']);
        if (! $user->can('moderate-forum')) {
            $query->where(fn ($q) => $q->published()->orWhere('author_id', $user->id));
        }

        return $query->withExists(['reads as has_read' => fn ($q) => $q->where('user_id', $user->id)
            ->whereColumn('forum_threads_read.updated_at', '>=', 'forum_threads.updated_at')]);
    }

    /** @return Builder<Thread> */
    public function recent(User $user, bool $unread = false): Builder
    {
        return $this->threads($user)->where('updated_at', '>=', now()->subDays(config('forum.recent_days')))
            ->when($unread, fn ($q) => $q->whereDoesntHave('reads', fn ($r) => $r->where('user_id', $user->id)
                ->whereColumn('forum_threads_read.updated_at', '>=', 'forum_threads.updated_at')))
            ->latest('updated_at')->orderByDesc('id');
    }

    /** @return array<int, int> */
    public function unreadCategories(User $user): array
    {
        return $this->recent($user, true)->reorder()->select('category_id')->distinct()
            ->pluck('category_id', 'category_id')->all();
    }

    /** @return Builder<Post> */
    public function posts(Thread $thread, User $user): Builder
    {
        $query = Post::withTrashed()->where('thread_id', $thread->id);
        if (! $user->can('moderate-forum')) {
            $query->where(fn ($q) => $q->published()->orWhere('author_id', $user->id));
        }

        return $query->orderBy('sequence')->orderBy('id');
    }

    public function markRead(Thread $thread, User $user): void
    {
        // This legacy table has no primary or unique key. Serialize writes on its thread.
        DB::transaction(function () use ($thread, $user) {
            $current = Thread::query()->lockForUpdate()->find($thread->id);
            if (! $current || $current->last_post_id !== $thread->last_post_id) {
                return;
            }
            $marker = $thread->reads()->where('user_id', $user->id);
            if (! $marker->exists()) {
                $thread->reads()->create(['user_id' => $user->id]);
            } else {
                $marker->update(['updated_at' => now()]);
            }
        }, 3);
    }

    public function markAllRead(User $user): void
    {
        $lastId = 0;
        do {
            $lastId = DB::transaction(function () use ($user, $lastId) {
                $ids = $this->recent($user, true)->withoutEagerLoads()->select('id')
                    ->where('id', '>', $lastId)->reorder('id')->limit(100)->lockForUpdate()->pluck('id');
                if ($ids->isEmpty()) {
                    return null;
                }

                $now = now();
                $markers = ThreadRead::where('user_id', $user->id)->whereIn('thread_id', $ids);
                $missing = $ids->diff($markers->pluck('thread_id'));
                $markers->update(['updated_at' => $now]);
                ThreadRead::insert($missing->map(fn ($id) => [
                    'user_id' => $user->id, 'thread_id' => $id, 'created_at' => $now, 'updated_at' => $now,
                ])->values()->all());

                return $ids->last();
            }, 3);
        } while ($lastId !== null);
    }
}
