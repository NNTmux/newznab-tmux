@extends('layouts.main')

@section('content')
<x-page-header title="Trending movies" eyebrow="Popular right now" :description="'The movies most users grabbed in the last '.$range->label().'.'" icon="fas fa-fire">
    <x-slot:stats>
        <span class="workspace-hero__stat"><i class="fas fa-ranking-star" aria-hidden="true"></i>{{ number_format($trendingMovies->count()) }} trending</span>
    </x-slot:stats>
    <x-slot:actions>
        @if(auth()->check())
            <a href="{{ url('/rss/trending-movies?dl=1&range='.$range->value.'&api_token='.auth()->user()->api_token) }}" class="workspace-hero__action" title="RSS feed of this chart"><i class="fas fa-rss" aria-hidden="true"></i>RSS feed</a>
        @endif
        <a href="{{ route('Movies') }}" class="workspace-hero__action"><i class="fas fa-film" aria-hidden="true"></i>Browse all movies</a>
    </x-slot:actions>
</x-page-header>

@include('partials.trending-chart', [
    'titles' => $trendingMovies,
    'range' => $range,
    'routeName' => 'trending-movies',
    'noun' => 'movies',
    'browseUrl' => route('Movies'),
    'browseLabel' => 'Browse all movies',
    'browseIcon' => 'fas fa-film',
])
@endsection
