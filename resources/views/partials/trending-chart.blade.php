{{--
    A trending chart: time range switcher, ranked poster grid and how the ranking works.
    Shared by movies/trending and series/trending.

    $titles      Collection<int, \App\Services\Trending\DTO\TrendingTitle>
    $range       \App\Enums\TrendingRange currently shown
    $routeName   named route of the page, for the range links
    $noun        what the chart lists, e.g. "movies"
    $browseUrl, $browseLabel, $browseIcon   where the empty state sends the viewer
--}}
@php
    $noCover = asset('assets/images/no-cover.png');
@endphp

<div class="surface-panel overflow-hidden rounded-xl shadow-sm">
    <div class="flex flex-col gap-2 border-b border-line px-4 py-3 sm:flex-row sm:items-center sm:justify-between sm:px-6">
        <nav aria-label="Time range" class="flex flex-wrap gap-1">
            @foreach(\App\Enums\TrendingRange::cases() as $option)
                <a href="{{ route($routeName, $option === \App\Enums\TrendingRange::Day ? [] : ['range' => $option->value]) }}"
                   @if($option === $range) aria-current="page" @endif
                   @class([
                       'inline-flex h-8 items-center justify-center rounded-control px-3 text-sm font-semibold transition',
                       'bg-accent text-on-accent' => $option === $range,
                       'text-fg-muted hover:bg-surface-hover hover:text-fg' => $option !== $range,
                   ])>{{ $option->label() }}</a>
            @endforeach
        </nav>
        <p class="text-sm text-fg-muted"><i class="fas fa-users mr-1" aria-hidden="true"></i>Ranked by users who grabbed each title</p>
    </div>

    @if($titles->isNotEmpty())
        <ol class="grid grid-cols-2 gap-4 p-4 sm:grid-cols-3 sm:p-6 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6">
            @foreach($titles as $title)
                @php
                    $titleUrl = $title->type === \App\Enums\TrendingMediaType::Movie
                        ? route('movie.view', ['imdbid' => $title->imdbId])
                        : route('series', ['id' => $title->mediaId]);
                    $details = array_filter([$title->year, $title->country]);
                @endphp
                <li class="trending-title min-w-0">
                    <a href="{{ $titleUrl }}" class="group block rounded-lg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 focus-visible:ring-offset-2">
                        <div class="relative overflow-hidden rounded-lg border border-line shadow-sm transition-shadow duration-200 group-hover:shadow-lg">
                            <img src="{{ $title->coverPath !== null ? url('/covers/'.$title->coverPath) : $noCover }}"
                                 alt="{{ $title->title }} poster"
                                 width="320"
                                 height="480"
                                 class="aspect-2/3 w-full object-cover"
                                 loading="lazy"
                                 decoding="async"
                                 data-fallback-src="{{ $noCover }}">
                            <span @class([
                                'absolute left-2 top-2 inline-flex h-8 min-w-8 items-center justify-center rounded-full px-2 text-sm font-bold text-white shadow-lg',
                                'bg-linear-to-br from-warning-400 to-warning-600' => $title->rank <= 3,
                                'bg-gray-900/80' => $title->rank > 3,
                            ])><span class="sr-only">Rank </span>#{{ $title->rank }}</span>
                            <span class="absolute bottom-2 right-2 inline-flex items-center gap-1 rounded-full bg-gray-900/80 px-2 py-0.5 text-xs font-semibold text-white shadow"
                                  title="Grabbed by {{ number_format($title->users) }} {{ Str::plural('user', $title->users) }}">
                                <i class="fas fa-users" aria-hidden="true"></i>{{ number_format($title->users) }}<span class="sr-only"> {{ Str::plural('user', $title->users) }}</span>
                            </span>
                        </div>
                        {{-- Not a heading: app.css enlarges every h2/h3 on small screens, which would clip titles. --}}
                        <p class="mt-2 line-clamp-2 text-sm font-semibold text-fg transition group-hover:text-link" title="{{ $title->title }}">{{ $title->title }}</p>
                    </a>
                    @if($details !== [] || $title->rating !== null)
                        <p class="mt-0.5 flex flex-wrap items-center gap-x-2 text-xs text-fg-muted">
                            @if($details !== [])
                                <span>{{ implode(' · ', $details) }}</span>
                            @endif
                            @if($title->rating !== null)
                                <span class="inline-flex items-center gap-1 text-warning-600 dark:text-warning-400">
                                    <i class="fas fa-star" aria-hidden="true"></i>{{ $title->rating }}<span class="sr-only"> out of 10</span>
                                </span>
                            @endif
                        </p>
                    @endif
                </li>
            @endforeach
        </ol>
    @else
        <x-empty-state
            icon="fas fa-chart-line"
            :title="'No trending '.$noun.' yet'"
            :message="'Nothing was grabbed in the last '.$range->label().'.'"
            :action-url="$browseUrl"
            :action-label="$browseLabel"
            :action-icon="$browseIcon"
        />
    @endif

    <div class="surface-panel-alt flex items-start gap-3 border-t px-4 py-4 sm:px-6">
        <i class="fas fa-info-circle mt-0.5 text-primary-500" aria-hidden="true"></i>
        <p class="text-sm text-fg-muted">
            The chart ranks {{ $noun }} by how many users grabbed them, not by how many files were downloaded: a user counts once per title per day.
            The 24 hours chart follows the latest downloads; the 7 and 30 days charts add up each day's count and update hourly.
        </p>
    </div>
</div>
