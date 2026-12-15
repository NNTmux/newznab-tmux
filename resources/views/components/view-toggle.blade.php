@blaze
@props([
    'currentView' => 'list',
    'covgroup' => null,
    'category' => null,
    'categoryId' => null,
    'parentcat' => null,
    'shows' => false
])

@php
    $coverRoute = match ($covgroup) {
        'movies' => 'Movies',
        'console' => 'Console',
        'games' => 'Games',
        'music' => 'Audio',
        'books' => 'Books',
        'xxx' => 'XXX',
        default => null,
    };
    $subcategory = $category && $category !== 'All' && $category !== -1 ? $category : null;
    if ($coverRoute === 'Games') {
        // The games catalog accepts a numeric query parameter only.
        $coverUrl = route('Games', $subcategory && $categoryId ? ['t' => $categoryId] : []);
    } elseif ($coverRoute) {
        $coverUrl = route($coverRoute, ['id' => $subcategory]);
    } elseif ($shows) {
        $coverUrl = route('series');
    }

    if ($currentView === 'covers') {
        $listUrl = route('browse', ['parentCategory' => $parentcat, 'id' => $subcategory] + Arr::except(request()->query(), ['view', 'page']));
    }
@endphp

<div class="inline-flex min-h-11 flex-wrap items-center gap-1 rounded-xl border border-gray-200 bg-white/80 p-1 text-sm shadow-sm dark:border-gray-700 dark:bg-gray-800/80" aria-label="Result view options">
    <span class="hidden px-2 text-xs lg:inline font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">View</span>

    @if($currentView === 'covers')
        {{-- Currently in cover view --}}
        <span class="inline-flex min-h-9 items-center rounded-lg bg-accent px-3 font-semibold text-white shadow-sm">Covers</span>
        <a href="{{ $listUrl }}" class="inline-flex min-h-9 items-center rounded-lg px-2 font-medium text-gray-600 transition hover:bg-gray-100 hover:text-gray-900 dark:text-gray-300 dark:hover:bg-gray-700 dark:hover:text-white">List</a>
    @else
        {{-- Currently in list view --}}
        @isset($coverUrl)
            <a href="{{ $coverUrl }}" class="inline-flex min-h-9 items-center rounded-lg px-2 font-medium text-gray-600 transition hover:bg-gray-100 hover:text-gray-900 dark:text-gray-300 dark:hover:bg-gray-700 dark:hover:text-white"><i class="fas fa-table-cells-large mr-1.5 text-link" aria-hidden="true"></i>Covers</a>
        @endisset
        <span class="inline-flex min-h-9 items-center rounded-lg bg-accent px-3 font-semibold text-white shadow-sm">List</span>

        {{-- Thumbnail toggle in list view - client-side via Alpine --}}
        @isset($coverUrl)
            <button type="button"
               @click="toggleThumbs()"
               class="inline-flex min-h-9 cursor-pointer items-center gap-1.5 rounded-lg px-3 font-medium transition hover:bg-gray-100 dark:hover:bg-gray-700"
               x-bind:class="showThumbs ? 'text-success-700 dark:text-success-300' : 'text-gray-600 dark:text-gray-300'"
               x-bind:aria-pressed="showThumbs"
               x-bind:title="showThumbs ? 'Hide thumbnails' : 'Show thumbnails'">
                <i class="fas fa-image text-xs text-link" aria-hidden="true"></i>
                <span>Thumbnails</span>
            </button>
        @endisset
    @endif
</div>
