@extends('browse.covers', [
    'catalogTitle' => 'Books',
    'catalogRoute' => 'Books',
    'catalogIcon' => 'fas fa-book-open',
    'itemName' => 'book',
    'coverType' => 'book',
    'defaultCategory' => \App\Models\Category::BOOKS_ROOT,
    'filterValues' => ['title' => $title ?? '', 'author' => $author ?? ''],
    'facets' => ['author' => ['Author']],
])
