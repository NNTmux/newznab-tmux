@php
    $movie = $item->media_type === \App\Enums\WatchlistType::Movie;
    $identifier = $movie ? $item->imdbid : $item->videos_id;
    $name = $item->title ?: ($movie ? 'IMDb tt'.$identifier : 'Series #'.$identifier);
    $details = $movie ? route('movie.view', $identifier) : route('series', $identifier);
    $folder = $movie ? 'movies' : 'tvshows';
    $fallback = asset('assets/images/no-cover.png');
    $cover = ($movie ? $item->cover : $item->image) ? getImageAssetUrl($folder, $identifier.($movie ? '-cover' : ''), $fallback) : $fallback;
    $meta = $movie ? [$item->genre, $item->director ? 'Directed by '.$item->director : null]
                   : [$item->publisher, $item->started ? 'Since '.substr($item->started, 0, 4) : null];
    $targets = [$item->media_type, $identifier, 'from' => request()->fullUrl()];
    $selected = $item->categories ? array_map(fn ($id) => $categories[$id] ?? '#'.$id, explode('|', $item->categories)) : [];
@endphp
<li class="flex flex-col gap-3 p-4 hover:bg-surface-hover sm:flex-row sm:items-center sm:gap-4 sm:px-6">
    <div class="flex min-w-0 flex-1 items-start gap-3">
        <img width="48" height="72" class="aspect-[2/3] w-12 shrink-0 rounded-md object-cover shadow-sm" src="{{ $cover }}"
             data-fallback-src="{{ $fallback }}" loading="lazy" decoding="async" alt="{{ $name }} cover" />
        <div class="min-w-0">
            <a class="wrap-anywhere font-semibold text-link hover:underline" href="{{ $details }}">
                {{ $name }}@if($movie && $item->year) <span class="font-normal text-fg-muted">({{ $item->year }})</span>@endif
            </a>
            <x-badge :tone="$movie ? 'primary' : 'success'" :icon="$movie ? 'fas fa-film' : 'fas fa-tv'">{{ $movie ? 'Movie' : 'TV show' }}</x-badge>
            <p class="truncate text-xs text-fg-muted">{{ implode(' · ', array_filter($meta)) }}</p>
            @if($item->summary)
                <p class="mt-1 hidden text-sm text-fg-muted lg:line-clamp-2">{{ $item->summary }}</p>
            @endif
        </div>
    </div>
    <div class="flex flex-wrap items-center gap-2 text-sm text-fg-muted sm:w-44 sm:flex-col sm:items-start sm:gap-1 lg:w-60">
        <span>{{ $selected ? implode(', ', $selected) : 'All categories' }}</span>
        @if($item->created_at)
            <span class="text-xs">Added {{ userDate($item->created_at, 'M d, Y') }}</span>
        @endif
    </div>
    <div class="flex items-center gap-1 sm:justify-end">
        @if($movie)
            <a href="{{ $site->dereferrerLink }}https://www.imdb.com/title/tt{{ $identifier }}" target="_blank" rel="noopener noreferrer" class="mr-2 text-xs font-medium text-link hover:underline">IMDb</a>
        @endif
        <x-icon-button size="sm" icon="fa-solid fa-pen" :label="'Edit categories for '.$name" :href="route('watchlist.edit', $targets)" />
        <form method="POST" action="{{ route('watchlist.destroy', $targets) }}" x-data="confirmForm" @submit.prevent="submit()"
              data-title="Remove from Watchlist" data-message="Stop tracking {{ $name }}?" data-confirm-text="Remove" data-type="danger">
            @csrf
            <x-icon-button type="submit" size="sm" icon="fa-solid fa-trash" :label="'Remove '.$name.' from Watchlist'" class="text-danger-600 dark:text-danger-400" />
        </form>
    </div>
</li>
