<?php

declare(strict_types=1);

namespace App\Services\Forum;

use App\Models\Forum\Category;
use App\Models\Forum\Post;
use App\Models\Forum\Thread;
use App\Models\Forum\ThreadRead;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CategoryService
{
    /** @param array<string,mixed> $data */
    public function save(?int $id, array $data): void
    {
        DB::transaction(function () use ($id, $data) {
            $nodes = Category::lockForChanges();
            $category = $id ? ($nodes[$id] ?? abort(404)) : new Category;
            $parent = isset($data['parent_id']) ? ($nodes[$data['parent_id']] ?? abort(404)) : null;
            if ($parent && $id && ($parent->is($category) || $parent->isDescendantOf($category))) {
                throw ValidationException::withMessages(['parent_id' => __('Choose a parent outside this branch.')]);
            }

            unset($data['parent_id']);
            $category->fill($data);
            if ($id && $category->isDirty(['thread_approval_enabled', 'post_approval_enabled'])) {
                $this->changeApproval($category);
            }
            if ($parent && $parent->id !== $category->parent_id) {
                $category->appendToNode($parent);
            } elseif (! $parent && $category->parent_id !== null) {
                $category->makeRoot();
            }
            $category->save();
        }, 3);
    }

    private function changeApproval(Category $category): void
    {
        $threads = Thread::withTrashed()->where('category_id', $category->id);
        $posts = Post::withTrashed()->whereIn('thread_id', (clone $threads)->select('id'))->where('sequence', '>', 1);
        foreach (['thread_approval_enabled' => $threads, 'post_approval_enabled' => $posts] as $flag => $query) {
            if (! $category->isDirty($flag)) {
                continue;
            }
            $query->where(fn ($q) => $q->whereNull('approved_at')->orWhere('approved_at', '>', now()));
            if ($category->$flag) {
                // Before approval was enabled, a null timestamp was public.
                $query->toBase()->update(['approved_at' => now()]);
            } elseif ($query->exists()) {
                throw ValidationException::withMessages([$flag => __('Resolve pending items before disabling approval.')]);
            }
        }
    }

    public function reorder(int $id, string $direction): void
    {
        DB::transaction(function () use ($id, $direction) {
            $category = Category::lockForChanges()[$id] ?? abort(404);
            $direction === 'up' ? $category->up() : $category->down();
        }, 3);
    }

    public function delete(int $id, bool $confirmed): void
    {
        DB::transaction(function () use ($id, $confirmed) {
            $category = Category::lockForChanges()[$id] ?? abort(404);
            $ids = $category->descendants()->get()->pluck('id')->push($id);
            $threads = Thread::withTrashed()->whereIn('category_id', $ids);
            if (! $confirmed && ($ids->count() > 1 || $threads->exists())) {
                throw ValidationException::withMessages(['confirm' => __('Confirm permanent removal of this branch and its discussions.')]);
            }
            $threadIds = (clone $threads)->select('id');
            ThreadRead::whereIn('thread_id', $threadIds)->delete();
            Post::withTrashed()->whereIn('thread_id', $threadIds)->forceDelete();
            $threads->forceDelete();
            $category->delete();
        }, 3);
    }
}
