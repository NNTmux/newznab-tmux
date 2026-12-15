@extends('forum.layout', ['title' => __('Pending replies')])

@section('discussion')
    @if ($posts->isNotEmpty())
        @include('forum.partials.bulk', ['kind' => 'post'])
    @endif
    @forelse ($posts as $post)
        <x-panel class="space-y-3">
            <label class="flex items-center gap-2 font-semibold">
                <input type="checkbox" name="ids[]" form="forum-bulk" value="{{ $post->id }}" class="rounded-control text-accent">
                {{ $post->thread->title }} · #{{ $post->sequence }}
            </label>
            @include('forum.partials.author', ['author' => $post->author])
            @include('forum.partials.body', ['message' => $post])
            <a href="{{ $post->url() }}" class="text-sm text-link">{{ __('View in context') }}</a>
        </x-panel>
    @empty
        <x-empty-state icon="fa-solid fa-check" :title="__('All caught up')" :message="__('No replies are waiting for approval.')" />
    @endforelse
    {{ $posts->links() }}
@endsection
