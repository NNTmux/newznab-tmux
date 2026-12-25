<?php

declare(strict_types=1);

namespace App\Services\Api\V2;

final class ApiV2Contract
{
    public const array INCLUDES = ['media', 'artwork', 'availability'];

    public const array SEARCHES = [
        'search' => ['search', [], ['group']],
        'tv' => ['tvSearch', ['vid', 'tvdbid', 'traktid', 'rid', 'tvmazeid', 'imdbid', 'tmdbid'], ['season', 'ep', 'episode', 'airdate']],
        'movies' => ['movieSearch', ['imdbid', 'tmdbid', 'traktid'], ['year']],
        'audio' => ['audioSearch', [], ['group', 'artist', 'album', 'year']],
        'books' => ['bookSearch', [], ['group', 'author', 'title']],
        'anime' => ['animeSearch', ['anidbid', 'anilistid'], []],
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
                'authenticationRequired' => $name !== 'capabilities',
            ] + $endpoint;
        }

        return $endpoints;
    }
}
