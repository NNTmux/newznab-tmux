<?php

declare(strict_types=1);

namespace App\Services\Forum;

use App\Models\Forum\Category;
use App\Models\Forum\Post;
use App\Models\Forum\Thread;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class PostingService
{
    public function __construct(private ForumStatistics $stats) {}

    /** @param array{content:string,content_format:string} $message */
    public function start(User $user, int $categoryId, string $title, array $message): Thread
    {
        return DB::transaction(function () use ($user, $categoryId, $title, $message) {
            $category = Category::query()->lockForUpdate()->findOrFail($categoryId);
            Gate::forUser($user)->authorize('createThread', $category);
            $thread = Thread::create([
                'category_id' => $category->id, 'author_id' => $user->id, 'title' => $title,
                'approved_at' => $category->thread_approval_enabled && ! $user->can('moderate-forum') ? null : now(),
            ]);
            $thread->setRelation('category', $category);
            $thread->posts()->create($message + ['author_id' => $user->id, 'sequence' => 1, 'approved_at' => now()]);
            $this->stats->thread($thread);
            $this->stats->category($category);

            return $thread;
        }, 3);
    }

    /** @param array{content:string,content_format:string} $message */
    public function reply(User $user, Thread $target, ?int $parentId, array $message): Post
    {
        return DB::transaction(function () use ($user, $target, $parentId, $message) {
            $category = Category::query()->lockForUpdate()->findOrFail($target->category_id);
            $thread = Thread::query()->where('category_id', $category->id)->lockForUpdate()->findOrFail($target->id);
            $thread->setRelation('category', $category);
            Gate::forUser($user)->authorize('reply', $thread);
            if ($parentId) {
                $parent = $thread->posts()->findOrFail($parentId);
                $parent->setRelation('thread', $thread);
                Gate::forUser($user)->authorize('view', $parent);
            }
            $pending = $category->post_approval_enabled && ! $user->can('moderate-forum');
            $post = $thread->posts()->create($message + [
                'author_id' => $user->id, 'post_id' => $parentId,
                'sequence' => 1 + (int) $thread->posts()->withTrashed()->max('sequence'),
                'approved_at' => $pending ? null : now(),
            ]);
            if (! $pending) {
                $this->stats->thread($thread, true);
                $this->stats->category($category);
            }

            return $post->setRelation('thread', $thread);
        }, 3);
    }

    /** @param array{content:string,content_format:string} $message */
    public function edit(User $user, Thread $thread, int $id, array $message): Post
    {
        return DB::transaction(function () use ($user, $thread, $id, $message) {
            $category = Category::query()->lockForUpdate()->findOrFail($thread->category_id);
            $locked = Thread::query()->where('category_id', $category->id)->lockForUpdate()->findOrFail($thread->id);
            $locked->setRelation('category', $category);
            $post = $locked->posts()->lockForUpdate()->findOrFail($id);
            $post->setRelation('thread', $locked);
            Gate::forUser($user)->authorize('edit', $post);
            $post->fill($message);
            if (! $user->can('moderate-forum') && $post->isDirty()) {
                if ($post->sequence === 1 && $category->thread_approval_enabled) {
                    $locked->update(['approved_at' => null]);
                } elseif ($post->sequence !== 1 && $category->post_approval_enabled) {
                    $post->approved_at = null;
                }
            }
            $post->save();
            $this->stats->thread($locked);
            $this->stats->category($category);

            return $post;
        }, 3);
    }
}
