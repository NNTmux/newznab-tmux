@if(!empty($release->searchname) && !empty($release->guid))
@php
    $quality = \App\Support\MovieReleaseFilters::quality($release->searchname);
@endphp
<article class="movie-release-row" aria-label="{{ $release->searchname }}">
    <div class="movie-format">
        <a class="movie-release-name" href="{{ url('/details/'.$release->guid) }}" title="{{ $release->searchname }}">{{ $release->searchname }}</a>
        <strong>{{ $quality ?: 'Other' }}</strong>
        @if($release->size){{ number_format($release->size / 1073741824, 2) }} GB @endif
        @if($release->postdate)<time title="{{ userDate($release->postdate, 'M j, Y H:i') }}">{{ userDateDiffForHumans($release->postdate) }}</time>@endif
    </div>
    <div class="movie-tools">
        <a class="download-nzb" href="{{ url('/getnzb/'.$release->guid) }}" aria-label="Download NZB" title="Download NZB"><i class="fas fa-download" aria-hidden="true"></i></a>
        <button class="add-to-cart" type="button" data-guid="{{ $release->guid }}" aria-label="Add to basket" title="Add to basket"><i class="icon_cart fas fa-shopping-basket" aria-hidden="true"></i></button>
    </div>
    <details class="movie-inspect">
        <summary aria-label="More release actions" title="More release actions"><i class="fas fa-ellipsis" aria-hidden="true"></i></summary>
        <div>
            @if($release->adddate)Added {{ userDate($release->adddate, 'M j, Y H:i') }}@endif
            <x-release-badges :result="$release">
                <x-report-button :release-id="$release->id" variant="button" />
            </x-release-badges>
        </div>
    </details>
</article>
@endif
