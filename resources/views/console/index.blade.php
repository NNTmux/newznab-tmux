@extends('browse.covers', [
    'catalogTitle' => 'Console',
    'catalogRoute' => 'Console',
    'catalogIcon' => 'fas fa-gamepad',
    'itemName' => 'game',
    'coverType' => 'console',
    'defaultCategory' => \App\Models\Category::GAME_ROOT,
    'filterValues' => ['title' => $title ?? '', 'platform' => $platform ?? '', 'genre' => $genre ?? ''],
    'facets' => [
        'platform' => ['Platform'],
        'genre' => ['Genre', collect($genres)->pluck('title', 'id')->all()],
    ],
])
