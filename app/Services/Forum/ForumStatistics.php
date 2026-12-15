<?php

declare(strict_types=1);

namespace App\Services\Forum;

use App\Models\Forum\Category;
use App\Models\Forum\Post;
use App\Models\Forum\Thread;

final class ForumStatistics
{
    // Caller owns the row locks. Rebuilds must not bump the unread timestamp.
    public function thread(Thread $thread, bool $activity = false): void
    {
        $posts = Post::query()->where('thread_id', $thread->id);
        if ($thread->category->post_approval_enabled) {
            $posts->where(fn ($q) => $q->where('sequence', 1)->orWhere('approved_at', '<=', now()));
        }
        $thread->forceFill([
            'first_post_id' => (clone $posts)->orderBy('sequence')->orderBy('id')->value('id'),
            'last_post_id' => (clone $posts)->orderByDesc('sequence')->orderByDesc('id')->value('id'),
            'reply_count' => max(0, $posts->count() - 1),
        ]);
        if ($activity) {
            $thread->updated_at = now();
            // Older markers remain useful history. Same-second reads would mask this reply.
            $thread->reads()->where('updated_at', '>=', $thread->updated_at)->delete();
        }
        Thread::withoutTimestamps(fn () => $thread->save());
    }

    public function category(Category $category): void
    {
        $threads = Thread::query()->where('category_id', $category->id);
        if ($category->thread_approval_enabled) {
            $threads->where('approved_at', '<=', now());
        }
        $summary = (clone $threads)->selectRaw('COUNT(*) AS total, SUM(reply_count + 1) AS posts')->toBase()->first();
        Category::withoutTimestamps(fn () => $category->forceFill([
            'thread_count' => $summary->total,
            'post_count' => $summary->posts ?? 0,
            'newest_thread_id' => (clone $threads)->latest('created_at')->orderByDesc('id')->value('id'),
            'latest_active_thread_id' => $threads->latest('updated_at')->orderByDesc('id')->value('id'),
        ])->save());
    }
}
