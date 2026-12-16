@extends('browse.covers', [
    'catalogTitle' => 'Movies',
    'catalogRoute' => 'Movies',
    'catalogIcon' => 'fas fa-clapperboard',
    'itemName' => 'movie',
    'coverType' => 'movies',
    'defaultCategory' => \App\Models\Category::MOVIE_ROOT,
    'filterValues' => $filters ?? [],
    'facets' => [
        'genre' => ['Genre', array_combine($genres, $genres)],
        'year' => ['Year', array_combine($years, $years)],
        'rating' => ['Rating', collect($ratings)->mapWithKeys(fn ($value) => [$value => $value.'+ stars'])->all()],
    ],
    'advanced' => ['actors' => 'Cast', 'director' => 'Director'],
])

@section('catalog-actions')
    <a href="{{ route('trending-movies') }}" class="workspace-hero__action workspace-hero__action--accent">
        <i class="fas fa-fire" aria-hidden="true"></i> Trending
    </a>
    <a href="{{ route('watchlist') }}" class="workspace-hero__action">
        <i class="fas fa-bookmark" aria-hidden="true"></i> Watchlist
    </a>
@endsection
