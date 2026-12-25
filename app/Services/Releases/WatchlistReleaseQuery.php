<?php

declare(strict_types=1);

namespace App\Services\Releases;

use App\Enums\WatchlistType;
use App\Models\Category;
use App\Models\Release;
use App\Services\Categorization\SecondaryCategories;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

final readonly class WatchlistReleaseQuery
{
    public function __construct(private ReleaseBrowseService $browse) {}

    /**
     * @param  list<WatchlistType>  $types
     * @param  array<int, int|string>  $excluded
     * @return LengthAwarePaginator<int, Release>
     */
    public function page(int $userId, array $types, array $excluded, string $order, int $page, int $perPage): LengthAwarePaginator
    {
        [$field, $direction] = $this->browse->getBrowseOrder($order);
        $total = 0;
        $parts = [];
        $offset = ($page - 1) * $perPage;
        foreach ($types as $type) {
            $query = $this->matching($userId, $type, $excluded, false);
            $total += $query->count();
            $parts[] = $query->select('r.id', 'r.'.$field)->orderBy('r.'.$field, $direction)
                ->orderByDesc('r.id')->limit($offset + $perPage);
        }

        $rows = new Collection;
        if ($total > $offset) {
            $ids = $this->combine($parts)->orderBy($field, $direction)->orderByDesc('id')->offset($offset)->limit($perPage);
            $rows = Release::query()->from('releases as r')
                ->joinSub($ids, 'page', 'page.id', '=', 'r.id')
                ->leftJoin('categories as c', 'c.id', '=', 'r.categories_id')
                ->leftJoin('root_categories as cp', 'cp.id', '=', 'c.root_categories_id')
                ->leftJoin('usenet_groups as g', 'g.id', '=', 'r.groups_id')
                ->select(['r.id', 'r.guid', 'r.searchname', 'r.postdate', 'r.adddate', 'r.categories_id', 'r.size',
                    'r.totalpart', 'r.fromname', 'r.passwordstatus', 'r.grabs', 'r.comments', 'r.videos_id', 'r.imdbid',
                    'r.haspreview', 'r.jpgstatus', 'r.nfostatus', 'g.name as group_name'])
                ->selectRaw(SecondaryCategories::PROJECTION)
                ->selectRaw("CONCAT(cp.title, ' > ', c.title) AS category_name")
                ->orderBy('page.'.$field, $direction)->orderByDesc('page.id')->get();
        }

        return (new LengthAwarePaginator($rows, $total, $perPage, $page, ['path' => route('watchlist.releases')]))->withQueryString();
    }

    /** @param  array<int, int|string>  $excluded */
    public function feedIds(int $userId, array $excluded, int $limit, int $airDate): Builder
    {
        $parts = [];
        foreach (WatchlistType::cases() as $type) {
            $query = $this->matching($userId, $type, $excluded, true);
            if ($type === WatchlistType::Tv && $airDate >= 0) {
                $query->join('tv_episodes as e', 'e.id', '=', 'r.tv_episodes_id')
                    ->where('e.firstaired', '>=', today()->subDays(min($airDate, 365000))->toDateString());
            }
            $parts[] = $query->select('r.id', 'r.postdate')->orderByDesc('r.postdate')->limit($limit);
        }

        return $this->combine($parts)->orderByDesc('postdate')->limit($limit);
    }

    /** @param  array<int, int|string>  $excluded */
    private function matching(int $userId, WatchlistType $type, array $excluded, bool $feed): Builder
    {
        $column = $type->column();

        // MariaDB can otherwise start with every password-eligible release.
        // Both identifier columns are fixed by the enum, never request input.
        $query = DB::connection()->getDriverName() === 'sqlite'
            ? DB::table('watchlist_items as w')->join('releases as r', 'r.'.$column, '=', 'w.'.$column)
            : DB::query()->fromRaw("watchlist_items w STRAIGHT_JOIN releases r ON r.{$column} = w.{$column}");

        return $query->where('w.users_id', $userId)->where('w.media_type', $type->value)
            ->where('w.'.$column, '<>', $type === WatchlistType::Movie ? '' : 0)
            ->whereBetween('r.categories_id', [$type->root(), $type === WatchlistType::Movie ? Category::MOVIE_OTHER : Category::TV_OTHER])
            ->whereNotIn('r.categories_id', $excluded)
            ->when(ReleaseCategoryFilter::needsSecondary($excluded), fn (Builder $query) => $query->whereNotExists(
                fn (Builder $extra) => $extra->selectRaw('1')->from('release_categories as rc')
                    ->whereColumn('rc.releases_id', 'r.id')->whereIn('rc.categories_id', $excluded)
            ))
            ->whereRaw("(w.categories IS NULL OR FIND_IN_SET(r.categories_id, REPLACE(w.categories, '|', ',')) > 0
                OR EXISTS (SELECT 1 FROM release_categories rc WHERE rc.releases_id = r.id
                    AND FIND_IN_SET(rc.categories_id, REPLACE(w.categories, '|', ',')) > 0))")
            ->whereRaw('r.passwordstatus '.($feed ? $this->browse->showPasswordsForRss() : $this->browse->showPasswords()));
    }

    /**
     * Category ranges are disjoint and each user can track a title only once.
     * Bound both branches before the global sort, even for long-running shows.
     *
     * @param  list<Builder>  $parts
     */
    private function combine(array $parts): Builder
    {
        $union = DB::query()->fromSub($parts[0], 'first_type');
        if (isset($parts[1])) {
            $union->unionAll(DB::query()->fromSub($parts[1], 'second_type'));
        }

        return DB::query()->fromSub($union, 'matches');
    }
}
