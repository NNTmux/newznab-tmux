@extends('layouts.main')

@push('modals')
    @include('partials.release-modals')
    @include('details.partials.image-modal')
@endpush

@section('content')
@php
    $releasePosted = userDateDiffForHumans($release->postdate ?? null);
    $releaseIntro = trim(($releasePosted !== '' ? 'Posted '.$releasePosted : 'Indexed release').(!empty($release->group_name) ? ' in '.$release->group_name : '').'.');
@endphp
<div class="release-detail-page">
    <x-page-header :title="$release->searchname" eyebrow="" :current="$release->category_name ?? 'Release details'" :description="$releaseIntro" :compact-title="true">
        <x-slot:stats>
            <span class="workspace-hero__stat"><i class="fas fa-hard-drive" aria-hidden="true"></i>{{ isset($release->size) ? formatBytes($release->size) : 'Size unavailable' }}</span>
            <span class="workspace-hero__stat"><i class="fas fa-file" aria-hidden="true"></i>{{ number_format((int) ($release->totalpart ?? 0)) }} {{ Str::plural('file', (int) ($release->totalpart ?? 0)) }}</span>
            <span class="workspace-hero__stat"><i class="fas fa-download" aria-hidden="true"></i>{{ number_format((int) ($release->grabs ?? 0)) }} {{ Str::plural('grab', (int) ($release->grabs ?? 0)) }}</span>
        </x-slot:stats>
    </x-page-header>

    <div class="detail-layout">
        <div class="detail-main">
            @include('details.partials.cover-actions')

            <div class="detail-info-grid">
                @include('details.partials.tv-info')
                @include('details.partials.music-info')
                @include('details.partials.game-info')
                @include('details.partials.console-info')
                @include('details.partials.book-info')
                @include('details.partials.anime-info')
                @include('details.partials.password-info')
                @include('details.partials.media-metadata')
                @include('details.partials.predb-info')
            </div>
        </div>

        @include('details.partials.info-sidebar')

        <div class="min-w-0 space-y-4">
            @include('details.partials.similar-releases')
            @include('details.partials.comments')
        </div>
    </div>
</div>
@endsection
