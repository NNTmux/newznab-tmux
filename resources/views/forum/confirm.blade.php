@extends('forum.layout', ['title' => $action === 'delete' ? __('Delete reply?') : __('Restore reply?')])

@section('discussion')
    <x-panel class="space-y-4">
        @include('forum.partials.body', ['message' => $post])
        <form method="POST" action="{{ $post->url('post.'.$action) }}" class="flex gap-2">
            @csrf
            @if ($action === 'delete')
                @method('DELETE')
            @endif
            <x-button type="submit" :variant="$action === 'delete' ? 'danger' : 'primary'">{{ __(ucfirst($action)) }}</x-button>
            <x-button variant="secondary" :href="$post->thread->url()">{{ __('Cancel') }}</x-button>
        </form>
    </x-panel>
@endsection
