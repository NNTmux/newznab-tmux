@extends('layouts.admin')

@section('content')
<div x-data="adminGroups" class="space-y-6" data-ajax-url="{{ url('/admin/ajax') }}" data-csrf-token="{{ csrf_token() }}">
    <x-admin.page-header :title="$title ?? 'Group List'" icon="fas fa-users" subtitle="Activate, backfill, reset, and purge indexed Usenet groups.">
        <x-slot:actions>
            <x-admin.button :href="url('/admin/group-bulk')" icon="fas fa-plus">Bulk Add</x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>
    <nav class="admin-tabs" aria-label="Group status">
        @foreach (['admin.group-list' => 'All', 'admin.group-list-active' => 'Active', 'admin.group-list-inactive' => 'Inactive'] as $routeName => $label)
            <a href="{{ route($routeName) }}" @if(request()->routeIs($routeName)) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>
    <x-admin.card>
        <x-admin.info-alert>Activate a group to start indexing. Backfill works independently of activation.</x-admin.info-alert>

        @if(isset($msg) && $msg != '')
            <div class="mx-6 mt-4 p-4 bg-success-50 dark:bg-success-900/20 border border-success-200 dark:border-success-900 rounded-lg" id="message">
                <p class="text-success-800 dark:text-success-300">{{ $msg }}</p>
            </div>
        @endif

        <x-admin.list-search :action="url()->current()" name="groupname" :value="$groupname ?? ''"
                             placeholder="Search by group name" label="Search groups" />
        @if($grouplist && $grouplist->count() > 0)
            <x-admin.action-bar>
                <span class="text-sm text-fg-muted">Showing {{ $grouplist->count() }} of {{ $grouplist->total() }} groups</span>
                <div class="flex flex-wrap items-center gap-2">
                    <span id="selection-counter" class="hidden text-sm text-gray-600 dark:text-gray-400 mr-2">
                        <span id="selected-count">0</span> selected
                    </span>
                    <div id="reset-selected-btn" class="hidden">
                        <x-admin.button type="button" @click="handleAction('show-reset-selected-modal')"
                                        tone="warning" icon="fas fa-refresh">Reset Selected</x-admin.button>
                    </div>
                    <x-admin.button type="button"
                            @click="handleAction('show-reset-modal')"
                            tone="warning"
                            icon="fas fa-refresh">
                        Reset All
                    </x-admin.button>
                    <x-admin.button type="button"
                            @click="handleAction('show-purge-modal')"
                            tone="danger"
                            icon="fas fa-trash">
                        Purge All
                    </x-admin.button>
                </div>
            </x-admin.action-bar>

            <!-- Groups Table -->
            <x-admin.data-table sticky>
                <x-slot:head>
                            <x-admin.th align="center" class="w-12">
                                <input aria-label="Select all groups on this page" type="checkbox"
                                       id="select-all-groups"
                                       @change="toggleAllCheckboxes($event.target.checked)"
                                       class="form-checkbox h-4 w-4 text-link border-gray-300 dark:border-gray-600 rounded focus:ring-primary-500 dark:bg-gray-700"
                                       title="Select all groups on this page">
                            </x-admin.th>
                            <x-admin.th>Group</x-admin.th>
                            <x-admin.th>First Post</x-admin.th>
                            <x-admin.th>Last Post</x-admin.th>
                            <x-admin.th>Last Updated</x-admin.th>
                            <x-admin.th align="center">Status</x-admin.th>
                            <x-admin.th align="center">Backfill</x-admin.th>
                            <x-admin.th align="center">Releases</x-admin.th>
                            <x-admin.th align="center">Min Files</x-admin.th>
                            <x-admin.th align="center">Min Size</x-admin.th>
                            <x-admin.th align="center">Backfill Days</x-admin.th>
                            <x-admin.th align="center">Actions</x-admin.th>
                </x-slot:head>
                        @foreach($grouplist as $group)
                            <tr id="grouprow-{{ $group->id }}" class="hover:bg-gray-50 dark:hover:bg-gray-700 group-row">
                                <td class="px-4 py-4 text-center">
                                    <input aria-label="Select {{ $group->name }}" type="checkbox"
                                           class="group-checkbox form-checkbox h-4 w-4 text-link border-gray-300 dark:border-gray-600 rounded focus:ring-primary-500 dark:bg-gray-700"
                                           data-group-id="{{ $group->id }}"
                                           data-group-name="{{ $group->name }}"
                                           @change="onGroupCheckboxChange()">
                                </td>
                                <td class="px-6 py-4">
                                    <a href="{{ url('/admin/group-edit?id=' . $group->id) }}" class="font-semibold text-link dark:text-primary-400 hover:text-primary-800 dark:hover:text-primary-300">
                                        {{ str_replace('alt.binaries', 'a.b', $group->name) }}
                                    </a>
                                    @if($group->description)
                                        <div class="text-sm text-gray-500 dark:text-gray-400">{{ $group->description }}</div>
                                    @endif
                                </td>
                                <td class="px-6 py-4 text-sm">
                                    <div class="flex flex-col">
                                        <span class="text-gray-900 dark:text-gray-100">{{ $group->first_record_postdate }}</span>
                                        <small class="text-gray-500 dark:text-gray-400">{{ \Carbon\Carbon::parse($group->first_record_postdate)->diffForHumans() }}</small>
                                    </div>
                                </td>
                                <td class="px-6 py-4 text-sm text-gray-900 dark:text-gray-100">{{ $group->last_record_postdate }}</td>
                                <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400" title="{{ $group->last_updated }}">
                                    {{ \Carbon\Carbon::parse($group->last_updated)->diffForHumans() }}
                                </td>
                                <td class="px-6 py-4 text-center" id="group-{{ $group->id }}">
                                    @if($group->active == 1)
                                        <button type="button"
                                                @click="handleAction('toggle-group-status', '{{ $group->id }}', '0')"
                                                class="inline-flex items-center px-3 py-1 text-xs font-semibold rounded-full bg-success-100 dark:bg-success-900/40 text-success-800 dark:text-success-200 hover:bg-success-200">
                                            <i aria-hidden="true" class="fas fa-check-circle mr-1"></i>Active
                                        </button>
                                    @else
                                        <button type="button"
                                                @click="handleAction('toggle-group-status', '{{ $group->id }}', '1')"
                                                class="inline-flex items-center px-3 py-1 text-xs font-semibold rounded-full bg-gray-100 dark:bg-gray-800 text-gray-800 dark:text-gray-200 hover:bg-gray-200">
                                            <i aria-hidden="true" class="fas fa-times-circle mr-1"></i>Inactive
                                        </button>
                                    @endif
                                </td>
                                <td class="px-6 py-4 text-center" id="backfill-{{ $group->id }}">
                                    @if($group->backfill == 1)
                                        <button type="button"
                                                @click="handleAction('toggle-backfill', '{{ $group->id }}', '0')"
                                                class="inline-flex items-center px-3 py-1 text-xs font-semibold rounded-full bg-primary-100 dark:bg-primary-900/40 text-primary-800 dark:text-primary-200 hover:bg-primary-200">
                                            <i aria-hidden="true" class="fas fa-check-circle mr-1"></i>Enabled
                                        </button>
                                    @else
                                        <button type="button"
                                                @click="handleAction('toggle-backfill', '{{ $group->id }}', '1')"
                                                class="inline-flex items-center px-3 py-1 text-xs font-semibold rounded-full bg-gray-100 dark:bg-gray-800 text-gray-800 dark:text-gray-200 hover:bg-gray-200">
                                            <i aria-hidden="true" class="fas fa-times-circle mr-1"></i>Disabled
                                        </button>
                                    @endif
                                </td>
                                <td class="px-6 py-4 text-center">
                                    <x-admin.badge tone="neutral">{{ $group->num_releases ?? 0 }}</x-admin.badge>
                                </td>
                                <td class="px-6 py-4 text-center">
                                    @if(empty($group->minfilestoformrelease))
                                        <span class="text-gray-400 dark:text-gray-500">n/a</span>
                                    @else
                                        <x-admin.badge tone="neutral">{{ $group->minfilestoformrelease }}</x-admin.badge>
                                    @endif
                                </td>
                                <td class="px-6 py-4 text-center">
                                    @if(empty($group->minsizetoformrelease))
                                        <span class="text-gray-400 dark:text-gray-500">n/a</span>
                                    @else
                                        <x-admin.badge tone="neutral">{{ human_filesize($group->minsizetoformrelease) }}</x-admin.badge>
                                    @endif
                                </td>
                                <td class="px-6 py-4 text-center">
                                    <x-admin.badge tone="neutral">{{ $group->backfill_target }}</x-admin.badge>
                                </td>
                                <td class="px-6 py-4 text-center" id="groupdel-{{ $group->id }}">
                                    <div class="flex gap-1 justify-center">
                                        <a aria-label="Edit this group" href="{{ url('/admin/group-edit?id=' . $group->id) }}"
                                           class="text-link dark:text-primary-400 hover:text-primary-900 dark:hover:text-primary-300"
                                           title="Edit this group">
                                            <i aria-hidden="true" class="fas fa-pencil"></i>
                                        </a>
                                        <button aria-label="Reset this group" type="button"
                                                @click="handleAction('reset-group', '{{ $group->id }}')"
                                                class="text-warning-600 dark:text-warning-400 hover:text-warning-900 dark:hover:text-warning-300"
                                                title="Reset this group">
                                            <i aria-hidden="true" class="fas fa-refresh"></i>
                                        </button>
                                        <button aria-label="Delete this group" type="button"
                                                @click="handleAction('delete-group', '{{ $group->id }}')"
                                                class="text-danger-600 dark:text-danger-400 hover:text-danger-900 dark:hover:text-danger-300"
                                                title="Delete this group">
                                            <i aria-hidden="true" class="fas fa-trash"></i>
                                        </button>
                                        <button aria-label="Purge this group" type="button"
                                                @click="handleAction('purge-group', '{{ $group->id }}')"
                                                class="text-danger-600 dark:text-danger-400 hover:text-danger-900 dark:hover:text-danger-300"
                                                title="Purge this group">
                                            <i aria-hidden="true" class="fas fa-eraser"></i>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
            </x-admin.data-table>

            <x-admin.pagination :paginator="$grouplist" />
        @elseif(filled($groupname ?? null))
            <x-admin.empty-state title="No matching groups" message="Try a different name or clear your search." />
        @else
            <x-admin.empty-state icon="fas fa-exclamation-triangle" title="No groups available" message="No groups have been added yet.">
                <x-admin.button :href="url('/admin/group-bulk')" tone="success" icon="fas fa-plus-circle" class="mt-4">Add Groups</x-admin.button>
            </x-admin.empty-state>
        @endif
    </x-admin.card>

    <!-- Reset All Modal -->
    <x-modal open="resetAllOpen" close="handleAction('hide-reset-modal')" labelledby="groups-modal-title-0">
        <div class="mt-3">
            <h3 id="groups-modal-title-0" class="text-lg font-medium text-gray-900 dark:text-gray-100 mb-4">Confirm Reset All Groups</h3>
            <p class="text-sm text-danger-600 dark:text-danger-400 mb-2">
                <i aria-hidden="true" class="fas fa-exclamation-triangle mr-2"></i>Are you sure you want to reset all groups?
            </p>
            <p class="text-sm text-gray-600 dark:text-gray-400 mb-4">
                This will reset the article pointers for all groups back to their current state.
            </p>
            <div class="flex justify-end gap-3">
                <button type="button"
                        @click="handleAction('hide-reset-modal')"
                        class="px-4 py-2 bg-gray-200 dark:bg-gray-700 text-gray-700 dark:text-gray-300 rounded-lg hover:bg-gray-300">
                    Cancel
                </button>
                <button type="button"
                        @click="handleAction('reset-all')"
                        class="px-4 py-2 bg-warning-600 text-white rounded-lg hover:bg-warning-700">
                    Reset All
                </button>
            </div>
        </div>
    </x-modal>

