@props(['result', 'compact' => false, 'followed' => [], 'following' => false])

@php
    $category = (int) ($result->categories_id ?? 0);
    $isTv = $category >= \App\Models\Category::TV_ROOT && $category <= \App\Models\Category::TV_OTHER;
    $media = $isTv ? 'tv' : 'movie';
    $identifier = $isTv ? ($result->videos_id ?? null) : ($result->imdbid ?? null);
    $tracked = $following || isset($followed[$media.':'.$identifier]);
    $reportedCount = (int) ($result->total_report_count ?? $result->report_count ?? 0);
@endphp

<div @class(['release-row-actions', 'release-row-actions--compact' => $compact]) role="group" aria-label="Release actions">
    <a href="{{ url('/getnzb/' . $result->guid) }}" class="download-nzb release-row-actions__download" title="Download NZB">
        <i class="fa-solid fa-download" aria-hidden="true"></i>
        <span @class(['sr-only' => $compact])>Download</span>
    </a>
    <a href="{{ url('/details/' . $result->guid) }}" class="release-row-actions__details" title="View release details">
        <i class="fa-solid fa-info-circle" aria-hidden="true"></i>
        <span @class(['sr-only' => $compact])>Details</span>
    </a>
    <button type="button" class="add-to-cart release-row-actions__basket" data-guid="{{ $result->guid }}" title="Add to basket">
        <i class="icon_cart fa-solid fa-shopping-basket" aria-hidden="true"></i>
        <span @class(['sr-only' => $compact])>Add to basket</span>
    </button>
    @if($isTv ? (int) $identifier > 0 : imdb_id_is_valid($identifier))
        <a href="{{ route($tracked ? 'watchlist.edit' : 'watchlist.create', [$media, $identifier, 'from' => request()->fullUrl()]) }}"
           class="release-row-actions__movies" title="{{ $tracked ? 'Edit Watchlist' : 'Add to Watchlist' }}">
            <i class="fa-solid {{ $tracked ? 'fa-bookmark' : 'fa-plus' }}" aria-hidden="true"></i>
            <span @class(['sr-only' => $compact])>Watchlist</span>
        </a>
    @endif
    <x-report-button :release-id="$result->id" :reported-count="$reportedCount" :variant="$compact ? 'icon' : 'button'" />
</div>
