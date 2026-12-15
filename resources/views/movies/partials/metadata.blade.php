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
