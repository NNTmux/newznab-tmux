<?php

declare(strict_types=1);

namespace App\Data\Api;

use App\Models\Category;
use App\Models\Release;
use App\Models\User;
use Illuminate\Support\Carbon;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * API v2 representation of a release search result.
 *
 * Replaces the legacy `App\Transformers\ApiTransformer`.
 *
 * Movie/TV-only fields are typed as Optional so they are omitted from the
 * serialised output for releases of other categories — matching the previous
 * Fractal `null()` primitive behaviour.
 */
#[TypeScript]
final class ReleaseData extends Data
{
    public function __construct(
        public string $title,
        public string $guid,
        public string $details,
        public string $url,
        public int $category,
        public ?string $categoryName,
        public string $added,
        public ?int $sizeBytes,
        public int|string|null $files,
        public int|string|null $grabs,
        public int|string|null $comments,
        public int|string|null $password,
        public string $usenetDate,
        // Movie/TV optional fields
        public Optional|int|string|null $imdbId = new Optional,
        public Optional|int|string|null $tmdbId = new Optional,
        public Optional|int|string|null $traktId = new Optional,
        // TV-only
        public Optional|string|null $episodeTitle = new Optional,
        public Optional|string|null $season = new Optional,
        public Optional|string|null $episode = new Optional,
        public Optional|string|null $tvAirDate = new Optional,
        public Optional|int|string|null $tvdbId = new Optional,
        public Optional|int|string|null $tvrageId = new Optional,
        public Optional|int|string|null $tvmazeId = new Optional,
    ) {}

    /**
     * Build a ReleaseData from an Eloquent {@see Release} or stdClass row.
     */
    public static function fromRelease(Release|\stdClass $release, User $user): self
    {
        return new self(...self::toArrayFromRelease($release, $user));
    }

    /**
     * Build the API array directly for hot search response paths.
     *
     * @return array<string, mixed>
     */
    public static function toArrayFromRelease(
        Release|\stdClass $release,
        User $user,
        ?string $detailsBaseUrl = null,
        ?string $getNzbBaseUrl = null
    ): array {
        $get = static fn (string $key, mixed $default = null): mixed => $release->{$key} ?? $default;

        $categoriesId = (int) $get('categories_id', 0);
        $guid = (string) $get('guid', '');
        $detailsBaseUrl ??= url('/details').'/';
        $getNzbBaseUrl ??= url('/getnzb');

        $base = [
            'title' => (string) $get('searchname', ''),
            'guid' => $guid,
            'details' => $detailsBaseUrl.$guid,
            'url' => $getNzbBaseUrl.'?id='.$guid.'.nzb&r='.$user->api_token,
            'category' => $categoriesId,
            'categoryName' => $get('category_name'),
            'added' => Carbon::parse($get('adddate'))->toRssString(),
            'sizeBytes' => isset($release->size) ? (int) $release->size : null,
            'files' => $get('totalpart'),
            'grabs' => self::nullIfZero($get('grabs')),
            'comments' => self::nullIfZero($get('comments')),
            'password' => $get('passwordstatus'),
            'usenetDate' => Carbon::parse($get('postdate'))->toRssString(),
        ];

        if (in_array($categoriesId, Category::MOVIES_GROUP, true)) {
            return $base + [
                'imdbId' => self::nullIfZero($get('imdbid')),
                'tmdbId' => self::nullIfZero($get('tmdbid')),
                'traktId' => self::nullIfZero($get('traktid')),
            ];
        }

        if (in_array($categoriesId, Category::TV_GROUP, true)) {
            return $base + [
                'imdbId' => self::nullIfZero($get('imdb')),
                'tmdbId' => self::nullIfZero($get('tmdb')),
                'traktId' => self::nullIfZero($get('trakt')),
                'episodeTitle' => self::nullableString($get('title')),
                'season' => self::nullableString($get('series')),
                'episode' => self::nullableString($get('episode')),
                'tvAirDate' => self::nullableString($get('firstaired')),
                'tvdbId' => self::nullIfZero($get('tvdb')),
                'tvrageId' => self::nullIfZero($get('tvrage')),
                'tvmazeId' => self::nullIfZero($get('tvmaze')),
            ];
        }

        return $base;
    }

    private static function nullIfZero(mixed $value): mixed
    {
        return ($value !== null && $value !== 0 && $value !== '' && $value !== '0') ? $value : null;
    }

    private static function nullableString(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (string) $value;
    }
}
