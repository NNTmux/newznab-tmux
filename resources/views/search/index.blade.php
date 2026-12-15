@extends('layouts.main')

@push('modals')
    @include('partials.release-modals')
@endpush

@section('content')
@php
    $searched = $results !== null;
    $mode = $advanced ? ['search_type' => 'adv'] : [];
    $query = array_filter($filters + $mode + ['t' => $selectedCategory, 'ob' => $orderBy], fn ($value) => $value !== '');
    $baseQuery = array_intersect_key($query, array_flip(['search', 't', 'ob']));
    $appliedFilters = array_diff_key($query, $baseQuery, $mode);
@endphp
<div class="release-browser space-y-4">
    <x-page-header title="Search releases" eyebrow="" icon="fas fa-magnifying-glass" :compact-title="true">
        @if($searched)
            <x-slot:stats>
                <a href="#search-results" class="workspace-hero__stat hover:underline">
                    <span class="sr-only">Jump to</span>
                    {{ number_format($results->total()) }} {{ Str::plural('result', $results->total()) }}
                    <i class="fas fa-arrow-down" aria-hidden="true"></i>
                </a>
            </x-slot:stats>
        @endif
    </x-page-header>

    <form method="get" action="{{ route('search') }}" id="searchForm" role="search" aria-label="Release search"
          class="surface-panel rounded-xl border border-line p-3 text-sm shadow-sm sm:p-4">
        @if($orderBy !== '')
            <input type="hidden" name="ob" value="{{ $orderBy }}">
        @endif
        <div class="release-search-bar">
            <div class="relative min-w-0">
                <label for="search" class="sr-only">Release name</label>
                <i class="fas fa-magnifying-glass pointer-events-none absolute top-1/2 left-3.5 -translate-y-1/2 text-link" aria-hidden="true"></i>
                <x-input type="search" id="search" name="search" :value="$filters['search']"
                         class="ps-10" placeholder="Search by release name…" autocomplete="off"
                         :data-autocomplete="$autocompleteEnabled ? 'true' : 'false'" />
                <div id="autocomplete-dropdown" class="absolute z-50 mt-1 hidden max-h-64 w-full overflow-y-auto rounded-xl border border-line bg-surface wrap-anywhere shadow-lg"></div>
            </div>
            <label for="category" class="sr-only">Category</label>
            <x-select id="category" name="t" class="min-w-0">
                <option value="">All categories</option>
                @if(str_contains($selectedCategory, ','))
                    <option value="{{ $selectedCategory }}" selected>Categories {{ $selectedCategory }}</option>
                @endif
                @foreach($parentcatlist ?? [] as $parent)
                    <option value="{{ $parent['id'] }}" class="font-semibold" @selected((string) $parent['id'] === $selectedCategory)>{{ $parent['title'] }}</option>
                    @foreach($parent['categories'] as $child)
                        <option value="{{ $child['id'] }}" @selected((string) $child['id'] === $selectedCategory)>{{ $parent['title'] }} › {{ $child['title'] }}</option>
                    @endforeach
                @endforeach
            </x-select>
            <a id="search-mode" href="{{ route('search', $advanced ? $baseQuery : $baseQuery + ['search_type' => 'adv']) }}"
               aria-controls="advanced-filters" aria-expanded="{{ $advanced ? 'true' : 'false' }}"
               class="group inline-flex min-h-11 items-center justify-center gap-2 rounded-control border border-line px-3 font-semibold transition hover:bg-surface-hover aria-expanded:border-primary-500 aria-expanded:text-link">
                <i class="fas fa-sliders text-link" aria-hidden="true"></i> Advanced
                <i class="fas fa-chevron-down text-xs transition-transform group-aria-expanded:rotate-180" aria-hidden="true"></i>
            </a>
            @include('search.advanced')
            <x-button type="submit" icon="fas fa-search">Search</x-button>
            <x-button id="search-clear" :href="route('search', $mode)" variant="ghost" icon="fas fa-rotate-left">Clear</x-button>
        </div>

        @if($filterError)
            <p class="mt-3 flex items-center gap-2 text-danger-700 dark:text-danger-300" role="alert">
                <i aria-hidden="true" class="fas fa-circle-exclamation"></i>{{ $filterError }}
            </p>
        @elseif($spellSuggestion)
            <p class="mt-3 text-fg-muted wrap-anywhere">
                Did you mean <a href="{{ route('search', ['search' => $spellSuggestion] + $query) }}" class="font-semibold text-link hover:underline">{{ $spellSuggestion }}</a>?
            </p>
        @endif
    </form>

    @if($searched && $results->count())
        <div id="search-results" tabindex="-1" class="surface-panel scroll-mt-3 rounded-xl border border-line shadow-sm">
            <x-release-results-panel :results="$results" :ordering="$ordering" :show-top-pagination="true">
                <x-slot:summary>
                    <div class="flex flex-wrap items-center gap-2">
                        @if($filters['search'] !== '')
                            <span class="min-w-0 wrap-anywhere">Results for <strong class="text-fg">{{ Str::limit($filters['search'], 60) }}</strong></span>
                        @endif
                        @foreach($appliedFilters as $key => $value)
                            @php
                                $label = match ($key) {
                                    'searchadvsubject' => 'Subject',
                                    'searchadvfilename' => 'Filename',
                                    'searchadvposter' => 'Poster',
                                    'group' => 'Group',
                                    'minage' => 'Min days',
                                    'maxage' => 'Max days',
                                    'minsize' => 'Min MB',
                                    'maxsize' => 'Max MB',
                                };
                            @endphp
                            <a class="catalog-filter-chip min-h-9 max-w-full hover:underline"
                               href="{{ route('search', \Illuminate\Support\Arr::except($query, [$key])) }}" aria-label="Remove {{ $label }} filter">
                                <span class="truncate">{{ $label }} · {{ $value }}</span>
                                <i class="fas fa-xmark ml-1" aria-hidden="true"></i>
                            </a>
                        @endforeach
                    </div>
                </x-slot:summary>
            </x-release-results-panel>
        </div>
    @elseif($searched)
        <div id="search-results" tabindex="-1" class="surface-panel scroll-mt-3 rounded-xl border border-line">
            @if($results->currentPage() > 1)
                <x-empty-state title="No releases on this page" message="The results may have changed."
                               :action-url="route('search', $query)" action-label="Return to first page" />
            @elseif($filters['search'] !== '' && ($selectedCategory !== '' || $appliedFilters !== []))
                <x-empty-state title="No matching releases" message="Try the release name across all categories without additional filters."
                               :action-url="route('search', ['search' => $filters['search']])" action-label="Search without filters" />
            @else
                <x-empty-state title="No matching releases" message="Try fewer words, check the spelling or adjust your filters."
                               :action-url="url('/browse/All')" action-label="Browse all releases" action-icon="fas fa-compass" />
            @endif
        </div>
    @elseif(!$filterError)
        <div class="flex flex-wrap items-center gap-2 px-1 text-sm text-fg-muted">
            <span class="mr-1">Try a search</span>
            @foreach(['2160p', 'WEB-DL', 'S01E01', 'FLAC', 'EPUB'] as $term)
                <a class="catalog-filter-chip min-h-9 hover:underline" href="{{ route('search', ['search' => $term] + $query) }}">{{ $term }}</a>
            @endforeach
            <a href="{{ url('/browse/All') }}" class="ml-auto inline-flex min-h-10 items-center gap-2 font-medium text-link hover:underline">
                Browse all releases <i class="fas fa-arrow-right" aria-hidden="true"></i>
            </a>
        </div>
    @endif
</div>
@endsection