<!-- Purge All Modal -->
<x-modal open="purgeAllOpen" close="handleAction('hide-purge-modal')" labelledby="groups-modal-title-1">
        <div class="mt-3">
            <h3 id="groups-modal-title-1" class="text-lg font-medium text-gray-900 dark:text-gray-100 mb-4">Confirm Purge All Groups</h3>
            <p class="text-sm text-danger-600 dark:text-danger-400 mb-2">
                <i aria-hidden="true" class="fas fa-exclamation-triangle mr-2"></i>Are you sure you want to purge all groups?
            </p>
            <p class="text-sm text-gray-600 dark:text-gray-400 mb-4">
                This will delete all releases and binaries for all groups. This action cannot be undone!
            </p>
            <div class="flex justify-end gap-3">
                <button type="button"
                        @click="handleAction('hide-purge-modal')"
                        class="px-4 py-2 bg-gray-200 dark:bg-gray-700 text-gray-700 dark:text-gray-300 rounded-lg hover:bg-gray-300">
                    Cancel
                </button>
                <button type="button"
                        @click="handleAction('purge-all')"
                        class="px-4 py-2 bg-danger-600 dark:bg-danger-700 text-white rounded-lg hover:bg-danger-700">
                    Purge All
                </button>
            </div>
        </div>
