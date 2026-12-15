@props([
    'results',
    'showThumbs' => false,
    'dateField' => 'adddate',
    'showTopPagination' => false,
    'showBottomPagination' => true,
    'ordering' => null,
])

@php
    $hasPaginatorLinks = is_object($results) && method_exists($results, 'links') && $results->hasPages();
    $shouldShowThumbs = filter_var($showThumbs, FILTER_VALIDATE_BOOL);
@endphp

<form
    id="nzb_multi_operations_form"
    class="release-selection"
    method="get"
    x-data="releaseMultiOps"
    @if($shouldShowThumbs) data-show-thumbs="{{ request()->query('thumbs', '0') === '1' ? '1' : '0' }}" @endif
>
    <div class="release-results-toolbar surface-panel-alt flex flex-wrap items-center justify-between gap-3 rounded-t-xl border-b border-line p-3">
        @if(isset($summary) || $hasPaginatorLinks)
            <div class="min-w-0 text-sm text-fg-muted">
                @isset($summary)
                    {{ $summary }}
                @else
                    Showing <span class="font-semibold tabular-nums text-fg">{{ number_format($results->firstItem()) }}–{{ number_format($results->lastItem()) }}</span>
                    of <span class="font-semibold tabular-nums text-fg">{{ number_format($results->total()) }}</span> releases
                @endisset
            </div>
        @endif

        @isset($beforeActions)
            <div class="flex min-w-0 flex-wrap items-center gap-2">
                {{ $beforeActions }}
            </div>
        @endisset

        <div class="release-results-toolbar__filters ml-auto flex min-w-0 flex-wrap items-center justify-end gap-2">
            @isset($toolbarRight)
                {{ $toolbarRight }}
            @endisset
            <x-sort-dropdown :ordering="$ordering" />
        </div>
    </div>

    @if($showTopPagination && $hasPaginatorLinks)
        <div @class(['px-4 py-3 sm:px-6 surface-panel-alt border-b', 'hidden md:block' => $showBottomPagination])>
            {{ $results->links() }}
        </div>
    @endif

    <x-release-results :results="$results" :show-thumbs="$shouldShowThumbs" :date-field="$dateField" />

    @if($showBottomPagination && $hasPaginatorLinks)
        <div class="px-4 py-3 sm:px-6 surface-panel-alt border-t">
            {{ $results->appends(request()->query())->links() }}
        </div>
    @endif
    <x-release-bulk-actions />
</form>
