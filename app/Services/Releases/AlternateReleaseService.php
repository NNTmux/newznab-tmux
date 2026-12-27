<?php

declare(strict_types=1);

namespace App\Services\Releases;

use App\Facades\Search;
use App\Models\DnzbFailure;
use App\Models\User;
use App\Services\Nzb\NzbService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use stdClass;

final class AlternateReleaseService
{
    private const int LIMIT = 100;

    private const array COLUMNS = [
        'r.id', 'r.guid', 'r.searchname', 'r.categories_id', 'r.imdbid', 'r.videos_id',
        'r.tv_episodes_id', 'r.anidbid', 'r.predb_id', 'r.size', 'r.completion', 'r.postdate',
    ];

    /** Record the report even when no replacement exists. Only /getnzb charges a grab. */
    public function reportAndFind(string $guid, int $userId): ?string
    {
        $row = DB::table('releases as r')->where('r.guid', $guid)->first(self::COLUMNS);
        if ($row === null) {
            return null;
        }

        DnzbFailure::insertOrIgnore(['release_id' => $row->id, 'users_id' => $userId, 'failed' => 1]);
        $original = new AlternateRelease($row);
        $excluded = User::getCachedCategoryExclusionById($userId);
        $query = $this->eligible($original, $excluded, $userId);
        $candidates = collect();

        foreach ($this->identifiers($original) as $field => $values) {
            $candidates = $candidates->concat((clone $query)->whereIn('r.'.$field, $values)
                ->orderByDesc('r.postdate')->orderByDesc('r.id')->get());
        }

        $ids = $this->searchIds($original, $excluded);
        if ($ids !== []) {
            $candidates = $candidates->concat((clone $query)->whereIn('r.id', $ids)->get());
        }

        $best = $this->bestAvailable($original, $candidates->unique('id'));
        if ($best !== null && (int) $best->reports === 0) {
            return $best->guid;
        }

        // A stale or unavailable index may omit even an exact repost. Keep the
        // searchname index usable: anchor the literal prefix and vary separators.
        $prefixes = $this->namePrefixes($original);
        if ($prefixes !== []) {
            $fallback = $query->where(static function (Builder $names) use ($prefixes): void {
                foreach ($prefixes as $prefix) {
                    $names->orWhereRaw("r.searchname LIKE ? ESCAPE '!'", [strtr($prefix, ['!' => '!!', '_' => '!_', '%' => '!%']).'%']);
                }
            })->orderBy('r.searchname')->orderBy('r.id')->get();
            if ($best !== null) {
                $fallback->push($best);
            }
            $best = $this->bestAvailable($original, $fallback->unique('id'));
        }

        return $best?->guid;
    }

    /** @param list<int> $excluded */
    private function eligible(AlternateRelease $original, array $excluded, int $userId): Builder
    {
        return DB::table('releases as r')->select(self::COLUMNS)
            ->selectRaw('(SELECT COUNT(*) FROM dnzb_failures df WHERE df.release_id = r.id AND df.failed > 0) AS reports')
            ->where('r.id', '<>', $original->row->id)
            ->where('r.nzbstatus', NzbService::NZB_ADDED)
            ->where('r.passwordstatus', '<=', ReleaseSearchService::PASSWD_NONE)
            ->whereIn('r.categories_id', $original->categories())
            ->whereRaw(ReleaseCategoryFilter::sql($excluded, true))
            ->whereNotExists(static fn (Builder $q) => $q->selectRaw('1')->from('dnzb_failures as mine')
                ->whereColumn('mine.release_id', 'r.id')->where('mine.users_id', $userId)->where('mine.failed', '>', 0))
            ->limit(self::LIMIT);
    }

    /** @return array<string, list<int|string>> */
    private function identifiers(AlternateRelease $original): array
    {
        $row = $original->row;
        if ($original->imdb !== '') {
            $id = $original->imdb;
            $padded = str_pad($id, 7, '0', STR_PAD_LEFT);

            return ['imdbid' => array_values(array_unique([$row->imdbid, $id, $padded, 'tt'.$padded, str_pad($id, 8, '0', STR_PAD_LEFT)]))];
        }
        if ($original->isTv()) {
            if ($row->tv_episodes_id > 0) {
                return ['tv_episodes_id' => [$row->tv_episodes_id]];
            }
            if ($row->anidbid > 0) {
                return ['anidbid' => [$row->anidbid]];
            }
            if ($row->videos_id > 0) {
                return ['videos_id' => [$row->videos_id]];
            }
        }

        return $row->predb_id > 0 ? ['predb_id' => [$row->predb_id]] : [];
    }

    /**
     * @param  list<int>  $excluded
     * @return list<int>
     */
    private function searchIds(AlternateRelease $original, array $excluded): array
    {
        $term = $original->title !== '' && $original->reference !== ''
            ? $original->title.' '.$original->reference : $original->name;
        $term = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $term));
        if ($term === '') {
            return [];
        }

        try {
            $result = Search::searchReleasesFiltered([
                'phrases' => ['searchname' => $term],
                'category_ids' => $original->categories(),
                'excluded_category_ids' => $excluded,
                'try_fuzzy' => false,
                'password_allow_rar' => false,
            ], self::LIMIT);
        } catch (\Exception $exception) {
            Log::warning('Alternate NZB search unavailable', ['exception' => $exception::class]);

            return [];
        }

        return $result['ids'];
    }

    /** @return list<string> */
    private function namePrefixes(AlternateRelease $original): array
    {
        $raw = trim($original->row->searchname);
        if ($raw === '') {
            return [];
        }

        $prefix = $raw;
        if ($original->title !== '' && $original->reference !== '') {
            $prefix = $original->title.' '.$original->reference;
            // Preserve leading articles and punctuation stripped by the comparison normalizer.
            if (preg_match('/^.+?[. _(-]'.preg_quote($original->reference, '/').'\b/iu', $raw, $hit)) {
                $prefix = $hit[0];
            }
        }

        // Use literal separator variants. "The_Show%" with an unescaped underscore
        // would scan every release starting with "The".
        $prefixes = [$raw, $prefix];
        foreach (['.', ' ', '_', '-'] as $separator) {
            $prefixes[] = (string) preg_replace('/[. _-]+/', $separator, $prefix);
        }

        return array_values(array_unique($prefixes));
    }

    /** @param iterable<stdClass> $candidates */
    private function bestAvailable(AlternateRelease $original, iterable $candidates): ?stdClass
    {
        $ranked = [];
        foreach ($candidates as $row) {
            if ($row->reports >= 2) {
                continue;
            }
            $rank = $original->rank(new AlternateRelease($row));
            if ($rank !== null) {
                $ranked[] = [$rank, $row];
            }
        }

        usort($ranked, static fn (array $left, array $right): int => $right[0] <=> $left[0]);
        foreach ($ranked as [, $row]) {
            $nzbs ??= app(NzbService::class);
            if ($nzbs->nzbPath($row->guid) !== false) {
                return $row;
            }
        }

        return null;
    }
}
