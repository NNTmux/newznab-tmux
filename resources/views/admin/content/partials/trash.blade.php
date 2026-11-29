{{-- Trashed content, newest first. `$trashedContent` is a collection of soft-deleted Content models. --}}
@if($trashedContent->isNotEmpty())
    <x-admin.info-alert>
        Trashed content is hidden from the site. Restoring a row puts it back at the bottom of its group.
    </x-admin.info-alert>

    <div class="p-6">
        <x-admin.data-table>
            <x-slot:head>
                <x-admin.th>Content</x-admin.th>
                <x-admin.th>Type</x-admin.th>
                <x-admin.th>Trashed</x-admin.th>
                <x-admin.th>Actions</x-admin.th>
            </x-slot:head>

            @foreach($trashedContent as $item)
                @php
                    $itemTitle = filled($item->title) ? $item->title : 'Untitled';
                    $itemExcerpt = $item->excerpt();
                @endphp
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-700">
                    <td class="max-w-md align-top">
                        <span class="font-medium text-fg">{{ $itemTitle }}</span>
                        @if($itemExcerpt !== '')
                            <p class="mt-0.5 line-clamp-2 whitespace-normal text-xs leading-5 text-fg-muted">{{ $itemExcerpt }}</p>
                        @endif
                    </td>
                    <td class="whitespace-nowrap align-top text-fg">{{ $item->getContentTypeLabel() }}</td>
                    <td class="whitespace-nowrap align-top text-fg">
                        {{ $item->deletedByUser->username ?? 'System' }}
                        <div class="text-xs text-fg-muted" title="{{ formatDateTimeSeconds($item->deleted_at) }}">{{ $item->deleted_at?->diffForHumans() }}</div>
                    </td>
                    <td class="whitespace-nowrap align-top">
                        <div class="flex flex-wrap items-center gap-2">
                            <x-icon-button variant="soft-info" :label="'Preview '.$itemTitle" icon="fas fa-eye"
                                           data-preview-url="{{ route('admin.content.preview.show', $item) }}"
                                           data-preview-title="{{ $itemTitle }}"
                                           @click="openPreview($el)" />
                            <form method="post" action="{{ route('admin.content.restore', $item) }}" class="inline">
                                @csrf
                                <x-admin.button type="submit" tone="soft-success" icon="fas fa-rotate-left">Restore</x-admin.button>
                            </form>
                            <form method="post" action="{{ route('admin.content.force-destroy', $item) }}" class="inline"
                                  x-data="confirmForm"
                                  data-title="Delete permanently"
                                  data-message="Permanently delete &quot;{{ $itemTitle }}&quot;? This cannot be undone."
                                  data-type="danger"
                                  data-confirm-text="Delete permanently"
                                  @submit.prevent="submit()">
                                @csrf
                                @method('DELETE')
                                <x-admin.button type="submit" tone="danger" icon="fas fa-trash">Delete permanently</x-admin.button>
                            </form>
                        </div>
                    </td>
                </tr>
            @endforeach
        </x-admin.data-table>
    </div>
@else
    <x-admin.empty-state icon="fas fa-trash" title="The trash is empty" message="Content you move to the trash appears here and can be restored." />
@endif
