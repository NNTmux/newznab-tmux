<?php

declare(strict_types=1);

namespace App\Http\Controllers\Forum;

use App\Http\Controllers\Controller;
use App\Http\Requests\Forum\MessageRequest;
use App\Models\Forum\Category;
use App\Models\Forum\Post;
use App\Models\Forum\Thread;
use App\Services\Forum\DiscussionQuery;
use App\Services\Forum\PostingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class DiscussionController extends Controller
{
    public function __construct(private readonly DiscussionQuery $query, private readonly PostingService $posting) {}

    public function recent(Request $request): View
    {
        $unread = $request->routeIs('forum.unread');

        return view('forum.threads', [
            'threads' => $this->query->recent($request->user(), $unread)->paginate(config('forum.per_page')),
            'title' => $unread ? __('Unread discussions') : __('forum::threads.recent'),
        ]);
    }

    public function trash(Request $request): View
    {
        $threads = $this->query->threads($request->user())->onlyTrashed()
            ->when(! $request->user()->can('moderate-forum'), fn ($q) => $q->where('author_id', $request->user()->id))
            ->latest('deleted_at')->paginate(config('forum.per_page'));

        return view('forum.threads', ['title' => __('Deleted discussions'), 'threads' => $threads]);
    }

    public function markRead(Request $request): RedirectResponse
    {
        $user = $request->user();
        $this->query->markAllRead($user);

        return to_route('forum.unread')->with('success', __('forum::threads.marked_read'));
    }

    public function show(Request $request, int $thread_id, string $thread_slug): View|RedirectResponse
    {
        $thread = $this->thread($thread_id);
        if ($thread_slug !== $thread->slug()) {
            return redirect()->to(url()->query($thread->url(), $request->query()));
        }
        $user = $request->user();
        $posts = $this->query->posts($thread, $user)->with(['author.role', 'parent.author'])->paginate(config('forum.per_page'));
        foreach ($posts as $post) {
            $post->setRelation('thread', $thread);
            if ($post->parent && $post->parent->thread_id === $thread->id) {
                $post->parent->setRelation('thread', $thread);
                if ($user->can('view', $post->parent)) {
                    continue;
                }
            }
            $post->setRelation('parent', null);
        }
        if (! $thread->trashed() && $posts->isNotEmpty()) {
            $this->query->markRead($thread, $user);
        }

        return view('forum.show', compact('thread', 'posts'));
    }

    public function permalink(Request $request): RedirectResponse
    {
        $post = $this->post($request);
        $this->authorize('view', $post);
        $before = $this->query->posts($post->thread, $request->user())->where('sequence', '<', $post->sequence)->count();
        $page = intdiv($before, config('forum.per_page')) + 1;

        return redirect()->to($post->thread->url().'?page='.$page.'#post-'.$post->sequence);
    }

    public function create(int $category_id): View
    {
        $category = Category::findOrFail($category_id);
        $this->authorize('createThread', $category);

        return view('forum.compose', compact('category'));
    }

    public function store(MessageRequest $request, int $category_id): RedirectResponse
    {
        $thread = $this->posting->start($request->user(), $category_id, $request->validated('title'), $request->message());

        return redirect()->to($thread->url())->with('success', __('forum::threads.created'));
    }

    public function reply(Request $request, int $thread_id): View
    {
        $thread = $this->thread($thread_id);
        $this->authorize('reply', $thread);
        $parent = null;
        if ($request->filled('post_id')) {
            $parent = $thread->posts()->findOrFail($request->integer('post_id'));
            $parent->setRelation('thread', $thread);
            $this->authorize('view', $parent);
        }

        return view('forum.compose', compact('thread', 'parent'));
    }

    public function respond(MessageRequest $request, int $thread_id): RedirectResponse
    {
        $post = $this->posting->reply($request->user(), $this->thread($thread_id), $request->integer('post') ?: null, $request->message());

        return redirect()->to($post->url())->with('success', __('forum::general.reply_added'));
    }

    public function edit(Request $request): View
    {
        $post = $this->post($request);
        $this->authorize('edit', $post);

        return view('forum.compose', ['thread' => $post->thread, 'post' => $post]);
    }

    public function update(MessageRequest $request, int $thread_id): RedirectResponse
    {
        $post = $this->posting->edit($request->user(), $this->thread($thread_id), (int) $request->route('post_id'), $request->message());

        return redirect()->to($post->url())->with('success', __('forum::general.updated'));
    }

    public function rename(Request $request, int $thread_id): RedirectResponse
    {
        $thread = $this->thread($thread_id);
        $this->authorize('rename', $thread);
        $thread->update($request->validate(['title' => 'required|string|min:3|max:255']));

        return redirect()->to($thread->url());
    }

    private function thread(int $id): Thread
    {
        $thread = Thread::withTrashed()->with('category')->findOrFail($id);
        $this->authorize('view', $thread);

        return $thread;
    }

    private function post(Request $request): Post
    {
        $thread = $this->thread((int) $request->route('thread_id'));
        $post = $thread->posts()->withTrashed()->findOrFail((int) $request->route('post_id'));

        return $post->setRelation('thread',$thread);
    }
}
