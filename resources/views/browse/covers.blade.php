@extends('layouts.main')

@push('modals')
    @include('partials.release-modals')
@endpush

@section('content')
@php
    $layout = (int) ($movie_layout ?? 2) === 1 ? 1 : 2;
    $categories = collect($catlist)->pluck('title', 'id')->all();
    $categoryTitle = $categories[$category] ?? null;
    $tableUrl = route('browse', ['parentCategory' => $catalogParent ?? $catalogRoute, 'id' => $categoryTitle]);
    $advanced ??= [];
    $values = array_filter(
        $filterValues,
        static fn ($value) => is_scalar($value) && (string) $value !== ''
    );
@endphp

<div class="cover-catalog space-y-4" x-data="coverCatalog" data-catalog="{{ $coverType }}" data-layout="{{ $layout }}"
     @if($coverType === 'movies') data-layout-url="{{ route('movies.update-layout') }}" @endif>
    <x-page-header :title="$catalogTitle" :icon="$catalogIcon" eyebrow="" :compact-title="true">
        @hasSection('catalog-actions')
            <x-slot:actions>@yield('catalog-actions')</x-slot:actions>
        @endif
    </x-page-header>

    <x-cover-results-toolbar :catalog-title="$catalogTitle" :catalog-route="$catalogRoute"
        :default-category="$defaultCategory" :categories="$categories" :category="$category" :ordering="$ordering" :facets="$facets"
        :advanced="$advanced" :values="$values" :sort="$catalogQuery['ob'] ?? request('ob', '')" />

    <div class="catalog-results-toolbar flex flex-wrap items-center gap-2 text-sm">
        <h2 class="mr-auto font-semibold text-fg">{{ number_format($results->total()) }} {{ Str::plural($itemName, $results->total()) }}</h2>
        @if($results->count())
            <button type="button" @click="toggleLayout()" class="catalog-button catalog-layout"
                    :aria-label="layout === 1 ? 'Switch to two-column grid' : 'Switch to one-column list'">
                <i :class="layoutIcon" aria-hidden="true"></i><span x-text="layoutLabel">{{ $layout === 1 ? 'Comfortable list' : 'Compact grid' }}</span>
            </button>
        @endif
        <a class="catalog-button" href="{{ $tableUrl }}">
            <i class="fas fa-table-list text-link" aria-hidden="true"></i> Release table
        </a>
    </div>

    @if($results->count())
        {{ $results->links() }}
        <form id="nzb_multi_operations_form" x-data="releaseMultiOps" class="release-selection space-y-3">
            <div class="catalog-grid" data-layout="{{ $layout }}" :data-layout="layout">
                @foreach($results as $result)
                    <x-cover-card :result="$result" :type="$coverType" :leading="$loop->first"
                        :site="$site ?? null" :genres="$facets['genre'][1] ?? []" />
                @endforeach
            </div>
            <x-release-bulk-actions />
        </form>
        {{ $results->links() }}
    @else
        <x-empty-state :icon="$catalogIcon" :title="'No '.Str::plural($itemName).' found'"
                       message="Try a different title or category." :action-url="route($catalogRoute)"
                       :action-label="'Show all '.Str::plural($itemName)" />
    @endif
</div>
@endsection
