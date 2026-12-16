@extends('layouts.main')

@push('modals')
    @include('partials.release-modals')
@endpush

@section('content')
@php
    $currentCategoryLabel = match (true) {
        is_object($catname ?? null) => $catname->title ?? 'All',
        is_string($catname ?? null) && strtolower($catname) !== 'all' => $catname,
        default => 'All',
    };
    $browseTitle = !empty($parentcat) && $parentcat !== 'All' ? $parentcat : 'Browse releases';
    $heading = array_merge([
        'title' => $browseTitle,
        'eyebrow' => '',
        'description' => null,
        'icon' => 'fas fa-compass',
    ], $pageHeading ?? []);

    // Main + sub category filters (not shown on group browsing, which has no menu data).
    $activeParent = isset($browseMenu) ? collect($browseMenu)->first(fn ($parent) => strcasecmp((string) $parent['title'], (string) ($parentcat ?? '')) === 0) : null;
    $mainCategoryItems = isset($browseMenu) ? \App\Support\Navigation\ListFilters::mainCategoryItems($browseMenu, $activeParent['title'] ?? null) : [];
    $subCategoryItems = $activeParent ? \App\Support\Navigation\ListFilters::browseSubcategoryItems($activeParent, $currentCategoryLabel !== 'All' ? $currentCategoryLabel : null) : [];
    $searchPlaceholder = 'Search'.($browseTitle === 'Browse releases' ? '' : ' in '.$browseTitle).($currentCategoryLabel === 'All' ? '' : ' '.$currentCategoryLabel).'…';
@endphp
<div class="release-browser">
<x-page-header :compact-title="true" :title="$heading['title']" :current="isset($pageHeading) ? null : $currentCategoryLabel" :eyebrow="$heading['eyebrow']" :description="$heading['description']" :icon="$heading['icon']">
    <x-slot:stats>
        <span class="workspace-hero__stat"><i class="fas fa-layer-group" aria-hidden="true"></i>{{ number_format($results->total()) }} {{ Str::plural('release', $results->total()) }}</span>
        @if($currentCategoryLabel !== 'All')
            <span class="workspace-hero__stat"><i class="fas fa-folder-open" aria-hidden="true"></i>{{ $currentCategoryLabel }}</span>
        @endif
    </x-slot:stats>
</x-page-header>

@section('browse-controls')
    @if($mainCategoryItems !== [])
        <x-link-dropdown label="Main category" icon="fas fa-sitemap" :items="$mainCategoryItems" />
        @if($subCategoryItems !== [])
            <x-link-dropdown label="Category" align="right" icon="fas fa-folder-open" :items="$subCategoryItems" />
        @endif
    @endif
    @if(!empty($covgroup))
        <x-view-toggle current-view="list" :covgroup="$covgroup ?? null" :category="$currentCategoryLabel"
                       :category-id="$category ?? null" :parentcat="$parentcat ?? null" />
    @endif
@endsection

<div class="surface-panel rounded-xl border border-line shadow-sm">
    @if($results->count())
        <x-release-results-panel :results="$results" :show-thumbs="true" date-field="adddate"
                                 :show-top-pagination="true" :ordering="$ordering ?? null">
            <x-slot:beforeActions>@yield('browse-controls')</x-slot:beforeActions>
            <x-slot:toolbarRight>
                <x-inline-search :placeholder="$searchPlaceholder" :category="$category ?? null" />
            </x-slot:toolbarRight>
        </x-release-results-panel>
    @else
        @hasSection('browse-controls')
            <div x-data="releaseMultiOps" class="flex flex-wrap items-center gap-2 border-b border-line p-4">
                @yield('browse-controls')
                <x-inline-search :placeholder="$searchPlaceholder" :category="$category ?? null" />
            </div>
        @endif
        <x-empty-state
            icon="fas fa-search"
            title="No releases found"
            message="Try adjusting your search criteria or browse other categories."
        />
    @endif
</div>
</div>
@endsection
