@extends('browse.covers', [
    'catalogTitle' => 'PC Games',
    'catalogRoute' => 'Games',
    'catalogParent' => 'PC',
    'catalogIcon' => 'fas fa-desktop',
    'itemName' => 'game',
    'coverType' => 'games',
    'defaultCategory' => \App\Models\Category::PC_GAMES,
    'filterValues' => ['title' => $title ?? '', 'genre' => $genre ?? '', 'year' => $year ?? ''],
    'facets' => [
        'genre' => ['Genre', collect($genres)->pluck('title', 'id')->all()],
        'year' => ['Year', array_combine($years, $years)],
    ],
])
