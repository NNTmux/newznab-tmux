<?php

declare(strict_types=1);

namespace App\Services\Api\V2;

use App\Services\Api\ApiQueryParameters;

final readonly class ApiV2Schema
{
    public function __construct(private ApiQueryParameters $parameters) {}

    /** @return array<string,mixed> */
    public function document(): array
    {
        $paths = [];
        foreach (ApiV2Contract::endpoints() as $name => $endpoint) {
            foreach ($endpoint['methods'] as $method) {
                $paths[$endpoint['path']][strtolower($method)] = $this->operation($name, $method, $endpoint);
            }
        }

        return [
            'openapi' => '3.2.0',
            'info' => ['title' => 'NNTmux JSON API', 'version' => '2.0.0'],
            'servers' => [['url' => url('/')]],
            'security' => [['bearer' => []], ['apiToken' => []]],
            'paths' => $paths,
            'components' => [
                'securitySchemes' => [
                    'bearer' => ['type' => 'http', 'scheme' => 'bearer'],
                    'apiToken' => ['type' => 'apiKey', 'in' => 'query', 'name' => 'api_token'],
                ],
                'schemas' => $this->schemas(),
            ],
        ];
    }

    /** @param array<string,mixed> $endpoint
     * @return array<string,mixed>
     */
    private function operation(string $name, string $method, array $endpoint): array
    {
        $model = match ($name) {
            'capabilities' => 'Capabilities','details' => 'Release','nzbadd' => 'Upload',default => 'Page',
        };
        $content = $name === 'getnzb'
            ? ['application/x-nzb' => (object) []]
            : ['application/json' => ['schema' => self::ref($model)]];
        $operation = [
            'operationId' => strtolower($method).ucfirst($name),
            'summary' => $method.' '.$endpoint['path'],
            'responses' => [
                ($name === 'nzbadd' ? 201 : 200) => ['description' => 'Success', 'content' => $content],
                'default' => ['description' => 'Request failed. Honor Retry-After when provided.',
                    'headers' => ['Retry-After' => ['schema' => ['type' => 'integer']]],
                    'content' => ['application/json' => ['schema' => self::ref('Error')]]],
            ],
        ];
        if (! $endpoint['authenticationRequired']) {
            $operation['security'] = [];
            $operation['responses'][304] = ['description' => 'Capabilities unchanged'];

            return $operation;
        }
        $fields = [];
        foreach ([...($endpoint['identifiers'] ?? []), ...$endpoint['filters']] as $key) {
            $fields[$key] = match ($key) {
                'nzb','nfo' => ['type' => 'string', 'format' => 'binary'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'default' => $this->parameters->defaultLimit(), 'description' => 'Clamped to '.$this->parameters->maxLimit().' results.'],
                'minage','maxage' => ['type' => 'integer', 'minimum' => $key === 'maxage' ? -1 : 0, 'maximum' => 100000, 'description' => 'Usenet posting age in days. Zero disables the bound.'],
                'minsize','maxsize','offset' => ['type' => 'integer', 'format' => 'int64', 'minimum' => 0],
                'airdate' => ['type' => 'string', 'format' => 'date'],
                'include' => ['type' => 'string', 'description' => 'Comma-separated media, artwork and availability groups.'],
                'sort' => ['type' => 'string', 'example' => 'posted_desc'],
                'cursor' => ['type' => 'string', 'description' => 'Start with an empty string, then use pagination.nextCursor.'],
                'year' => ['type' => 'integer', 'minimum' => 1000, 'maximum' => 9999],
                'cat' => $method === 'QUERY' ? ['oneOf' => [['type' => 'string'], ['type' => 'integer'], ['type' => 'array', 'items' => ['type' => ['integer', 'string']]]]] : ['type' => 'string'],
                'season','ep','episode','vid','tvdbid','tmdbid','tvmazeid','traktid','rid','anidbid','anilistid' => ['type' => ['string', 'integer']],
                default => ['type' => 'string'],
            };
        }
        if ($method === 'GET') {
            foreach ($fields as $key => $schema) {
                $operation['parameters'][] = ['in' => 'query', 'name' => $key, 'required' => $key === 'id' && in_array($name, ['details', 'getnzb'], true), 'schema' => $schema];
            }
        } else {
            $upload = $method === 'POST';
            $media = $upload ? 'multipart/form-data' : 'application/json';
            $fields['api_token'] = ['type' => 'string', 'writeOnly' => true, 'description' => 'Alternative to Bearer or query authentication.'];
            $body = self::obj($fields, $upload ? ['nzb'] : ($name === 'details' ? ['id'] : []));
            $operation['requestBody'] = ['required' => true, 'content' => [$media => ['schema' => $body]]];
        }

        return $operation;
    }

    /** @return array<string,string> */
    private static function ref(string $name): array
    {
        return ['$ref' => '#/components/schemas/'.$name];
    }

    /** @param array<string,mixed> $fields
     * @param  list<string>|null  $required
     * @return array<string,mixed>
     */
    private static function obj(array $fields, ?array $required = null): array
    {
        return ['type' => 'object', 'properties' => $fields, 'required' => $required ?? array_keys($fields)];
    }

    /** @return array<string,mixed> */
    private function schemas(): array
    {
        $text = ['type' => 'string'];
        $string = ['type' => ['string', 'null']];
        $number = ['type' => 'integer', 'format' => 'int64'];
        $integer = ['type' => ['integer', 'null'], 'format' => 'int64'];
        $legacy = ['type' => ['string', 'integer', 'null']];
        $bool = ['type' => 'boolean'];
        $date = $string + ['format' => 'date-time'];
        $object = ['type' => 'object'];
        $strings = ['type' => 'array', 'items' => $text];
        $category = ['id' => $number, 'name' => $string];
        $categories = ['parentId' => $number, 'parentName' => $string] + $category;
        $memberships = ['type' => 'array', 'minItems' => 2, 'maxItems' => 3, 'description' => 'Assigned subcategories, primary first. Present for releases with multiple subcategories.'];
        $base = [
            'guid' => $text, 'title' => $text, 'details' => $text, 'category' => $number, 'categoryName' => $string,
            'added' => $text, 'usenetDate' => $text, 'files' => $legacy, 'grabs' => $legacy, 'comments' => $legacy, 'password' => $legacy,
            'mediaType' => $text, 'group' => $string, 'sizeBytes' => $integer, 'publishedAt' => $date, 'indexedAt' => $date,
            'categories' => self::obj($categories + ['subcategories' => $memberships + ['items' => self::obj($category)]], array_keys($categories)),
            'identifiers' => self::obj(['imdb' => $string] + array_fill_keys(['tmdb', 'tvdb', 'trakt', 'tvmaze', 'tvrage', 'anidb'], $integer), []),
            'links' => self::obj(array_fill_keys(['details', 'web', 'download'], $text + ['format' => 'uri'])),
        ];
        $optional = [
            'categoryIds' => $memberships + ['items' => $number],
            'url' => $text, 'link' => $text, 'episodeTitle' => $string, 'season' => $string, 'episode' => $string, 'tvAirDate' => $string,
            'tv' => self::obj(['season' => $integer, 'episode' => $integer, 'episodeTitle' => $string, 'airDate' => $string + ['format' => 'date']]),
            'movie' => self::obj(['title' => $string, 'year' => $integer]),
            'music' => self::obj(['artist' => $string, 'album' => $string, 'year' => $integer]),
            'book' => self::obj(['author' => $string, 'title' => $string]),
            'anime' => self::obj(['anidb' => $integer, 'anilist' => $integer]),
            'availability' => self::obj(array_fill_keys(['nfo', 'preview', 'password'], ['type' => ['boolean', 'null']])),
            'artwork' => self::obj(['cover' => $string]),
        ] + array_fill_keys(['imdbId', 'tmdbId', 'traktId', 'tvdbId', 'tvrageId', 'tvmazeId'], $legacy);
        $allowance = self::obj(['used' => $number, 'limit' => $number, 'remaining' => $number]);

        return [
            'Release' => self::obj($base + $optional, array_keys($base)),
            'Page' => self::obj([
                'total' => $number, 'apiCurrent' => $number, 'apiMax' => $legacy, 'grabCurrent' => $number, 'grabMax' => $legacy,
                'apiOldestTime' => $text, 'grabOldestTime' => $text,
                'usage' => self::obj(['requests' => $allowance, 'downloads' => $allowance]),
                'pagination' => self::obj(['total' => $number, 'offset' => $number, 'limit' => $number, 'returned' => $number, 'hasMore' => $bool, 'nextOffset' => $integer, 'nextCursor' => $string]),
                'results' => ['type' => 'array', 'items' => self::ref('Release')],
            ]),
            'Error' => self::obj(['error' => $text, 'code' => $text, 'status' => $number, 'retryable' => $bool, 'parameter' => $text, 'retryAfter' => $number], ['error', 'code', 'status', 'retryable']),
            'Capabilities' => self::obj([
                'api' => self::obj([
                    'name' => $text, 'version' => $text, 'format' => $text, 'authentication' => $strings, 'pagination' => $strings,
                    'features' => ['type' => 'object', 'additionalProperties' => $bool],
                ]),
                'server' => $object, 'searching' => $object, 'limits' => self::obj(['max' => $number, 'default' => $number]),
                'endpoints' => ['type' => 'object', 'additionalProperties' => self::obj([
                    'path' => $text, 'methods' => $strings, 'filters' => $strings, 'authenticationRequired' => $bool,
                    'browse' => $bool, 'identifiers' => $strings, 'include' => $strings, 'sort' => $strings,
                    'directions' => $strings, 'pagination' => $strings,
                ], ['path', 'methods', 'filters', 'authenticationRequired'])],
                'categories' => ['type' => 'array', 'items' => $object],
            ]),
            'Upload' => self::obj(['success' => $bool, 'status' => $text, 'name' => $text, 'category' => $legacy, 'files' => $object]),
        ];
    }
}
