<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\WatchlistType;
use App\Models\Category;
use App\Models\MovieInfo;
use App\Models\User;
use App\Models\Video;
use App\Models\WatchlistItem;
use App\Services\Configuration\ConfigurationProvider;
use Illuminate\Pagination\LengthAwarePaginator;

final class WatchlistService
{
    /** @return list<WatchlistType> */
    public function allowedTypes(User $user): array
    {
        $permissions = $user->getDirectPermissions()->pluck('name');

        return array_values(array_filter(WatchlistType::cases(), static fn (WatchlistType $type): bool => $permissions->contains($type->permission())));
    }

    /**
     * @param  list<WatchlistType>  $types
     * @return array<string, int>
     */
    public function counts(User $user, array $types): array
    {
        return $user->watchlistItems()->whereIn('media_type', $types)
            ->groupBy('media_type')->toBase()->selectRaw('media_type, COUNT(*) AS total')->pluck('total', 'media_type')->all();
    }

    /**
     * @param  list<WatchlistType>  $types
     * @return LengthAwarePaginator<int, WatchlistItem>
     */
    public function titles(User $user, array $types, int $perPage, int $page, string $search = ''): LengthAwarePaginator
    {
        return $user->watchlistItems()->whereIn('media_type', $types)
            ->leftJoin('movieinfo as m', 'm.imdbid', '=', 'watchlist_items.imdbid')
            ->leftJoin('videos as v', 'v.id', '=', 'watchlist_items.videos_id')
            ->leftJoin('tv_info as ti', 'ti.videos_id', '=', 'watchlist_items.videos_id')
            ->when($search !== '', fn ($query) => $query->whereRaw('INSTR(LOWER(COALESCE(m.title, v.title)), LOWER(?)) > 0', [$search]))
            ->select(['watchlist_items.*', 'm.year', 'm.genre', 'm.director', 'm.cover', 'v.started', 'ti.publisher', 'ti.image'])
            ->selectRaw('COALESCE(m.title, v.title) AS title, COALESCE(m.plot, ti.summary) AS summary')
            ->orderBy('title')->orderBy('watchlist_items.id')
            ->paginate($perPage, ['*'], 'page', $page)->withQueryString();
    }

    /** @return array<int, string> */
    public function categories(WatchlistType $type, bool $adding = false): array
    {
        $disabled = $type === WatchlistType::Movie ? Category::MOVIE_WEBDL : Category::TV_WEBDL;
        $hideWebDl = $adding && (int) app(ConfigurationProvider::class)->ingestion()->categorizeWebDl === 0;

        return Category::query()->where('root_categories_id', $type->root())
            ->when($hideWebDl, fn ($query) => $query->where('id', '!=', $disabled))
            ->orderBy('id')->pluck('title', 'id')->all();
    }

    /**
     * Fetch membership once for both desktop and mobile release controls.
     *
     * @param  iterable<mixed>  $results
     * @return array<string, true>
     */
    public function followedReleases(User $user, iterable $results): array
    {
        $movies = $shows = [];
        foreach ($results as $release) {
            if (! empty($release->imdbid)) {
                $movies[] = $release->imdbid;
            }
            if (! empty($release->videos_id)) {
                $shows[] = $release->videos_id;
            }
        }
        if (! $movies && ! $shows) {
            return [];
        }

        $followed = [];
        $items = $user->watchlistItems()->where(function ($query) use ($movies, $shows): void {
            $query->whereIn('imdbid', array_unique($movies))->orWhereIn('videos_id', array_unique($shows));
        })->get(['media_type', 'imdbid', 'videos_id']);
        foreach ($items as $item) {
            $followed[$item->media_type->value.':'.($item->imdbid ?? $item->videos_id)] = true;
        }

        return $followed;
    }

    public function title(WatchlistType $type, string $identifier): MovieInfo|Video
    {
        return $type === WatchlistType::Movie
            ? MovieInfo::query()->where('imdbid', $identifier)->firstOrFail()
            : Video::query()->whereKey($identifier)->firstOrFail();
    }

    public function find(User $user, WatchlistType $type, string $identifier): ?WatchlistItem
    {
        return $user->watchlistItems()->where($type->column(), $identifier)->first();
    }

    public function add(User $user, WatchlistType $type, string $identifier, ?string $categories): void
    {
        $this->title($type, $identifier);
        $user->watchlistItems()->firstOrCreate([$type->column() => $identifier], [
            'media_type' => $type,
            'categories' => $categories,
        ]);
    }
}
