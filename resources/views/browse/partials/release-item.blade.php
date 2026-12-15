@if(!empty($release->searchname) && !empty($release->guid))
<article class="catalog-release-row" aria-label="{{ $release->searchname }}">
    <div class="catalog-format">
        <a class="catalog-release-name" href="{{ url('/details/'.$release->guid) }}" title="{{ $release->searchname }}">{{ $release->searchname }}</a>
        @if($selectable)
            <input type="checkbox" class="chkRelease form-checkbox h-4 w-4 text-link" name="release[]" value="{{ $release->guid }}"
                   aria-label="Select {{ $release->searchname }}" @change="onCheckboxChange()">
        @endif
        @if($isMovie)
            <strong>{{ \App\Support\MovieReleaseFilters::quality($release->searchname) ?: 'Other' }}</strong>
        @endif
        @if(isset($release->size)){{ formatBytes((int) $release->size) }}@endif
        @if(!empty($release->postdate))<time title="{{ userDate($release->postdate, 'M j, Y H:i') }}">{{ userDateDiffForHumans($release->postdate) }}</time>@endif
    </div>
    <div class="catalog-tools">
        <a class="download-nzb" href="{{ url('/getnzb/'.$release->guid) }}" aria-label="Download NZB" title="Download NZB"><i class="fas fa-download" aria-hidden="true"></i></a>
        <button class="add-to-cart" type="button" data-guid="{{ $release->guid }}" aria-label="Add to basket" title="Add to basket"><i class="icon_cart fas fa-shopping-basket" aria-hidden="true"></i></button>
    </div>
    <details class="catalog-inspect">
        <summary aria-label="More release actions" title="More release actions"><i class="fas fa-ellipsis" aria-hidden="true"></i></summary>
        <div>
            @if(!empty($release->group_name))<span>{{ $release->group_name }}</span>@endif
            @if(isset($release->grabs))<span>{{ number_format($release->grabs) }} grabs</span>@endif
            @if(!empty($release->comments))<span>{{ number_format($release->comments) }} comments</span>@endif
            @if(!empty($release->adddate))Added {{ userDate($release->adddate, 'M j, Y H:i') }}@endif
            <x-release-badges :result="$release">
                @if(!empty($release->id))
                    <x-report-button :release-id="$release->id" variant="button" />
                @endif
            </x-release-badges>
        </div>
    </details>
</article>
@endif
