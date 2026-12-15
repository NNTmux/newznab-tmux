@extends('forum.layout', ['title' => $thread->title])

@section('actions')
    <x-button :href="$thread->category->url()" variant="secondary" icon="fa-solid fa-arrow-left">{{ $thread->category->title }}</x-button>
    @can('reply', $thread)
        <x-button :href="$thread->url('post.create')" icon="fa-solid fa-reply">{{ __('forum::general.reply') }}</x-button>
    @endcan
@endsection

@section('discussion')
    @if ($thread->pending() || $thread->locked || $thread->trashed())
        <x-alert tone="warning">{{ $thread->trashed() ? __('This thread has been deleted.') : ($thread->pending() ? __('Awaiting approval') : __('This thread is locked.')) }}</x-alert>
    @endif
    <div class="flex flex-wrap items-center gap-3">
        @can('rename', $thread)
            <details>
                <summary class="cursor-pointer text-sm font-semibold text-link">{{ __('Rename thread') }}</summary>
                <form action="{{ $thread->url('thread.rename') }}" method="POST" class="mt-2 flex items-center gap-2">
                    @csrf
                    <x-input name="title" aria-label="{{ __('Thread title') }}" :value="old('title', $thread->title)" required minlength="3" maxlength="255" />
                    <x-button size="sm" type="submit">{{ __('Save') }}</x-button>
                </form>
            </details>
        @endcan
        @can('delete', $thread)
            <form action="{{ $thread->url('thread.delete') }}" method="POST" data-confirm="{{ __('Move this discussion to the trash?') }}">
                @csrf @method('DELETE')
                <x-button size="sm" variant="soft-danger" type="submit">{{ __('Delete thread') }}</x-button>
            </form>
        @endcan
        @can('restore', $thread)
            <form action="{{ $thread->url('thread.restore') }}" method="POST">
                @csrf
                <x-button size="sm" type="submit">{{ __('Restore thread') }}</x-button>
            </form>
        @endcan
    </div>
    @can('moderate-forum')
        @unless ($thread->trashed())
            <x-panel padding="sm" class="space-y-3">
                <form action="{{ route('forum.bulk', 'thread') }}" method="POST" class="flex flex-wrap gap-2">
                    @csrf
                    <input type="hidden" name="ids[]" value="{{ $thread->id }}">
                    <x-button type="submit" size="sm" variant="secondary" name="action" :value="$thread->locked ? 'unlock' : 'lock'">{{ $thread->locked ? __('Unlock') : __('Lock') }}</x-button>
                    <x-button type="submit" size="sm" variant="secondary" name="action" :value="$thread->pinned ? 'unpin' : 'pin'">{{ $thread->pinned ? __('Unpin') : __('Pin') }}</x-button>
                    @if ($thread->category->thread_approval_enabled)
                        <x-button type="submit" size="sm" name="action" :value="$thread->pending() ? 'approve' : 'unapprove'">{{ $thread->pending() ? __('Approve') : __('Return to pending') }}</x-button>
                    @endif
                </form>
                @include('forum.partials.bulk', ['kind' => 'post'])
            </x-panel>
        @endunless
    @endcan
    @foreach ($posts as $post)
        @include('forum.partials.post')
    @endforeach
    {{ $posts->links() }}
    @can('reply', $thread)
        <x-panel>
            <h2 class="mb-4 text-lg font-bold">{{ __('forum::general.quick_reply') }}</h2>
            @include('forum.partials.editor', ['target' => $thread->url('post.store'), 'editing' => null, 'quote' => null])
        </x-panel>
    @endcan
@endsection
