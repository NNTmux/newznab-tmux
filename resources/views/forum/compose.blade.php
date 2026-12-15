@extends('forum.layout', ['title' => isset($post) ? __('Edit post') : (isset($thread) ? __('New reply') : __('New discussion'))])

@section('discussion')
    <x-panel class="space-y-4">
        <a href="{{ ($thread ?? $category)->url() }}" class="font-semibold text-link">{{ ($thread ?? $category)->title }}</a>
        @isset($parent)
            @include('forum.partials.quote', ['quoted' => $parent])
        @endisset
        @include('forum.partials.editor', [
            'target' => isset($post) ? $post->url('post.update') : (isset($thread) ? $thread->url('post.store') : $category->url('thread.store')),
            'editing' => $post ?? null, 'quote' => $parent ?? null,
        ])
    </x-panel>
@endsection
