<div class="flex flex-wrap items-center gap-4 p-5">
    <div class="flex min-w-0 flex-1 items-center gap-3">
        <svg aria-hidden="true" viewBox="0 0 12 40" class="h-10 w-3 shrink-0 text-accent">
            @foreach (['light', 'dark'] as $mode)
                @php($color = $node->{'color_'.$mode.'_mode'})
                <rect width="6" height="40" rx="3" @class(['dark:hidden' => $mode === 'light', 'hidden dark:block' => $mode === 'dark']) fill="{{ preg_match('/^#[0-9a-f]{6}$/iD', $color ?? '') ? $color : 'currentColor' }}" />
            @endforeach
        </svg>
        <div class="min-w-0">
            <a href="{{ $node->url() }}" class="break-words text-lg font-bold hover:text-link">{{ $node->title }}</a>
            @isset($unreadCategories[$node->id])
                <x-badge tone="info" data-unread-category="{{ $node->id }}">{{ __('forum::general.unread') }}</x-badge>
            @endisset
            @if ($node->is_private)
                <x-badge tone="neutral" icon="fa-solid fa-lock">{{ __('Members') }}</x-badge>
            @endif
            <p class="break-words text-sm text-fg-muted">{{ $node->description }}</p>
        </div>
    </div>
    <div class="text-right text-sm tabular-nums text-fg-muted">
        <p>{{ number_format($node->thread_count) }} {{ trans_choice('thread|threads', $node->thread_count) }}</p>
        <p>{{ number_format($node->post_count) }} {{ trans_choice('post|posts', $node->post_count) }}</p>
    </div>
    @if ($node->latestThread && $node->latestThread->category_id === $node->id)
        <div class="w-full text-sm md:w-1/3">
            <a href="{{ $node->latestThread->url() }}" class="block truncate font-semibold text-link">{{ $node->latestThread->title }}</a>
            <span class="text-fg-muted">{{ $node->latestThread->updated_at?->diffForHumans() }}</span>
        </div>
    @endif
</div>
@if ($node->relationLoaded('children') && $node->children->isNotEmpty())
    <div class="ms-3 divide-y divide-line border-s border-line sm:ms-6">
        @foreach ($node->children as $child)
            @include('forum.partials.category', ['node' => $child])
        @endforeach
    </div>
@endif