</x-modal>

<!-- Reset Selected Modal -->
<x-modal open="resetSelectedOpen" close="handleAction('hide-reset-selected-modal')" labelledby="groups-modal-title-2">
        <div class="mt-3">
            <h3 id="groups-modal-title-2" class="text-lg font-medium text-gray-900 dark:text-gray-100 mb-4">Confirm Reset Selected Groups</h3>
            <p class="text-sm text-orange-600 dark:text-orange-400 mb-2">
                <i aria-hidden="true" class="fas fa-exclamation-triangle mr-2"></i>Are you sure you want to reset <span x-text="selectedGroupNames.length">0</span> selected group(s)?
            </p>
            <p class="text-sm text-gray-600 dark:text-gray-400 mb-4">
                This will reset the article pointers for the selected groups back to their current state.
            </p>
            <div class="max-h-32 overflow-y-auto mb-4 text-xs text-gray-500 dark:text-gray-400">
                <template x-for="name in selectedGroupNames" :key="name">
                    <div x-text="name"></div>
                </template>
            </div>
            <div class="flex justify-end gap-3">
                <button type="button"
                        @click="handleAction('hide-reset-selected-modal')"
                        class="px-4 py-2 bg-gray-200 dark:bg-gray-700 text-gray-700 dark:text-gray-300 rounded-lg hover:bg-gray-300">
                    Cancel
                </button>
                <button type="button"
                        @click="handleAction('reset-selected')"
                        class="px-4 py-2 bg-orange-600 dark:bg-orange-700 text-white rounded-lg hover:bg-orange-700">
                    Reset Selected
                </button>
            </div>
        </div>
</x-modal>
</div>

@endsection
