@extends('layouts.admin')

@use('App\Http\Requests\Admin\AdminContentListRequest')

@section('content')
@php
    $listUrl = route('admin.content.index');
    $viewLink = 'inline-flex min-h-9 items-center gap-2 rounded-full px-3.5 py-1.5 text-sm font-semibold transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500';
    $viewLinkCurrent = 'bg-accent text-on-accent';
    $viewLinkOther = 'bg-surface-sunken text-fg hover:bg-surface-hover';
    $field = 'w-full rounded-md border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 placeholder:text-gray-500 focus:border-primary-500 focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 dark:placeholder:text-gray-400 dark:focus:border-primary-400 dark:focus:ring-primary-400';
    $fieldLabel = 'mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300';
@endphp
<div class="space-y-6" x-data="contentToggle" data-reorder-url="{{ route('admin.content.reorder') }}">
    <x-admin.page-header :title="$title" icon="fas fa-file-alt" subtitle="Homepage blocks and the sidebar's Useful Links.">
        <x-slot:actions>
            <x-admin.button :href="route('admin.content.create')" icon="fas fa-plus">Add New Content</x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    <x-admin.card>
        <nav aria-label="Content views" class="flex flex-wrap gap-2 border-b px-4 py-3 sm:px-6">
            <a href="{{ $listUrl }}" class="{{ $viewLink }} {{ $showTrash ? $viewLinkOther : $viewLinkCurrent }}" @if(! $showTrash) aria-current="page" @endif>
                <i aria-hidden="true" class="fas fa-list"></i> Active ({{ $activeCount }})
            </a>
            <a href="{{ route('admin.content.index', ['view' => AdminContentListRequest::VIEW_TRASH]) }}" class="{{ $viewLink }} {{ $showTrash ? $viewLinkCurrent : $viewLinkOther }}" @if($showTrash) aria-current="page" @endif>
                <i aria-hidden="true" class="fas fa-trash"></i> Trash ({{ $trashCount }})
            </a>
        </nav>

        @if($showTrash)
            @include('admin.content.partials.trash', ['trashedContent' => $trashedContent])
        @else
            <x-admin.filter-panel>
                <form method="get" action="{{ $listUrl }}" role="search" aria-label="Filter content">
                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-4">
                        <div class="xl:col-span-2">
                            <label for="search" class="{{ $fieldLabel }}">Search</label>
                            <input type="search" id="search" name="search" value="{{ $filters['search'] }}" maxlength="255" placeholder="Words in the title or body" class="{{ $field }}">
                        </div>
                        <div>
                            <label for="status" class="{{ $fieldLabel }}">Status</label>
                            <select id="status" name="status" class="{{ $field }}">
                                <option value="">Any status</option>
                                @foreach($statuses as $statusId => $statusName)
                                    <option value="{{ $statusId }}" @selected($filters['status'] === (string) $statusId)>{{ $statusName }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="role" class="{{ $fieldLabel }}">Visible to</label>
                            <select id="role" name="role" class="{{ $field }}">
                                <option value="">Anyone</option>
                                @foreach($roles as $roleId => $roleName)
                                    <option value="{{ $roleId }}" @selected($filters['role'] === (string) $roleId)>{{ $roleName }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <div class="mt-4 flex flex-wrap gap-2">
                        <x-admin.button type="submit" icon="fas fa-filter">Filter</x-admin.button>
                        @if($hasFilters)
                            <x-admin.button :href="$listUrl" tone="gray" icon="fas fa-times">Clear</x-admin.button>
                        @endif
                    </div>
                </form>
            </x-admin.filter-panel>

            @if($contentGroups->isNotEmpty())
                <x-admin.info-alert>
                    @if($canReorder)
                        Drag a row by its handle to change the order within its group. Reordering Homepage items does not affect Useful Links.
                    @else
                        Reordering is off while filters are active. <a href="{{ $listUrl }}" class="font-semibold underline">Clear the filters</a> to drag rows.
                    @endif
                </x-admin.info-alert>

                <div class="space-y-8 p-6">
                    @foreach($contentGroups as $group)
                        <section class="space-y-3" @if($canReorder) data-content-group @endif data-content-type="{{ $group['contenttype'] }}">
                            <div class="flex items-center justify-between gap-3">
                                <h2 class="text-lg font-semibold text-fg">{{ $group['label'] }}</h2>
                                <x-admin.badge tone="neutral">{{ trans_choice('{1} :count item|[2,*] :count items', count($group['items'])) }}</x-admin.badge>
                            </div>

                            <x-admin.data-table class="select-none">
                                <x-slot:head>
                                    @if($canReorder)
                                        <x-admin.th class="w-12"><span class="sr-only">Drag to reorder</span></x-admin.th>
                                    @endif
                                    <x-admin.th>Content</x-admin.th>
                                    <x-admin.th>Visible to</x-admin.th>
                                    <x-admin.th>Status</x-admin.th>
                                    <x-admin.th>Last edited</x-admin.th>
                                    <x-admin.th>Actions</x-admin.th>
                                </x-slot:head>

                                @foreach($group['items'] as $item)
                                    @include('admin.content.partials.row', ['item' => $item, 'groupLabel' => $group['label'], 'canReorder' => $canReorder])
                                @endforeach
                            </x-admin.data-table>
                        </section>
                    @endforeach
                </div>
            @elseif($hasFilters)
                <x-admin.empty-state icon="fas fa-file-alt" title="No content matches these filters" message="Try adjusting or clearing the filters.">
                    <x-admin.button :href="$listUrl" tone="gray" icon="fas fa-times">Clear filters</x-admin.button>
                </x-admin.empty-state>
            @else
                <x-admin.empty-state icon="fas fa-file-alt" title="No content found" message="Create your first content to get started.">
                    <x-admin.button :href="route('admin.content.create')" icon="fas fa-plus">Add New Content</x-admin.button>
                </x-admin.empty-state>
            @endif
        @endif
    </x-admin.card>

    @include('admin.content.partials.preview-modal')
</div>
@endsection
