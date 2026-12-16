@extends('layouts.main')

@push('modals')
    @if($showReleases)
        @include('partials.release-modals')
    @endif
@endpush

@section('content')
@php
    $tab = $showReleases ? 'watchlist.releases' : 'watchlist';
    $query = isset($search) && $search !== '' ? $search : null;
    $tabs = ['watchlist' => 'Tracked titles', 'watchlist.releases' => 'Releases'];
    $filters = ['' => 'All'];
    foreach ($allowed as $media) {
        $filters[$media->value] = $media->value === 'movie' ? 'Movies' : 'TV shows';
    }
@endphp
<x-page-header title="Watchlist" eyebrow="Your library" icon="fas fa-bookmark" description="Track movies and TV shows and choose which releases appear in your feed.">
    <x-slot:actions>
        @if(isset($filters['movie']))
            <a href="{{ route('Movies') }}" class="workspace-hero__action"><i class="fas fa-film" aria-hidden="true"></i>Browse movies</a>
        @endif
        @if(isset($filters['tv']))
            <a href="{{ route('series') }}" class="workspace-hero__action"><i class="fas fa-tv" aria-hidden="true"></i>Browse series</a>
        @endif
    </x-slot:actions>
</x-page-header>

<div class="surface-panel mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-line p-3">
    <nav aria-label="Watchlist" class="flex gap-1">
        @foreach($tabs as $route => $label)
            <a href="{{ route($route, ['type' => $filter?->value, 'q' => $route === 'watchlist' ? $query : null]) }}" @if($tab === $route) aria-current="page" @endif
               @class(['inline-flex min-h-10 items-center gap-2 rounded-lg px-3 text-sm font-semibold', 'bg-primary-600 text-white' => $tab === $route, 'text-fg-muted hover:bg-surface-hover' => $tab !== $route])>
                <i class="fas {{ $route === 'watchlist' ? 'fa-bookmark' : 'fa-list' }}" aria-hidden="true"></i>{{ $label }}
            </a>
        @endforeach
    </nav>
    <nav aria-label="Filter by media type and tracked title count" class="flex flex-wrap gap-1">
        @foreach($filters as $value => $label)
            @php($active = ($filter?->value ?? '') === $value)
            <a href="{{ route($tab, ['type' => $value ?: null, 'q' => $query, 'ob' => $showReleases ? request()->query('ob') : null]) }}"
               @if($active) aria-current="true" @endif
               @class(['inline-flex min-h-9 items-center gap-1.5 rounded-lg px-2.5 text-sm font-medium', 'bg-primary-50 text-link dark:bg-primary-950/50' => $active, 'text-fg-muted hover:bg-surface-hover' => ! $active])>
                {{ $label }} <span class="text-xs tabular-nums">{{ number_format($value === '' ? array_sum($counts) : ($counts[$value] ?? 0)) }}</span>
            </a>
        @endforeach
    </nav>
    @include('watchlist.feed')
</div>

<div class="@container/watchlist surface-panel min-w-0 rounded-xl border border-line shadow-sm">
    @if($showReleases)
        @if($results->count())
            <x-release-results-panel :results="$results" :show-thumbs="true" :show-top-pagination="true" :ordering="$ordering" />
        @else
            <x-empty-state icon="fas fa-list" title="No releases yet" message="New releases that match your tracked titles and categories will appear here." />
        @endif
    @else
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-line p-3">
            <form method="get" action="{{ route('watchlist') }}" role="search" aria-label="Watchlist" class="flex w-full max-w-lg items-center gap-2">
                @if($filter)
                    <input type="hidden" name="type" value="{{ $filter->value }}" />
                @endif
                <x-input type="search" name="q" :value="$search" maxlength="255" placeholder="Search tracked titles" aria-label="Search tracked titles" class="min-w-0 flex-1 text-sm" />
                <x-icon-button type="submit" variant="primary" icon="fa-solid fa-magnifying-glass" label="Search Watchlist" />
                @if($query !== null)
                    <x-button :href="route('watchlist', ['type' => $filter?->value])" variant="ghost">Clear</x-button>
                @endif
            </form>
            @if($query !== null)
                <span class="text-sm text-fg-muted">{{ number_format($items->total()) }} {{ Str::plural('match', $items->total()) }}</span>
            @endif
        </div>
        @if($items->hasPages())
            <div class="border-b border-line p-4">{{ $items->links() }}</div>
        @endif
        <ul class="divide-y divide-line">
            @forelse($items as $item)
                @include('watchlist.title')
            @empty
                @if($query !== null)
                    <li><x-empty-state icon="fas fa-magnifying-glass" title="No matching titles" message="Try a different title or clear your search." /></li>
                @else
                    <li><x-empty-state icon="fas fa-bookmark" title="No tracked titles" message="Open a movie or series and select Add to Watchlist to start following it." /></li>
                @endif
            @endforelse
        </ul>
        @if($items->hasPages())
            <div class="border-t border-line p-4">{{ $items->links() }}</div>
        @endif
    @endif
</div>
@endsection
