@extends('layouts.main')

@push('modals')
    @include('partials.release-modals')
@endpush

@section('content')
@php
    $srcset = app(\App\Services\ReleaseImageService::class)->moviePosterSrcset((string) $movie['imdbid']);
    $movieUrl = route('movie.view', ['imdbid' => $movie['imdbid']]);
@endphp
<div class="movie-detail-page space-y-5">
    <x-page-header :title="$movie['title'].(!empty($movie['year']) ? ' ('.$movie['year'].')' : '')" eyebrow="" :compact-title="true">
        <x-slot:actions>
            <a class="workspace-hero__action whitespace-nowrap" href="{{ route('Movies') }}">← Movies</a>
        </x-slot:actions>
    </x-page-header>
    <article class="surface-panel rounded-xl border border-line p-4 sm:p-5">
        <div class="movie-detail-summary grid gap-4 sm:grid-cols-[12rem_minmax(0,1fr)] lg:grid-cols-[15rem_minmax(0,1fr)]">
            <img src="{{ $movie['cover'] }}" alt="{{ $movie['title'] }} poster" class="movie-detail-poster catalog-cover"
                 @if($srcset) srcset="{{ $srcset }}" sizes="(min-width: 1024px) 240px, (min-width: 640px) 192px, 96px" @endif
                 width="320" height="480" fetchpriority="high" decoding="async">
            <div class="min-w-0">
                <div class="my-2 flex flex-wrap items-center gap-3">
                    @if(is_numeric($movie['rating'] ?? null))
                        <span class="font-semibold text-fg"><i class="fas fa-star text-warning-500" aria-hidden="true"></i> {{ $movie['rating'] }}/10</span>
                    @endif
                    <x-rotten-tomatoes-score :score="$movie['rtrating'] ?? null" />
                </div>
                <div class="movie-genres">{!! $movie['genre'] ?? '' !!}</div>
                @if(!empty($movie['tagline']))<p class="italic text-fg-muted">{{ $movie['tagline'] }}</p>@endif
            </div>
            <div class="movie-description space-y-3 text-sm leading-relaxed">
                <div class="flex flex-wrap gap-2">
                    <a class="catalog-button catalog-button--primary" href="#releases">View releases ↓</a>
                    <!-- Trailer -->
                    @if(!empty($movie['trailer_url'] ?? null))
                        <a href="{{ $site->dereferrerLink }}{{ $movie['trailer_url'] }}" target="_blank" rel="noopener noreferrer" class="catalog-button">
                            <i aria-hidden="true" class="fas fa-circle-play"></i> Watch Trailer
                        </a>
                    @endif
                    @auth
                        <a class="catalog-button" href="{{ route(!empty($following) ? 'watchlist.edit' : 'watchlist.create', ['movie', $movie['imdbid'], 'from' => request()->fullUrl()]) }}">
                            <i class="fas fa-bookmark" aria-hidden="true"></i> {{ !empty($following) ? 'Edit Watchlist' : 'Add to Watchlist' }}
                        </a>
                        @if(!empty($following))
                            <form method="POST" action="{{ route('watchlist.destroy', ['movie', $movie['imdbid'], 'from' => request()->fullUrl()]) }}"
                                  x-data="confirmForm" @submit.prevent="submit()" data-title="Remove movie" data-message="Stop tracking this movie?" data-confirm-text="Remove" data-type="danger">
                                @csrf
                                <button type="submit" class="catalog-button">Remove from Watchlist</button>
                            </form>
                        @endif
                    @endauth
                </div>
                @if(!empty($movie['plot']))<p>{{ $movie['plot'] }}</p>@endif
                <dl class="text-fg-muted">
                    @if(!empty($movie['director']))<dt>Director</dt><dd>{!! $movie['director'] !!}</dd>@endif
                    @if(!empty($movie['actors']))<dt>Cast</dt><dd>{!! $movie['actors'] !!}</dd>@endif
                    @if(!empty($movie['language']))<dt>Language</dt><dd>{{ $movie['language'] }}</dd>@endif
                </dl>
                @include('movies.partials.sources', ['info' => (object) $movie])
            </div>
        </div>
    </article>

    <section id="releases" aria-labelledby="release-heading" class="scroll-mt-4">
        <h2 id="release-heading" class="mb-3 text-xl font-semibold text-fg">Releases <span class="text-fg-muted">{{ number_format($releases->total()) }}</span></h2>
        <form class="movie-release-filters mb-3" method="get" action="{{ $movieUrl }}#releases" aria-label="Filter releases">
            <input class="catalog-filter-control" type="search" name="q" value="{{ $releaseFilters->q }}" placeholder="Search release names" maxlength="255" aria-label="Release name">
            <select class="catalog-filter-control" name="resolution" aria-label="Resolution">
                <option value="">All resolutions</option>
                @foreach($releaseFilters::RESOLUTIONS as $key => $label)
                    <option value="{{ $key }}" @selected($releaseFilters->resolution === $key)>{{ $label }}</option>
                @endforeach
            </select>
            <select class="catalog-filter-control" name="source" aria-label="Source">
                <option value="">All sources</option>
                @foreach($releaseFilters::SOURCES as $key => $label)
                    <option value="{{ $key }}" @selected($releaseFilters->source === $key)>{{ $label }}</option>
                @endforeach
            </select>
            <select class="catalog-filter-control" name="sort" aria-label="Sort releases">
                @foreach($releaseFilters::SORTS as $key => $label)
                    <option value="{{ $key }}" @selected($releaseFilters->sort === $key)>{{ $label }}</option>
                @endforeach
            </select>
            <button type="submit" class="catalog-button catalog-button--primary">Apply</button>
            @if($releaseFilters->q !== '' || $releaseFilters->resolution !== '' || $releaseFilters->source !== '' || $releaseFilters->sort !== 'posted_desc')
                <a href="{{ $movieUrl }}#releases" class="catalog-button">Reset</a>
            @endif
        </form>
        @if($releases->isNotEmpty())
            <div class="surface-panel rounded-xl border border-line px-3">
                @foreach($releases as $release)
                    @include('browse.partials.release-item', ['isMovie' => true, 'selectable' => false])
                @endforeach
            </div>
            <div class="mt-4">{{ $releases->links() }}</div>
        @else
            <x-empty-state icon="fas fa-inbox" title="No releases found" message="No visible releases match this selection." />
        @endif
    </section>
</div>
@endsection
