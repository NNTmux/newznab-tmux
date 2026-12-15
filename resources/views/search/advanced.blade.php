<fieldset id="advanced-filters" class="my-1 min-w-0 border-t border-line pt-3" @disabled(!$advanced) @if(!$advanced) hidden @endif>
    <legend class="sr-only">Advanced search</legend>
    <input type="hidden" name="search_type" value="adv">
    <p class="mb-3 text-sm text-fg-muted">Enter a release name, subject, filename or poster. Other filters are optional.</p>
    <div class="release-search-filters">
        @foreach([
            'searchadvsubject' => ['Original subject', 'fa-envelope', 'Words in the Usenet subject'],
            'searchadvfilename' => ['Filename', 'fa-file', 'e.g. episode.mkv'],
            'searchadvposter' => ['Poster', 'fa-user', 'Name or email address'],
            'group' => ['Usenet group', 'fa-layer-group', 'e.g. alt.binaries.teevee'],
        ] as $key => [$label, $icon, $placeholder])
            <div class="min-w-0">
                <label for="{{ $key }}" class="mb-1.5 flex items-center gap-2 font-semibold">
                    <i class="fas {{ $icon }} text-link" aria-hidden="true"></i>{{ $label }}
                </label>
                <x-input :id="$key" :name="$key" :value="$filters[$key]" :placeholder="$placeholder" />
            </div>
        @endforeach
        @foreach(['age' => ['Age', 'days', 'fa-clock'], 'size' => ['Size', 'MB', 'fa-hard-drive']] as $key => [$label, $unit, $icon])
            <fieldset class="min-w-0">
                <legend class="mb-1.5 font-semibold">
                    <i class="fas {{ $icon }} mr-2 text-link" aria-hidden="true"></i>{{ $label }} <span class="font-normal text-fg-muted">({{ $unit }})</span>
                </legend>
                <div class="flex items-center gap-2">
                    <label for="min{{ $key }}" class="sr-only">Minimum {{ $key }} in {{ $unit }}</label>
                    <x-input type="number" id="min{{ $key }}" name="min{{ $key }}" :value="$filters['min'.$key]" min="0" placeholder="Min" class="min-w-0" />
                    <span class="text-fg-muted" aria-hidden="true">–</span>
                    <label for="max{{ $key }}" class="sr-only">Maximum {{ $key }} in {{ $unit }}</label>
                    <x-input type="number" id="max{{ $key }}" name="max{{ $key }}" :value="$filters['max'.$key]" :min="$key === 'size' ? 1 : 0" placeholder="Max" class="min-w-0" />
                </div>
            </fieldset>
        @endforeach
    </div>
</fieldset>
