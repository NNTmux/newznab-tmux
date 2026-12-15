@extends('browse.index', [
    'pageHeading' => ['title' => 'Adult', 'icon' => 'fas fa-user-lock'],
    'parentcat' => 'XXX',
])

@section('browse-controls')
    <x-view-toggle current-view="covers" covgroup="xxx" :category="$catname ?? 'All'" parentcat="XXX" :shows="false" />
    <x-link-dropdown label="Category" icon="fas fa-folder-open" :items="\App\Support\Navigation\ListFilters::categoryItems($catlist ?? [], $category ?? null, url('/XXX'), 'All categories')" />
@endsection
