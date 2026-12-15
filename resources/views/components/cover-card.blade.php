@props(['result', 'type', 'leading' => false, 'genres' => [], 'site' => null])

@php
    $movieUrl = $type === 'movies' ? route('movie.view', ['imdbid' => $result->imdbid]) : null;
    $latest = $result->releases[0] ?? null;
    $itemUrl = $movieUrl ?? (!empty($latest->guid) ? url('/details/'.$latest->guid) : null);
    $fallback = asset('assets/images/no-cover.png');
    $cover = $movieUrl ? $result->cover : getImageAssetUrl($type, (string) $result->id, $fallback);
    $srcset = $movieUrl ? app(\App\Services\ReleaseImageService::class)->moviePosterSrcset((string) $result->imdbid) : null;
    $year = ($result->year ?? null) ?: (int) substr((string) ($result->publishdate ?? $result->releasedate ?? ''), 0, 4);
@endphp
<article class="catalog-card surface-panel">
    <div class="catalog-summary">
        <a @if($itemUrl) href="{{ $itemUrl }}" aria-label="View {{ $result->title }}" @endif>
            <img class="catalog-cover" src="{{ $cover }}" alt="{{ $result->title }} cover" data-fallback-src="{{ $fallback }}"
                 @if($srcset) srcset="{{ $srcset }}" sizes="(max-width: 639px) 96px, 144px" @endif
                 width="320" height="{{ $type === 'music' ? 320 : 480 }}" @if($leading) fetchpriority="high" @else loading="lazy" @endif decoding="async">
        </a>
        <div class="min-w-0">
            <h3><a @if($itemUrl) href="{{ $itemUrl }}" @endif>{{ $result->title }}</a> @if($year)<span>{{ $year }}</span>@endif</h3>
            @if($movieUrl)
                @include('movies.partials.metadata')
            @else
                @php
                    $byline = $result->author ?? $result->artist ?? $result->platform ?? null;
                    // Console supplies a joined genre. Other catalogs already have the filter map.
                    $genre = $type === 'console' ? ($result->genre ?? '') : ($genres[$result->genres_id ?? ''] ?? '');
                    $description = strip_tags($result->overview ?? $result->review ?? '');
                @endphp
                @if($byline)<p class="mt-1 font-semibold text-link">{{ $byline }}</p>@endif
                @if($genre || !empty($result->esrb))
                    <div class="movie-scores">
                        @if($genre)<span class="movie-meta-chip">{{ $genre }}</span>@endif
                        @if(!empty($result->esrb))<span class="movie-meta-chip">{{ $result->esrb }}</span>@endif
                    </div>
                @endif
                @if(!empty($result->publisher))<p class="mt-2 text-xs text-fg-muted">{{ $result->publisher }}</p>@endif
                @if($description)<p class="mt-2 line-clamp-3 text-fg-muted">{{ Str::limit($description, 220) }}</p>@endif
                @if(Str::startsWith($result->url ?? '', ['https://', 'http://']))
                    <a class="mt-2 inline-flex items-center gap-1 text-xs" href="{{ ($site->dereferrerLink ?? '').$result->url }}" target="_blank" rel="noopener noreferrer">
                        More info <i class="fas fa-arrow-up-right-from-square" aria-hidden="true"></i><span class="sr-only">(opens in a new tab)</span>
                    </a>
                @endif
            @endif
        </div>
    </div>
    <x-cover-release-list :releases="$result->releases" :total-releases="$result->total_releases" :movie-url="$movieUrl" />
</article>
