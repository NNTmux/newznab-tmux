@extends('forum.layout')

@section('actions')
    @isset($category)
        @can('createThread', $category)
            <x-button :href="$category->url('thread.create')" icon="fa-solid fa-plus">{{ __('forum::threads.new_thread') }}</x-button>
        @endcan
    @endisset
    @if (request()->routeIs('forum.unread'))
        <form method="POST" action="{{ route('forum.unread.mark-as-read') }}">
            @csrf @method('PATCH')
            <x-button type="submit" variant="secondary" icon="fa-solid fa-check-double">{{ __('Mark all as read') }}</x-button>
        </form>
    @endif
@endsection

@section('discussion')
    @if (!empty($category?->description))
        <p class="text-fg-muted">{{ $category->description }}</p>
    @endif
    @if (isset($children) && $children->isNotEmpty())
        <x-panel padding="none" class="divide-y divide-line">
            @foreach ($children as $child)
                @include('forum.partials.category', ['node' => $child])
            @endforeach
        </x-panel>
    @endif
    @if ($threads->isNotEmpty())
        @can('moderate-forum')
            @include('forum.partials.bulk', ['kind' => 'thread', 'trash' => request()->routeIs('forum.trash')])
        @endcan
        <x-panel padding="none" class="divide-y divide-line">
            @foreach ($threads as $thread)
                @include('forum.partials.thread')
            @endforeach
        </x-panel>
        {{ $threads->links() }}
    @elseif (!isset($category) || $category->accepts_threads)
        <x-empty-state icon="fa-regular fa-comments" :title="__('No discussions here')" :message="__('Browse categories or check recent discussions.')" />
    @endif
@endsection
