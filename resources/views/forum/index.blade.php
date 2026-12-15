@extends('forum.layout', ['title' => __('Forum')])

@section('discussion')
    @forelse ($categories as $category)
        <x-panel padding="none" class="divide-y divide-line">
            @include('forum.partials.category', ['node' => $category])
        </x-panel>
    @empty
        <x-empty-state icon="fa-solid fa-comments" :title="__('No categories yet')" :message="__('Discussions will appear here once a category is created.')" />
    @endforelse
@endsection
