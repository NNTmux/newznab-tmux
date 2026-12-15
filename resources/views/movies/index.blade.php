@extends('layouts.main')

@push('modals')
    @include('partials.release-modals')
@endpush

@section('content')
@php
    $layout = (int) ($movie_layout ?? 2) === 1 ? 1 : 2;
    $query = $catalogQuery ?? [];
    $labels = ['title' => 'Title', 'genre' => 'Genre', 'year' => 'Year', 'rating' => 'Rating', 'actors' => 'Cast', 'director' => 'Director'];
    $sorts = \App\Support\Navigation\ListFilters::sortOptions($ordering);
@endphp
<div class="movie-catalog space-y-4" x-data="moviesPage" data-movie-layout="{{ $layout }}">
    <x-page-header title="Movies" icon="fas fa-clapperboard" eyebrow="" :compact-title="true">
        <x-slot:actions>
            <a href="{{ route('trending-movies') }}" class="workspace-hero__action workspace-hero__action--accent">
                <i class="fas fa-fire" aria-hidden="true"></i> Trending
            </a>
            <a href="{{ route('mymovies') }}" class="workspace-hero__action">
                <i class="fas fa-bookmark" aria-hidden="true"></i> My Movies
            </a>
        </x-slot:actions>
    </x-page-header>

    <section class="surface-panel rounded-xl border border-line p-3">
        <form method="get" action="{{ route('Movies') }}" aria-label="Movie filters" class="movie-controls">
            <div class="movie-title-search relative">
                <label for="title" class="sr-only">Movie title</label>
                <span class="pointer-events-none absolute inset-y-0 left-0 flex w-10 items-center justify-center text-fg-muted">
                    <i class="fas fa-magnifying-glass" aria-hidden="true"></i>
                </span>
                <input type="search" id="title" name="title" value="{{ $title ?? '' }}" placeholder="Search movies" class="movie-filter-control pl-10">
            </div>
            <div class="movie-facets">
                <label for="genre" class="sr-only">Genre</label>
                <select id="genre" name="genre" class="movie-filter-control">
                    <option value="">All genres</option>
                    @foreach(array_unique([...$genres, ...(!empty($genre) ? [$genre] : [])]) as $option)
                        <option @selected(($genre ?? '') === $option)>{{ $option }}</option>
                    @endforeach
                </select>
                <label for="year" class="sr-only">Release year</label>
                <select id="year" name="year" class="movie-filter-control">
                    <option value="">Year</option>
                    @foreach(array_unique([...$years, ...(!empty($year) ? [$year] : [])]) as $option)
                        <option @selected((int) ($year ?? 0) === (int) $option)>{{ $option }}</option>
                    @endforeach
                </select>
                <label for="rating" class="sr-only">Minimum rating</label>
                <select id="rating" name="rating" class="movie-filter-control">
                    <option value="">Rating</option>
                    @foreach($ratings as $option)
                        <option value="{{ $option }}" @selected((int) ($rating ?? 0) === $option)>{{ $option }}+ stars</option>
                    @endforeach
                </select>
            </div>
            <button class="movie-button movie-button--primary movie-submit" type="submit">Search</button>
            <details class="movie-advanced" @if(!empty($actors) || !empty($director)) open @endif>
                <summary class="movie-button"><i class="fas fa-sliders" aria-hidden="true"></i> More filters</summary>
                <div class="grid gap-2 pt-2 sm:grid-cols-2">
                    <label>Cast<input name="actors" class="movie-filter-control" value="{{ $actors ?? '' }}" placeholder="Actor name"></label>
                    <label>Director<input name="director" class="movie-filter-control" value="{{ $director ?? '' }}" placeholder="Director name"></label>
                </div>
            </details>
            <div class="movie-sort">
                <select aria-label="Movie category" name="t" class="movie-filter-control" @change="applyFilters">
                    <option value="">All movies</option>
                    @foreach($catlist as $cat)
                        <option value="{{ $cat['id'] }}" @selected($category == $cat['id'])>{{ $cat['title'] }}</option>
                    @endforeach
                </select>
                <select aria-label="Sort movies" name="ob" class="movie-filter-control" @change="applyFilters">
                    <option value="">Recently posted</option>
                    @foreach($sorts as $key => $sort)
                        <option value="{{ $key }}" @selected(($query['ob'] ?? '') === $key)>{{ $sort['label'] }}</option>
                    @endforeach
                </select>
            </div>
        </form>
        <details class="movie-quick-search mt-2 text-sm">
            <summary class="cursor-pointer text-fg-muted">Search individual releases</summary>
            <x-inline-search placeholder="Search release names…" :category="$category" />
        </details>
        @if(!empty($filters))
            <div class="mt-3 flex flex-wrap items-center gap-2 text-sm">
                @foreach($filters as $key => $value)
                    <a class="movie-filter-chip break-all" href="{{ route('Movies', array_diff_key($query, [$key => true])) }}" aria-label="Remove {{ $labels[$key] }} filter">
                        {{ $labels[$key] }} · {{ $value }}{{ $key === 'rating' ? '+' : '' }} <i class="fas fa-xmark" aria-hidden="true"></i>
                    </a>
                @endforeach
                <a href="{{ route('Movies', array_diff_key($query, $filters)) }}" class="text-link">Clear filters</a>
            </div>
        @endif
    </section>

    <div class="flex flex-wrap items-center gap-2 text-sm">
        <h2 class="mr-auto font-semibold text-fg">{{ number_format($results->total()) }} {{ Str::plural('movie', $results->total()) }}</h2>
        <button type="button" @click="toggleLayout()" class="movie-button movie-layout"
                :aria-label="layout === 1 ? 'Switch to two-column movie grid' : 'Switch to one-column movie list'">
            <i :class="layoutIcon" aria-hidden="true"></i><span x-text="layoutLabel">{{ $layout === 1 ? 'Comfortable list' : 'Compact grid' }}</span>
        </button>
        <a class="movie-button" href="{{ url('/browse/Movies'.($categorytitle ? '/'.rawurlencode($categorytitle) : '')) }}">
            <i class="fas fa-table-list" aria-hidden="true"></i> Release table
        </a>
    </div>
    @if($results->isNotEmpty())
        <div id="moviesGrid" class="movies-grid" data-layout="{{ $layout }}" :data-layout="layout">
            @foreach($results as $result)
                @include('movies.partials.movie-card', ['leading' => $loop->first])
            @endforeach
        </div>
        {{ $results->links() }}
    @else
        <x-empty-state icon="fas fa-film" title="No movies found" message="Try a different title, category or rating."
                       :action-url="route('Movies')" action-label="Show all movies" />
    @endif
</div>
@endsection
