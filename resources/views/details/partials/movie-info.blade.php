@if(!empty($movie))
    @php
        $movieId = (string) data_get($movie, 'imdbid');
        $canBrowseMovie = (int) ($release->category->root_categories_id ?? 0) === \App\Models\Category::MOVIE_ROOT
            && ctype_digit($movieId) && imdb_id_is_valid($movieId)
            && auth()->user()?->hasDirectPermission('view movies');
        $movieRows = array_filter([
            'Genre' => data_get($movie, 'genre'),
            'Director' => data_get($movie, 'director'),
            'Cast' => data_get($movie, 'actors'),
        ]);
    @endphp
    <section class="detail-movie" aria-labelledby="movie-info-heading">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 id="movie-info-heading" class="text-xl font-semibold text-fg">
                <i aria-hidden="true" class="fas fa-film mr-1 text-link"></i>
                {{ data_get($movie, 'title') ?: 'Movie information' }}
                @if($year = data_get($movie, 'year'))
                    <span class="text-sm font-normal text-fg-muted">{{ $year }}</span>
                @endif
            </h2>
            @if($canBrowseMovie)
                <x-button :href="route('movie.view', ['imdbid' => $movieId])" variant="soft" size="sm">
                    All movie releases <i aria-hidden="true" class="fas fa-arrow-right"></i>
                </x-button>
            @endif
        </div>

        <div class="flex flex-wrap items-center gap-2 text-xs font-medium empty:hidden">
            @if(is_numeric($rating = data_get($movie, 'rating')))
                <span class="movie-meta-chip movie-meta-chip--rating" title="IMDb rating">
                    <i aria-hidden="true" class="fas fa-star"></i>{{ $rating }}/10
                </span>
            @endif
            <x-rotten-tomatoes-score :score="data_get($movie, 'rtrating')" size="chip" />
            @if($language = data_get($movie, 'language'))
                <span class="movie-meta-chip" title="Language">
                    <i aria-hidden="true" class="fas fa-language"></i>{{ $language }}
                </span>
            @endif
            @if($movieTrailerUrl = data_get($movie, 'trailer_url'))
                <a href="{{ $site->dereferrerLink ?? '' }}{{ $movieTrailerUrl }}" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-9 items-center gap-1.5 text-link hover:underline">
                    <i aria-hidden="true" class="fas fa-circle-play"></i> Watch trailer
                </a>
            @endif
        </div>

        <div class="detail-movie-copy space-y-2 text-sm text-fg">
            @if($tagline = data_get($movie, 'tagline'))
                <p class="italic text-fg-muted">{{ $tagline }}</p>
            @endif
            @if($plot = data_get($movie, 'plot'))
                <p class="leading-6">{{ $plot }}</p>
            @endif
            @if($movieRows !== [])
                <dl class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1">
                    @foreach($movieRows as $rowLabel => $rowValue)
                        <dt class="font-medium text-fg-muted">{{ $rowLabel }}</dt>
                        <dd class="text-fg">{!! $rowValue !!}</dd>
                    @endforeach
                </dl>
            @endif
        </div>
    </section>
@endif
