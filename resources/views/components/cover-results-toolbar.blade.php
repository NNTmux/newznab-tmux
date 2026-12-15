@props(['catalogTitle', 'catalogRoute', 'categories', 'category', 'defaultCategory', 'ordering', 'facets', 'advanced', 'values', 'sort'])

@php
    $sorts = \App\Support\Navigation\ListFilters::sortOptions($ordering);
    $query = $values;
    if (isset($categories[$category])) {
        $query['t'] = $category;
    }
    if (is_string($sort) && isset($sorts[$sort])) {
        $query['ob'] = $sort;
    }
@endphp
<section class="surface-panel rounded-xl border border-line p-3">
    <form method="get" action="{{ route($catalogRoute) }}" aria-label="{{ $catalogTitle }} filters" class="catalog-controls">
        <div class="catalog-title-search relative">
            <label for="title" class="sr-only">{{ $catalogTitle }} title</label>
            <span class="pointer-events-none absolute inset-y-0 left-0 flex w-10 items-center justify-center text-link">
                <i class="fas fa-magnifying-glass" aria-hidden="true"></i>
            </span>
            <input type="search" id="title" name="title" value="{{ $values['title'] ?? '' }}" placeholder="Search {{ Str::lower($catalogTitle) }}" class="catalog-filter-control pl-10">
        </div>
        <div class="catalog-facets" data-count="{{ count($facets) }}">
            @foreach($facets as $key => $field)
                @php($value = $values[$key] ?? '')
                <label for="{{ $key }}" class="sr-only">{{ $field[0] }}</label>
                @isset($field[1])
                    <select id="{{ $key }}" name="{{ $key }}" class="catalog-filter-control">
                        <option value="">{{ $field[0] }}</option>
                        @foreach($field[1] as $id => $label)
                            <option value="{{ $id }}" @selected((string) $value === (string) $id)>{{ $label }}</option>
                        @endforeach
                        @if($value !== '' && !isset($field[1][$value]))
                            <option value="{{ $value }}" selected>{{ $value }}</option>
                        @endif
                    </select>
                @else
                    <input id="{{ $key }}" name="{{ $key }}" value="{{ $value }}" placeholder="{{ $field[0] }}" class="catalog-filter-control">
                @endisset
            @endforeach
        </div>
        <button class="catalog-button catalog-button--primary catalog-submit" type="submit">Search</button>
        @if($advanced)
            <details class="catalog-advanced" @if(array_intersect_key($values, $advanced)) open @endif>
                <summary class="catalog-button"><i class="fas fa-sliders text-link" aria-hidden="true"></i> More filters</summary>
                <div class="grid gap-2 pt-2 sm:grid-cols-2">
                    @foreach($advanced as $key => $label)
                        <label>{{ $label }}<input name="{{ $key }}" class="catalog-filter-control" value="{{ $values[$key] ?? '' }}"></label>
                    @endforeach
                </div>
            </details>
        @endif
        <div class="catalog-sort">
            <select aria-label="{{ $catalogTitle }} category" name="t" class="catalog-filter-control" @change="applyFilters">
                @unless(isset($categories[$defaultCategory]))
                    <option value="{{ $defaultCategory }}">All {{ Str::lower($catalogTitle) }}</option>
                @endunless
                @foreach($categories as $id => $name)
                    <option value="{{ $id }}" @selected((int) $category === (int) $id)>{{ $name }}</option>
                @endforeach
            </select>
            <select aria-label="Sort {{ Str::lower($catalogTitle) }}" name="ob" class="catalog-filter-control" @change="applyFilters">
                <option value="">Recently posted</option>
                @foreach($sorts as $key => $option)
                    <option value="{{ $key }}" @selected(($query['ob'] ?? '') === $key)>{{ $option['label'] }}</option>
                @endforeach
            </select>
        </div>
    </form>
    <details class="mt-2 text-sm">
        <summary class="cursor-pointer text-fg-muted">Search individual releases</summary>
        <x-inline-search placeholder="Search release names…" :category="$category" />
    </details>
    @if($values)
        <div class="mt-3 flex flex-wrap items-center gap-2 text-sm">
            @foreach($values as $key => $value)
                @php($label = $facets[$key][0] ?? $advanced[$key] ?? 'Title')
                <a class="catalog-filter-chip break-all" href="{{ route($catalogRoute, array_diff_key($query, [$key => true])) }}" aria-label="Remove {{ $label }} filter">
                    {{ $label }} · {{ $facets[$key][1][$value] ?? $value }} <i class="fas fa-xmark" aria-hidden="true"></i>
                </a>
            @endforeach
            <a href="{{ route($catalogRoute, array_diff_key($query, $values)) }}" class="text-link">Clear filters</a>
        </div>
    @endif
</section>
