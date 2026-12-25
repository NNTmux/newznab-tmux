<?php

declare(strict_types=1);

namespace App\Services\Api\V2;

final class ApiV2Contract
{
    public const array INCLUDES = ['media', 'artwork', 'availability'];

    public const array SEARCHES = [
        'search' => ['search', [], ['group']],
        'tv' => ['tv-search', ['vid', 'tvdbid', 'traktid', 'rid', 'tvmazeid', 'imdbid', 'tmdbid'], ['season', 'ep', 'episode', 'airdate']],
        'movies' => ['movie-search', ['imdbid', 'tmdbid', 'traktid'], ['year']],
        'audio' => ['audio-search', [], ['group', 'artist', 'album', 'year']],
        'books' => ['book-search', [], ['group', 'author', 'title']],
        'anime' => ['anime-search', ['anidbid', 'anilistid'], []],
    ];

    /** @return array<string, array<string, mixed>> */
    public static function endpoints(): array
    {
        $endpoints = [];
        foreach (self::SEARCHES as $name => [, $ids, $filters]) {
            $endpoints[$name] = [
                'browse' => $name !== 'anime',
                'identifiers' => $ids,
                'filters' => ['query', 'id', ...$filters, 'cat', 'minage', 'maxage', 'minsize', 'maxsize', 'limit', 'offset', 'cursor', 'sort', 'include'],
                'include' => self::INCLUDES,
                'sort' => ['cat', 'name', 'size', 'files', 'stats', 'posted'],
                'directions' => ['asc', 'desc'],
                'pagination' => ['offset', 'cursor'],
            ];
        }
        $endpoints['details'] = ['filters' => ['id', 'include'], 'include' => self::INCLUDES];
        $endpoints['getnzb'] = ['filters' => ['id', 'del']];
        $endpoints['nzbadd'] = ['filters' => ['nzb', 'nfo', 'cat']];
        $endpoints['capabilities'] = ['filters' => []];
        foreach ($endpoints as $name => $endpoint) {
            $endpoints[$name] = [
                'path' => '/api/v2/'.$name,
                'methods' => match ($name) {
                    'getnzb','capabilities' => ['GET'],
                    'nzbadd' => ['POST'],
                    default => ['GET', 'QUERY'],
                },
                'authentication_required' => $name !== 'capabilities',
            ] + $endpoint;
        }

        return $endpoints;
    }
}
