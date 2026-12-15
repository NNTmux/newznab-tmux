<article id="post-{{ $post->sequence }}" class="scroll-mt-5 rounded-card target:ring-2 target:ring-accent">
    <x-panel padding="none">
        <header class="flex flex-wrap items-center gap-3 border-b border-line px-5 py-3 text-sm">
            @can('moderate-forum')
                @if (!$thread->trashed() && $post->sequence !== 1)
                    <input type="checkbox" name="ids[]" form="forum-bulk" value="{{ $post->id }}" aria-label="{{ __('Select reply #:number', ['number' => $post->sequence]) }}" class="rounded-control text-accent">
                @endif
            @endcan
            @if (!$post->trashed() || auth()->user()->can('moderate-forum'))
                @include('forum.partials.author', ['author' => $post->author])
                <time datetime="{{ $post->created_at?->toAtomString() }}" class="text-fg-muted">{{ $post->created_at?->toDayDateTimeString() }}</time>
            @endif
            @if ($post->pending())
                <x-badge tone="warning">{{ __('Pending approval') }}</x-badge>
            @endif
            @can('view', $post)
                <a class="ms-auto text-link" href="{{ $post->url() }}" aria-label="{{ __('Permalink to post #:number', ['number' => $post->sequence]) }}">#{{ $post->sequence }}</a>
            @endcan
        </header>
        <div class="space-y-4 p-5">
            @if ($post->trashed())
                <p class="text-sm italic text-fg-muted">{{ __('This reply has been deleted.') }}</p>
            @endif
            @if (!$post->trashed() || auth()->user()->can('moderate-forum'))
                @if ($post->parent)
                    @include('forum.partials.quote', ['quoted' => $post->parent])
                @endif
                @include('forum.partials.body', ['message' => $post])
            @endif
            <div class="flex flex-wrap justify-end gap-2">
                @if (!$post->trashed())
                    @can('reply', $thread)
                        <x-button size="sm" variant="ghost" :href="$post->url('post.create')" icon="fa-solid fa-quote-left">{{ __('Quote') }}</x-button>
                    @endcan
                    @can('edit', $post)
                        <x-button size="sm" variant="ghost" :href="$post->url('post.edit')">{{ __('Edit') }}</x-button>
                    @endcan
                @endif
                @can('delete', $post)
                    <x-button size="sm" variant="soft-danger" :href="$post->url('post.confirm-delete')">{{ __('Delete') }}</x-button>
                @endcan
                @can('restore', $post)
                    <x-button size="sm" variant="secondary" :href="$post->url('post.confirm-restore')">{{ __('Restore') }}</x-button>
                @endcan
            </div>
        </div>
    </x-panel>
</article>
