@php
    $movieUrl = route('movie.view', ['imdbid' => $result->imdbid]);
    $srcset = app(\App\Services\ReleaseImageService::class)->moviePosterSrcset((string) $result->imdbid);
    $count = (int) $result->total_releases;
@endphp
<article class="movie-card surface-panel">
    <div class="movie-summary">
        <a href="{{ $movieUrl }}" aria-label="View {{ $result->title }}">
            <img class="movie-cover" src="{{ $result->cover }}" alt="{{ $result->title }} poster"
                 @if($srcset) srcset="{{ $srcset }}" sizes="(max-width: 639px) 96px, 144px" @endif
                 width="320" height="480" @if($leading ?? false) fetchpriority="high" @else loading="lazy" @endif decoding="async">
        </a>
        <div class="min-w-0">
            <h3><a href="{{ $movieUrl }}">{{ $result->title }}</a> <span>{{ $result->year }}</span></h3>
            <div class="movie-scores">
                @if(is_numeric($result->rating))
                    <span class="movie-meta-chip movie-meta-chip--rating" aria-label="Rating {{ $result->rating }} out of 10">★ {{ $result->rating }}</span>
                @endif
                <x-rotten-tomatoes-score :score="$result->rtrating ?? null" size="chip" />
            </div>
            <div class="movie-genres">{!! $result->genre !!}</div>
            @if($result->plot)
                <p class="line-clamp-2 text-fg-muted">{{ Str::limit($result->plot, 150) }}</p>
            @endif
            <details class="movie-credits">
                <summary>Credits &amp; links</summary>
                @if($result->director)<p>Director · {!! $result->director !!}</p>@endif
                @if($result->actors)<p>Cast · {!! $result->actors !!}</p>@endif
                @include('movies.partials.sources', ['info' => $result])
            </details>
        </div>
    </div>
    <div class="movie-releases">
        <div class="movie-release-heading">
            <span>Latest releases</span>
            <a href="{{ $movieUrl }}#releases">View {{ $count > 1 ? 'all ' : '' }}{{ number_format($count) }} {{ Str::plural('release', $count) }} →</a>
        </div>
        @foreach($result->releases as $release)
            @include('movies.partials.release-item')
        @endforeach
    </div>
</article>
