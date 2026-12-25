<?php

declare(strict_types=1);

namespace App\Services\Api\V2;

use App\Enums\TvLookupStatus;
use App\Models\Category;
use App\Services\Categorization\SecondaryCategories;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Request-local enrichment shared by search results and release details. */
final class ReleaseMetadata
{
    /** @var array<int, string>|null */
    private ?array $categoryNames = null;

    /** @var array<string,object> */
    private array $extra = [];

    /** @var list<string> */
    private array $includes;

    /** @param array<int,object> $rows */
    public function __construct(array $rows, string $include)
    {
        $this->includes = explode(',', $include);
        if ($include === '' || $rows === []) {
            return;
        }

        $query = DB::table('releases as r')->whereIn('r.guid', array_column($rows, 'guid'))
            ->select(['r.guid', 'r.nfostatus', 'r.haspreview', 'r.musicinfo_id', 'r.bookinfo_id', 'r.videos_id', 'r.anidbid', 'r.imdbid']);
        if (in_array('media', $this->includes, true)) {
            $query->leftJoin('movieinfo as m', 'm.id', '=', 'r.movieinfo_id')
                ->leftJoin('musicinfo as a', 'a.id', '=', 'r.musicinfo_id')
                ->leftJoin('bookinfo as b', 'b.id', '=', 'r.bookinfo_id')
                ->leftJoin('anidb_info as anime', 'anime.anidbid', '=', 'r.anidbid')
                ->addSelect(['m.title as movie_title', 'm.year as movie_year', 'a.artist', 'a.title as album', 'a.year as music_year', 'b.author', 'b.title as book_title', 'anime.anilist_id']);
        }
        $this->extra = $query->get()->keyBy('guid')->all();
    }

    /** @return array<string,mixed> */
    public function fields(object $row, string $base): array
    {
        $guid = (string) ($row->guid ?? '');
        $extra = $this->extra[$guid] ?? null;
        $category = (int) ($row->categories_id ?? 0);
        $root = self::positive($row->parentid ?? null) ?? (intdiv($category, 1000) * 1000 ?: Category::OTHER_ROOT);
        [$parent,$name] = array_pad(explode(' > ', (string) ($row->category_name ?? ''), 2), 2, null);
        $type = match (true) {
            $category === Category::TV_ANIME => 'anime',
            $category === Category::MUSIC_AUDIOBOOK => 'audiobook',
            $root === Category::TV_ROOT => 'tv',
            $root === Category::MOVIE_ROOT => 'movie',
            $root === Category::MUSIC_ROOT => 'music',
            $root === Category::BOOKS_ROOT => 'book',
            default => 'other',
        };
        $tv = in_array($type, ['tv', 'anime'], true);
        $ids = [];
        if ($tv || $type === 'movie') {
            $imdb = (string) ($tv ? ($row->imdb ?? '') : ($row->imdbid ?? ''));
            $ids = [
                'imdb' => imdb_id_is_valid($imdb) ? 'tt'.str_pad(preg_replace('/\D/', '', $imdb), 7, '0', STR_PAD_LEFT) : null,
                'tmdb' => self::positive($tv ? ($row->tmdb ?? null) : ($row->tmdbid ?? null)),
                'trakt' => self::positive($tv ? ($row->trakt ?? null) : ($row->traktid ?? null)),
            ];
        }
        if ($tv) {
            $ids += ['tvdb' => self::positive($row->tvdb ?? null), 'tvmaze' => self::positive($row->tvmaze ?? null), 'tvrage' => self::positive($row->tvrage ?? null)];
        }
        if ($type === 'anime') {
            $ids['anidb'] = self::positive($row->anidbid ?? $extra->anidbid ?? null);
        }

        $encoded = rawurlencode($guid);
        $data = [
            'guid' => $guid,
            'mediaType' => $type,
            'group' => ($row->group_name ?? '') ?: null,
            'publishedAt' => self::date($row->postdate ?? null),
            'indexedAt' => self::date($row->adddate ?? null),
            'categories' => ['parentId' => $root, 'parentName' => $row->parent_category ?? ($parent ?: null), 'id' => $category, 'name' => $row->sub_category ?? $name],
            'identifiers' => (object) $ids,
            'links' => ['details' => $base.'/api/v2/details?id='.$encoded, 'download' => $base.'/api/v2/getnzb?id='.$encoded, 'web' => $base.'/details/'.$encoded],
        ];

        $secondary = SecondaryCategories::ids($row->secondary_category_ids ?? []);
        if ($secondary !== []) {
            // Use one cached set of labels for the page, regardless of the combinations returned.
            $this->categoryNames ??= Category::getByIds([...SecondaryCategories::MOVIES, ...SecondaryCategories::TV])
                ->pluck('title', 'id')->all();
            $data['categoryIds'] = [$category, ...$secondary];
            $data['categories']['subcategories'] = array_map(fn (int $id): array => [
                'id' => $id,
                'name' => $this->categoryNames[$id] ?? null,
            ], $data['categoryIds']);
        }

        if ($tv) {
            $season = isset($row->series) && $row->series !== '' && ($row->tv_episodes_id ?? 1) > 0 ? (int) $row->series : null;
            if ((int) ($row->tv_episodes_id ?? 0) === TvLookupStatus::SeasonPack->value
                && preg_match('/(?:^|[. _-])(?:S|Season[. _-])(\d{1,4})(?:[. _-]|$)/i', (string) ($row->searchname ?? ''), $matches)) {
                $season = (int) $matches[1];
            }
            $data['tv'] = [
                'season' => $season,
                'episode' => self::positive($row->episode ?? null),
                'episodeTitle' => property_exists($row, 'episode_name') ? $row->episode_name : (($row->title ?? '') ?: null),
                'airDate' => empty($row->firstaired) || str_starts_with((string) $row->firstaired, '0000-') ? null : substr((string) $row->firstaired, 0, 10),
            ];
        }
        if (in_array('media', $this->includes, true)) {
            $data += match ($type) {
                'movie' => ['movie' => ['title' => $extra->movie_title ?? null, 'year' => self::positive($extra->movie_year ?? null)]],
                'music' => ['music' => ['artist' => $extra->artist ?? null, 'album' => $extra->album ?? null, 'year' => self::positive($extra->music_year ?? null)]],
                'book','audiobook' => ['book' => ['author' => $extra->author ?? null, 'title' => $extra->book_title ?? null]],
                'anime' => ['anime' => ['anidb' => $ids['anidb'], 'anilist' => self::positive($extra->anilist_id ?? null)]],
                default => [],
            };
        }
        if (in_array('availability', $this->includes, true)) {
            $data['availability'] = [
                'nfo' => self::flag($extra->nfostatus ?? null),
                'preview' => self::flag($extra->haspreview ?? null),
                'password' => self::flag($row->passwordstatus ?? null),
            ];
        }
        if (in_array('artwork', $this->includes, true)) {
            $cover = $extra ? getReleaseCover($extra) : null;
            $data['artwork'] = ['cover' => $cover === asset('assets/images/no-cover.png') ? null : $cover];
        }

        return $data;
    }

    private static function date(mixed $value): ?string
    {
        return empty($value) || str_starts_with((string) $value, '0000-') ? null : Carbon::parse($value)->utc()->toIso8601ZuluString();
    }

    private static function positive(mixed $value): ?int
    {
        return (int) $value > 0 ? (int) $value : null;
    }

    private static function flag(mixed $value): ?bool
    {
        return $value === null || (int) $value < 0 ? null : (int) $value === 1;
    }
}
