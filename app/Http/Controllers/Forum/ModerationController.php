<?php

declare(strict_types=1);

namespace App\Http\Controllers\Forum;

use App\Http\Controllers\Controller;
use App\Models\Forum\Post;
use App\Models\Forum\Thread;
use App\Services\Forum\ModerationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class ModerationController extends Controller
{
    public function __construct(private readonly ModerationService $service) {}

    public function threads(): View
    {
        $threads = Thread::with(['category', 'author.role', 'firstPost'])
            ->whereHas('category', fn ($q) => $q->where('thread_approval_enabled', true))
            ->where(fn ($q) => $q->whereNull('approved_at')->orWhere('approved_at', '>', now()))
            ->oldest('id')->paginate(config('forum.per_page'));

        return view('forum.threads', ['title' => __('Pending discussions'), 'threads' => $threads, 'pending' => true]);
    }

    public function posts(): View
    {
        $posts = Post::with(['author.role', 'thread.category'])->where('sequence', '>', 1)
            ->whereHas('thread.category', fn ($q) => $q->where('post_approval_enabled', true))
            ->where(fn ($q) => $q->whereNull('approved_at')->orWhere('approved_at', '>', now()))
            ->oldest('id')->paginate(config('forum.per_page'));

        return view('forum.pending', compact('posts'));
    }

    public function confirm(Request $request): View
    {
        $action = $request->routeIs('forum.post.confirm-delete') ? 'delete' : 'restore';
        $post = Post::withTrashed()->whereHas('thread')->where('thread_id', (int) $request->route('thread_id'))->findOrFail((int) $request->route('post_id'));
        $this->authorize($action, $post);

        return view('forum.confirm', compact('post', 'action'));
    }

    public function change(Request $request, int $thread_id): RedirectResponse
    {
        $action = $request->isMethod('delete') ? 'delete' : 'restore';
        $post = $request->route('post_id');
        $this->service->apply($request->user(), $post !== null ? 'post' : 'thread', [(int) ($post ?? $thread_id)], $action, parent: $thread_id);
        $thread = Thread::withTrashed()->findOrFail($thread_id);

        return redirect()->to($thread->trashed() ? route('forum.trash') : $thread->url())->with('success', __('forum::general.changes_applied'));
    }

    public function bulk(Request $request, string $kind): RedirectResponse
    {
        $actions = ['approve', 'unapprove', 'delete', 'restore', 'purge'];
        if ($kind === 'thread') {
            $actions = [...$actions, 'move', 'pin', 'unpin', 'lock', 'unlock'];
        }
        $data = $request->validate([
            'ids' => 'required|array|list|min:1|max:100',
            'ids.*' => 'required|integer|distinct|min:1',
            'action' => ['required', Rule::in($actions)],
            'destination' => 'exclude_unless:action,move|required|integer|min:1',
            'confirm' => 'required_if:action,purge|accepted_if:action,purge',
        ]);
        $this->service->apply($request->user(), $kind, array_map('intval', $data['ids']), $data['action'],
            isset($data['destination']) ? (int) $data['destination'] : null);
        if ($kind === 'thread' && in_array($data['action'], ['delete', 'purge'], true)) {
            return to_route('forum.trash')->with('success', __('forum::general.changes_applied'));
        }

        return back()->with('success',__('forum::general.changes_applied'));
    }
}
