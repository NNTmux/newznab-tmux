<?php

declare(strict_types=1);

namespace App\Services\Categorization;

use App\Models\Category;
use App\Models\Release;
use App\Services\Configuration\ConfigurationProvider;
use App\Services\NameFixing\Extractors\ObfuscatedSubjectExtractor;
use App\Services\Releases\ReleaseBrowseService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Only technical subcategories can participate. The pipeline owns the primary. */
final class SecondaryCategories
{
    private const string SELECT_IDS = '(SELECT GROUP_CONCAT(rc.categories_id) FROM release_categories rc WHERE rc.releases_id = ';

    public const string PROJECTION = self::SELECT_IDS.'r.id) AS secondary_category_ids';

    public const string RELEASE_PROJECTION = self::SELECT_IDS.'releases.id) AS secondary_category_ids';

    public const array MOVIES = [
        Category::MOVIE_SD, Category::MOVIE_HD, Category::MOVIE_UHD, Category::MOVIE_3D,
        Category::MOVIE_BLURAY, Category::MOVIE_DVD, Category::MOVIE_WEBDL, Category::MOVIE_X265,
    ];

    public const array TV = [
        Category::TV_SD, Category::TV_HD, Category::TV_UHD, Category::TV_WEBDL, Category::TV_X265,
    ];

    public static function eligible(int $primary): bool
    {
        return in_array($primary, self::MOVIES, true) || in_array($primary, self::TV, true);
    }

    /** @return list<int> */
    public static function resolve(int $primary, string $name, bool $webDl): array
    {
        if (! self::eligible($primary)) {
            return [];
        }

        $movie = in_array($primary, self::MOVIES, true);
        $name = (new ObfuscatedSubjectExtractor)->extract($name) ?? $name;
        $sd = $movie ? Category::MOVIE_SD : Category::TV_SD;
        $hd = $movie ? Category::MOVIE_HD : Category::TV_HD;
        $uhd = $movie ? Category::MOVIE_UHD : Category::TV_UHD;
        $web = $movie ? Category::MOVIE_WEBDL : Category::TV_WEBDL;
        $resolution = match (true) {
            (bool) preg_match('/\b(?:2160p|4k|uhd|ultra[ -]?hd)\b/i', $name) => $uhd,
            (bool) preg_match('/\b(?:1080[pi]|720p)\b/i', $name) => $hd,
            (bool) preg_match('/\b(?:360|480|540|576)p\b/i', $name) => $sd,
            default => null,
        };
        $source = match (true) {
            $movie && preg_match('/\b(?:blu[ -]?ray|bd[ -]?(?:25|50))\b/i', $name) => Category::MOVIE_BLURAY,
            $movie && preg_match('/\bdvd(?:[ -]?[59]|-?r|rip)?\b/i', $name) => Category::MOVIE_DVD,
            ($webDl || $primary === $web) && preg_match('/\bweb[ -]?(?:dl|rip)\b/i', $name) => $web,
            default => null,
        };

        // A fallback primary (e.g. HD inferred from AVC) is not a second explicit signal.
        $matches = array_filter([
            $resolution,
            $movie && preg_match('/\b3d\b/i', $name) ? Category::MOVIE_3D : null,
            $source,
            preg_match('/\bx265\b/i', $name) ? ($movie ? Category::MOVIE_X265 : Category::TV_X265) : null,
        ]);
        if (count($matches) < 2) {
            return [];
        }
        $skip = [$primary];
        if (in_array($primary, [$sd, $hd, $uhd], true)) {
            $skip = [$sd, $hd, $uhd];
        } elseif (in_array($primary, [Category::MOVIE_BLURAY, Category::MOVIE_DVD, $web], true)) {
            $skip = [Category::MOVIE_BLURAY, Category::MOVIE_DVD, $web];
        }

        return array_slice(array_diff($matches, $skip), 0, 2);
    }

    /** Call on creation or a name/category edit, never from an index rebuild. */
    public static function sync(int $id, int $primary, string $name, bool $creating = false): void
    {
        $ids = self::eligible($primary)
            ? self::resolve($primary, $name, app(ConfigurationProvider::class)->ingestion()->categorizeWebDl)
            : [];
        $removed = $creating ? 0 : DB::table('release_categories')->where('releases_id', $id)->delete();
        if ($ids !== []) {
            DB::table('release_categories')->insert(array_map(static fn (int $category): array => [
                'releases_id' => $id, 'categories_id' => $category,
            ], $ids));
        }
        if ($removed > 0 || $ids !== []) {
            DB::afterCommit(static fn () => ReleaseBrowseService::bumpCacheVersion(60));
        }
    }

    /**
     * Query-builder writes bypass ReleaseObserver. Lock the same rows whose
     * memberships we replace, and let the caller schedule its usual index sync.
     *
     * @param  Builder<Release>  $query
     * @param  array<string,mixed>  $changes
     */
    public static function update(Builder $query, array $changes): int
    {
        return DB::transaction(function () use ($query, $changes): int {
            $rows = (clone $query)->toBase()->lockForUpdate()->get(['id', 'categories_id', 'searchname']);
            if ($rows->isEmpty()) {
                return 0;
            }
            $updated = $query->whereKey($rows->pluck('id')->all())->update($changes);
            foreach ($rows as $row) {
                self::syncChanges($row, $changes);
            }

            return $updated;
        });
    }

    /** @param array<string,mixed> $changes */
    public static function syncChanges(object $stored, array $changes): void
    {
        $old = (int) ($stored->categories_id ?? 0);
        $primary = (int) ($changes['categories_id'] ?? $old);
        $name = (string) ($changes['searchname'] ?? $stored->searchname ?? '');
        if (($primary !== $old || $name !== ($stored->searchname ?? '')) && (self::eligible($old) || self::eligible($primary))) {
            self::sync((int) $stored->id, $primary, $name);
        }
    }

    /** @param iterable<mixed> $rows
     * @return array<int,string>
     */
    public static function labels(iterable $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            foreach (self::ids($row->secondary_category_ids ?? []) as $id) {
                $ids[$id] = $id;
            }
        }

        return $ids === [] ? [] : DB::table('categories')->whereIn('id', $ids)->pluck('title', 'id')->all();
    }

    /** @return list<int> */
    public static function ids(mixed $value): array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }
        $ids = is_array($value) ? $value : explode(',', (string) $value);

        return array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => self::eligible($id))));
    }
}
