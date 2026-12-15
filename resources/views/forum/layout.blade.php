@extends('layouts.main', ['meta_title' => $title.' · '.__('Forum')])

@section('content')
    <div class="space-y-5 text-fg" x-data="forumTools" @submit="confirmAction">
        <x-page-header :title="$title" :eyebrow="__('Community')" icon="fa-solid fa-comments" :compact-title="true">
            <x-slot:actions>
                @yield('actions')
            </x-slot:actions>
        </x-page-header>
        <nav aria-label="{{ __('Forum') }}" class="flex flex-wrap gap-2">
            @foreach (['index' => __('Categories'), 'recent' => __('forum::threads.recent'), 'unread' => __('forum::general.unread'), 'trash' => __('Trash')] as $name => $label)
                <x-button :href="route('forum.'.$name)" :variant="request()->routeIs('forum.'.$name) ? 'primary' : 'secondary'" size="sm">{{ $label }}</x-button>
            @endforeach
            @can('moderate-forum')
                @foreach (['category.manage' => __('Manage categories'), 'pending-approval.threads' => __('Pending threads'), 'pending-approval.posts' => __('Pending replies')] as $name => $label)
                    <x-button :href="route('forum.'.$name)" :variant="request()->routeIs('forum.'.$name) ? 'primary' : 'soft'" size="sm">{{ $label }}</x-button>
                @endforeach
            @endcan
        </nav>
        <x-form-errors />
        @yield('discussion')
        <x-modal open="confirming" close="cancel" labelledby="forum-confirm-title">
            <h2 id="forum-confirm-title" class="text-lg font-bold">{{ __('Confirm action') }}</h2>
            <p class="my-4 text-fg-muted" x-text="prompt"></p>
            <div class="flex justify-end gap-3">
                <x-button variant="secondary" @click="cancel">{{ __('Cancel') }}</x-button>
                <x-button variant="danger" @click="proceed">{{ __('Continue') }}</x-button>
            </div>
        </x-modal>
    </div>
@endsection
