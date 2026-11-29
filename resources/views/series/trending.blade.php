@extends('layouts.main')

@section('content')
<x-page-header title="Trending TV shows" eyebrow="Popular right now" :description="'The TV shows most users grabbed in the last '.$range->label().'.'" icon="fas fa-fire">
    <x-slot:stats>
        <span class="workspace-hero__stat"><i class="fas fa-ranking-star" aria-hidden="true"></i>{{ number_format($trendingShows->count()) }} trending</span>
    </x-slot:stats>
    <x-slot:actions>
        @if(auth()->check())
            <a href="{{ url('/rss/trending-shows?dl=1&range='.$range->value.'&api_token='.auth()->user()->api_token) }}" class="workspace-hero__action" title="RSS feed of this chart"><i class="fas fa-rss" aria-hidden="true"></i>RSS feed</a>
        @endif
        <a href="{{ route('series') }}" class="workspace-hero__action"><i class="fas fa-tv" aria-hidden="true"></i>Browse all TV shows</a>
    </x-slot:actions>
</x-page-header>

@include('partials.trending-chart', [
    'titles' => $trendingShows,
    'range' => $range,
    'routeName' => 'trending-tv',
    'noun' => 'TV shows',
    'browseUrl' => route('series'),
    'browseLabel' => 'Browse all TV shows',
    'browseIcon' => 'fas fa-tv',
])
@endsection
