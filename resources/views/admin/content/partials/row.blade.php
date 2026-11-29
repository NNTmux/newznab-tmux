{{--
    One row of the admin content list. `$item` is a Content model, `$groupLabel` its content
    type label. `$canReorder` is false while the list is filtered: no drag handle is printed.
--}}
@php
    $itemTitle = filled($item->title) ? $item->title : 'Untitled';
    $itemExcerpt = $item->excerpt();
    $editedAt = $item->updated_at ?? $item->created_at;
@endphp
<tr class="content-row hover:bg-gray-50 dark:hover:bg-gray-700" data-content-id="{{ $item->id }}" data-content-type="{{ $item->contenttype }}">
    @if($canReorder)
        <td class="align-top text-fg-muted">
            <button type="button"
                    class="content-drag-handle cursor-grab rounded p-1 hover:text-fg focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
                    data-drag-handle
                    draggable="true"
                    title="Drag to reorder {{ Str::lower($groupLabel) }}"
                    aria-label="Drag to reorder {{ Str::lower($groupLabel) }}">
                <i aria-hidden="true" class="fas fa-grip-vertical"></i>
            </button>
        </td>
    @endif
    <td class="max-w-md align-top">
        <a href="{{ route('admin.content.edit', $item) }}" class="font-medium text-fg hover:text-link">{{ $itemTitle }}</a>
        @if($itemExcerpt !== '')
            <p class="mt-0.5 line-clamp-2 whitespace-normal text-xs leading-5 text-fg-muted">{{ $itemExcerpt }}</p>
        @endif
        @if($item->contenttype === \App\Models\Content::TYPE_USEFUL)
            <div class="mt-0.5 truncate text-xs text-fg-muted">
                @if(filled($item->url))
                    <i aria-hidden="true" class="fas fa-link"></i>
                    <a href="{{ $item->resolved_url }}" target="_blank" rel="noopener noreferrer" class="text-link hover:underline">{{ Str::limit($item->url, 60) }}</a>
                @else
                    Text only, no link
                @endif
            </div>
        @endif
    </td>
    <td class="whitespace-nowrap align-top text-fg">{{ $item->getRoleLabel() }}</td>
    <td class="whitespace-nowrap align-top">
        @if($item->isActive())
            <x-admin.badge tone="success" icon="fas fa-check">Enabled</x-admin.badge>
        @else
            <x-admin.badge tone="danger" icon="fas fa-times">Disabled</x-admin.badge>
        @endif
    </td>
    <td class="whitespace-nowrap align-top text-fg">
        {{ $item->lastEditorName() }}
        @if($editedAt)
            <div class="text-xs text-fg-muted" title="{{ formatDateTimeSeconds($editedAt) }}">{{ $editedAt->diffForHumans() }}</div>
        @endif
    </td>
    <td class="whitespace-nowrap align-top">
        <div class="flex items-center gap-1">
            <x-icon-button variant="soft-info" :label="'Preview '.$itemTitle" icon="fas fa-eye"
                           data-preview-url="{{ route('admin.content.preview.show', $item) }}"
                           data-preview-title="{{ $itemTitle }}"
                           @click="openPreview($el)" />
            <x-icon-button variant="soft" :href="route('admin.content.edit', $item)" :label="'Edit '.$itemTitle" icon="fas fa-edit" />
            <form method="post" action="{{ route('admin.content.toggle', $item) }}" class="inline">
                @csrf
                @method('PATCH')
                {{-- Green while the row is live, neutral while it is switched off. --}}
                <x-icon-button type="submit"
                               :variant="$item->isActive() ? 'soft-success' : 'muted'"
                               :label="($item->isActive() ? 'Disable ' : 'Enable ').$itemTitle"
                               :icon="$item->isActive() ? 'fas fa-toggle-on' : 'fas fa-toggle-off'" />
            </form>
            {{-- No confirmation: a trashed row can be restored from the Trash view. --}}
            <form method="post" action="{{ route('admin.content.destroy', $item) }}" class="inline">
                @csrf
                @method('DELETE')
                <x-icon-button type="submit" variant="soft-danger" :label="'Move '.$itemTitle.' to trash'" icon="fas fa-trash" />
            </form>
        </div>
    </td>
</tr>
