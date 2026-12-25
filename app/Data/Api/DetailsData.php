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
 * API v2 representation of a single release's full detail payload.
 *
 * Replaces the legacy `App\Transformers\DetailsTransformer`.
 */
#[TypeScript]
final class DetailsData extends Data
{
    public function __construct(
        public string $title,
        public string $details,
        public string $link,
        public int $category,
        public ?string $categoryName,
        public string $added,
        public ?int $sizeBytes,
        public int|string|null $files,
        public int|string|null $grabs,
        public int|string|null $comments,
        public int|string|null $password,
        public string $usenetDate,
        public Optional|int|string|null $imdbId = new Optional,
        public Optional|int|string|null $tmdbId = new Optional,
        public Optional|int|string|null $traktId = new Optional,
        public Optional|string|null $tvAirDate = new Optional,
        public Optional|int|string|null $tvdbId = new Optional,
        public Optional|int|string|null $tvrageId = new Optional,
        public Optional|int|string|null $tvmazeId = new Optional,
    ) {}

    public static function fromRelease(Release|\stdClass $release, User $user): self
    {
        return new self(...self::toArrayFromRelease($release, $user));
    }

    /**
     * Build the API array directly for hot details response paths.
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
            'details' => $detailsBaseUrl.$guid,
            'link' => $getNzbBaseUrl.'?id='.$guid.'.nzb&r='.$user->api_token,
            'category' => $categoriesId,
            'categoryName' => $get('category_name'),
            'added' => Carbon::parse($get('adddate'))->toRssString(),
            'sizeBytes' => isset($release->size) ? (int) $release->size : null,
            'files' => $get('totalpart'),
            'grabs' => $get('grabs'),
            'comments' => $get('comments'),
            'password' => $get('passwordstatus'),
            'usenetDate' => Carbon::parse($get('postdate'))->toRssString(),
        ];

        if (in_array($categoriesId, Category::MOVIES_GROUP, true)) {
            return $base + [
                'imdbId' => $get('imdbid'),
            ];
        }

        if (in_array($categoriesId, Category::TV_GROUP, true)) {
            return $base + [
                'imdbId' => $get('imdb'),
                'tmdbId' => $get('tmdb'),
                'traktId' => $get('trakt'),
                'tvAirDate' => $get('firstaired'),
                'tvdbId' => $get('tvdb'),
                'tvrageId' => $get('tvrage'),
                'tvmazeId' => $get('tvmaze'),
            ];
        }

        return $base;
    }
}
