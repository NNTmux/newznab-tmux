<div class="movie-sources">
    @foreach(['IMDb' => ['imdbid', 'https://www.imdb.com/title/tt'], 'TMDb' => ['tmdbid', 'https://www.themoviedb.org/movie/'], 'Trakt' => ['traktid', 'https://trakt.tv/movies/']] as $label => [$field, $base])
        @if(!empty($info->$field))
            <a href="{{ ($site->dereferrerLink ?? '').$base.$info->$field }}" target="_blank" rel="noopener noreferrer" aria-label="{{ $label }} (opens in a new tab)">{{ $label }} ↗</a>
        @endif
    @endforeach
</div>
