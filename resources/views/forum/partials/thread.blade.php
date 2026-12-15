<article class="flex items-start gap-3 p-4 sm:p-5">
    @can('moderate-forum')
        <input type="checkbox" name="ids[]" form="forum-bulk" value="{{ $thread->id }}" aria-label="{{ __('Select :title', ['title' => $thread->title]) }}" class="mt-1 rounded-control text-accent">
    @endcan
    <div class="min-w-0 flex-1 space-y-2">
        <div class="flex flex-wrap items-center gap-2">
            @if ($thread->pinned)
                <x-badge icon="fa-solid fa-thumbtack">{{ __('forum::threads.pinned') }}</x-badge>
            @endif
            @if ($thread->locked)
                <x-badge tone="neutral" icon="fa-solid fa-lock">{{ __('forum::threads.locked') }}</x-badge>
            @endif
            @if ($thread->pending())
                <x-badge tone="warning">{{ __('Pending approval') }}</x-badge>
            @elseif (!$thread->has_read && !$thread->trashed() && $thread->updated_at?->gte(now()->subDays(config('forum.recent_days'))))
                <x-badge tone="info">{{ __('forum::general.unread') }}</x-badge>
            @endif
            <a href="{{ $thread->url() }}" class="min-w-0 break-words font-bold hover:text-link">{{ $thread->title }}</a>
        </div>
        <div class="flex flex-wrap items-center gap-2 text-sm text-fg-muted">
            @include('forum.partials.author', ['author' => $thread->author])
            <a class="text-link" href="{{ $thread->category->url() }}">{{ $thread->category->title }}</a>
            <span>{{ $thread->updated_at?->diffForHumans() }}</span>
        </div>
        @if (isset($pending) && $thread->firstPost)
            @include('forum.partials.body', ['message' => $thread->firstPost])
        @endif
    </div>
    <div class="text-right text-sm text-fg-muted">
        <span class="block font-bold tabular-nums text-fg">{{ number_format($thread->reply_count) }}</span>{{ trans_choice('reply|replies', $thread->reply_count) }}
    </div>
</article>
