@extends('layouts.main')

@section('content')
@php
    $movie = $media === \App\Enums\WatchlistType::Movie;
    $folder = $movie ? 'movies' : 'tvshows';
    $fallback = asset('assets/images/no-cover.png');
@endphp
<x-page-header :title="($type === 'edit' ? 'Edit' : 'Add').($movie ? ' movie' : ' TV show')" eyebrow="Watchlist" icon="fas fa-bookmark" />
@include('partials.watchlist-category-form', [
    'action' => route($type === 'edit' ? 'watchlist.update' : 'watchlist.store', [$media, $identifier]),
    'kind' => $movie ? 'movie' : 'show',
    'coverUrl' => getImageAssetUrl($folder, $identifier.($movie ? '-cover' : ''), $fallback),
    'fallbackUrl' => $fallback,
    'rssUrl' => route('rss.watchlist', ['dl' => 1, 'api_token' => auth()->user()->api_token]),
    'backUrl' => $from,
    'backLabel' => 'Cancel',
])
@endsection
