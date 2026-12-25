<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\BookInfo;
use App\Models\Category;
use App\Models\ConsoleInfo;
use App\Models\GamesInfo;
use App\Models\MusicInfo;
use App\Services\Releases\BrowseCache;
use App\Services\Releases\ReleaseBrowseService;
use App\Services\Releases\ReleaseQueryConditions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class CoverCatalogQuery
{
    /**
     * The catalog services supply their existing SQL filters and allow-listed sort fields.
     *
     * @param  BookInfo::class|ConsoleInfo::class|GamesInfo::class|MusicInfo::class  $model
     * @param  array{string, string}  $order
     * @param  array<array-key, mixed>  $categories
     * @param  array<array-key, mixed>  $excluded
     * @return Collection<int, covariant Model>
     */
    public static function page(string $model, ReleaseQueryConditions $filters, array $order, array $categories, array $excluded, int $start, int $limit, int $maxAge = -1): Collection
    {
        $visible = new ReleaseQueryConditions;
        $visible->add('r.passwordstatus '.app(ReleaseBrowseService::class)->showPasswords());
        $visible->addCategories($categories, $excluded);
        $visible->addBounds($maxAge, 0);
        $visibility = $visible->predicate();
        $predicate = $filters->predicate();
        $defaultAudio = $model === MusicInfo::class && $predicate === '' && $order === ['r.postdate', 'desc']
            && $categories === [Category::MUSIC_ROOT] && $excluded === [];
        $where = $visibility.($predicate !== '' ? ' AND '.$predicate : '');
        $bindings = [...$visible->bindings, ...$filters->bindings];
        $key = 'cover_page:'.md5(serialize([ReleaseBrowseService::getCacheVersion(), $model, $where, $bindings, $order, $start, $limit]));

        return BrowseCache::remember($key, (int) config('nntmux.cache_expiry_medium'), static function () use ($model, $where, $bindings, $order, $start, $limit, $visible, $defaultAudio) {
            [$alias, $columns] = match ($model) {
                MusicInfo::class => ['m', 'm.artist, m.releasedate, m.review, m.year, m.genres_id'],
                BookInfo::class => ['boo', 'boo.author, boo.publishdate, boo.overview'],
                ConsoleInfo::class => ['con', 'con.platform, con.esrb, con.releasedate, con.review, con.genres_id, genres.title AS genre'],
                GamesInfo::class => ['gi', 'gi.genres_id, gi.esrb, gi.releasedate, gi.review, '.(DB::connection()->getDriverName() === 'sqlite'
                    ? "CAST(strftime('%Y', gi.releasedate) AS INTEGER)" : 'YEAR(gi.releasedate)').' AS year'],
            };
            $table = (new $model)->getTable();
            $foreignKey = $table.'_id';
            $genreJoin = $model === ConsoleInfo::class ? 'LEFT JOIN genres ON genres.id = con.genres_id' : '';
            [$field, $direction] = $order;

            // MariaDB otherwise scans millions of releases on the unfiltered Audio page.
            $join = 'INNER JOIN';
            if ($defaultAudio) {
                $connection = DB::connection();
                if ($connection instanceof MySqlConnection && $connection->isMaria()) {
                    $join = 'STRAIGHT_JOIN';
                }
            }

            // Group narrow rows. Metadata is constant per title, release metrics use the
            // largest visible value, and the ID stabilizes ties across numbered pages.
            $sortColumn = $field === 'r.postdate' ? '' : ", MAX({$field}) AS sort_value";
            $sort = $field === 'r.postdate' ? 'latest_postdate' : 'sort_value';
            $sql = <<<SQL
                SELECT {$alias}.id, {$alias}.title, {$alias}.cover, {$alias}.publisher, {$alias}.url, {$columns},
                    stats.latest_postdate, stats.total_releases, stats._totalcount
                FROM (
                    SELECT {$alias}.id, MAX(r.postdate) AS latest_postdate, COUNT(r.id) AS total_releases,
                        COUNT(*) OVER () AS _totalcount {$sortColumn}
                    FROM {$table} {$alias}
                    {$join} releases r ON r.{$foreignKey} = {$alias}.id
                    WHERE {$alias}.title != '' AND {$alias}.cover = 1 AND {$where}
                    GROUP BY {$alias}.id
                    ORDER BY {$sort} {$direction}, {$alias}.id ASC
                    LIMIT {$limit} OFFSET {$start}
                ) stats
                INNER JOIN {$table} {$alias} ON {$alias}.id = stats.id
                {$genreJoin}
                ORDER BY stats.{$sort} {$direction}, stats.id ASC
                SQL;

            $items = $model::fromQuery($sql, $bindings);
            if ($items->isEmpty()) {
                return $items;
            }

            $ids = implode(',', array_map('intval', $items->modelKeys()));
            $byTitle = self::latestReleases($foreignKey, $ids, $visible);
            foreach ($items as $item) {
                $item->setAttribute('releases', $byTitle[$item->getKey()] ?? []);
            }

            return $items;
        });
    }

    /** @return array<int, list<\stdClass>> */
    private static function latestReleases(string $foreignKey, string $ids, ReleaseQueryConditions $visible): array
    {
        // Rank before joining per-release details. Several users can report the same failure.
        $releases = DB::select(<<<SQL
            SELECT ranked.id, ranked.{$foreignKey}, ranked.guid, ranked.searchname, ranked.size,
                ranked.postdate, ranked.adddate, ranked.haspreview, ranked.grabs, ranked.comments,
                ranked.totalpart, g.name AS group_name, rn.releases_id AS nfoid,
                (SELECT MAX(df.failed) FROM dnzb_failures df WHERE df.release_id = ranked.id) AS failed_count
            FROM (
                SELECT r.id, r.{$foreignKey}, r.guid, r.searchname, r.size, r.postdate, r.adddate,
                    r.haspreview, r.grabs, r.comments, r.totalpart, r.groups_id,
                    ROW_NUMBER() OVER (PARTITION BY r.{$foreignKey} ORDER BY r.postdate DESC, r.id DESC) AS position_in_title
                FROM releases r
                WHERE r.{$foreignKey} IN ({$ids}) AND {$visible->predicate()}
            ) ranked
            LEFT JOIN usenet_groups g ON g.id = ranked.groups_id
            LEFT JOIN release_nfos rn ON rn.releases_id = ranked.id
            WHERE ranked.position_in_title <= 2
            ORDER BY ranked.{$foreignKey}, ranked.position_in_title
            SQL, $visible->bindings);
        $byTitle = [];
        foreach ($releases as $release) {
            $byTitle[$release->{$foreignKey}][] = $release;
        }

        return $byTitle;
    }
}
