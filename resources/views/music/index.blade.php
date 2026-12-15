@extends('browse.covers', [
    'catalogTitle' => 'Audio',
    'catalogRoute' => 'Audio',
    'catalogIcon' => 'fas fa-compact-disc',
    'itemName' => 'album',
    'coverType' => 'music',
    'defaultCategory' => \App\Models\Category::MUSIC_ROOT,
    'filterValues' => ['title' => $title ?? '', 'artist' => $artist ?? '', 'genre' => $genre ?? '', 'year' => $year ?? ''],
    'facets' => [
        'artist' => ['Artist'],
        'genre' => ['Genre', collect($genres)->pluck('title', 'id')->all()],
        'year' => ['Year', array_combine($years, $years)],
    ],
])
