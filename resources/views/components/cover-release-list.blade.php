@props(['releases', 'totalReleases', 'movieUrl' => null])

<div class="catalog-releases">
    <div class="catalog-release-heading">
        <span>Latest releases</span>
        @if($movieUrl)
            <a href="{{ $movieUrl }}#releases">View {{ $totalReleases > 1 ? 'all ' : '' }}{{ number_format($totalReleases) }} {{ Str::plural('release', $totalReleases) }} →</a>
        @elseif($totalReleases > count($releases))
            <span class="text-fg-muted">Showing {{ count($releases) }} of {{ number_format($totalReleases) }}</span>
        @endif
    </div>
    @forelse($releases as $release)
        @include('browse.partials.release-item', ['isMovie' => (bool) $movieUrl, 'selectable' => true])
    @empty
        <p class="pb-3 text-sm text-fg-muted">No releases available</p>
    @endforelse
</div>
