<?php

declare(strict_types=1);

namespace App\Services\Forum;

use App\Models\Forum\Category;
use App\Models\Forum\Post;
use App\Models\Forum\Thread;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class ModerationService
{
    public function __construct(private ForumStatistics $stats) {}

    /**
     * Lock categories, then threads, then posts in ID order. A stale selection
     * must fail as a unit, including when a thread moved while waiting.
     *
     * @param  list<int>  $ids
     */
    public function apply(User $user, string $kind, array $ids, string $action, ?int $destination = null, ?int $parent = null): void
    {
        $gate = Gate::forUser($user);
        if (count($ids) > 1 || ! in_array($action, ['delete', 'restore'], true)) {
            $gate->authorize('moderate-forum');
        }

        // Discover lock targets before starting the transaction. Under REPEATABLE READ,
        // a non-locking query before the locks would also freeze the statistics snapshot.
        $threadIds = $kind === 'thread' ? $ids : Post::withTrashed()->whereKey($ids)->distinct()->pluck('thread_id')->all();
        $categoryIds = Thread::withTrashed()->whereKey($threadIds)->pluck('category_id');
        if ($destination) {
            $categoryIds->push($destination);
        }
        DB::transaction(function () use ($threadIds, $categoryIds, $gate, $kind, $ids, $action, $destination, $parent) {
            $categories = Category::lockForChanges($categoryIds->values()->all());
            $threads = Thread::withTrashed()->whereKey($threadIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            abort_unless($threads->count() === count($threadIds), 404);
            foreach ($threads as $thread) {
                abort_unless(isset($categories[$thread->category_id]), 409);
                $thread->setRelation('category', $categories[$thread->category_id]);
            }
            if ($kind === 'post') {
                $posts = Post::withTrashed()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
                abort_unless($posts->count() === count($ids), 404);
                foreach ($posts as $post) {
                    $thread = $threads->get($post->thread_id);
                    abort_unless($thread && ! $thread->trashed() && (! $parent || $parent === $thread->id), 404);
                    $post->setRelation('thread', $thread);
                    if ($post->sequence === 1 || $post->id === $thread->first_post_id) {
                        throw ValidationException::withMessages(['ids' => __('Moderate the whole thread for its opening post.')]);
                    }
                    if (in_array($action, ['delete', 'restore'], true)) {
                        $gate->authorize($action, $post);
                    }
                    $this->change($post, $action, $thread->category->post_approval_enabled);
                }
                foreach ($threads as $thread) {
                    $this->stats->thread($thread, in_array($action, ['restore', 'approve'], true));
                }
            } else {
                foreach ($threads as $thread) {
                    if (in_array($action, ['delete', 'restore'], true)) {
                        $gate->authorize($action, $thread);
                    }
                    if ($action === 'move') {
                        $this->move($thread, $categories[$destination] ?? null);
                    } elseif (in_array($action, ['lock', 'unlock', 'pin', 'unpin'], true)) {
                        abort_if($thread->trashed(), 422);
                        $field = in_array($action, ['lock', 'unlock'], true) ? 'locked' : 'pinned';
                        Thread::withoutTimestamps(fn () => $thread->update([$field => in_array($action, ['lock', 'pin'], true)]));
                    } else {
                        $this->change($thread, $action, $thread->category->thread_approval_enabled);
                        if (in_array($action, ['restore', 'approve'], true)) {
                            $this->stats->thread($thread, true);
                        }
                    }
                }
            }
            foreach ($categories as $category) {
                $this->stats->category($category);
            }
        }, 3);
    }

    private function change(Thread|Post $item, string $action, bool $approval): void
    {
        if ($action === 'purge') {
            if (! $item->trashed()) {
                throw ValidationException::withMessages(['ids' => __('Move items to the trash before deleting them permanently.')]);
            }
            if ($item instanceof Thread) {
                $item->reads()->delete();
                $item->posts()->withTrashed()->forceDelete();
            } else {
                Post::withTrashed()->where('post_id', $item->id)->toBase()->update(['post_id' => null]);
            }
            $item->forceDelete();
        } elseif ($action === 'delete') {
            $item->delete();
        } elseif ($action === 'restore') {
            $item->restore();
        } else {
            if (! $approval || $item->trashed() || ! in_array($action, ['approve', 'unapprove'], true)) {
                throw ValidationException::withMessages(['ids' => __('Select active items from categories with approval enabled.')]);
            }
            $item->update(['approved_at' => $action === 'approve' ? now() : null]);
        }
    }

    private function move(Thread $thread, ?Category $target): void
    {
        if (! $target?->accepts_threads || $thread->trashed() || $thread->pending() ||
            ($thread->category->post_approval_enabled && $thread->posts()->withTrashed()->where('sequence', '>', 1)
                ->where(fn ($q) => $q->whereNull('approved_at')->orWhere('approved_at', '>', now()))->exists())) {
            throw ValidationException::withMessages(['destination' => __('Select a posting category and resolve pending items first.')]);
        }
        if ($target->post_approval_enabled && ! $thread->category->post_approval_enabled) {
            $thread->posts()->withTrashed()->whereNull('approved_at')->toBase()->update(['approved_at' => now()]);
        }
        $thread->update(['category_id' => $target->id, 'approved_at' => $thread->approved_at ?? now()]);
    }
}
