<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Category;
use App\Models\MovieInfo;
use App\Models\Release;
use App\Services\MovieService;
use App\Services\Releases\ReleaseBrowseService;
use App\Support\ReleaseSearchIndexSync;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class MovieReverifyMatches extends Command
{
    protected $signature = 'movie:reverify-matches
                            {--dry-run : Only report mismatches without changing anything}
                            {--searchname= : Check one movie release by its exact search name}
                            {--release-id= : Check one movie release by numeric ID}
                            {--limit= : Maximum number of releases to check}
                            {--repair-links : Requeue releases whose IMDb lookup failed but kept an old movieinfo link, and link releases to existing movieinfo rows}';

    protected $description = 'Re-verify movie release IMDb matches against the title/year parsed from their searchname';

    public function handle(MovieService $movieService): int
    {
        $movieService->echooutput = false;

        $dryRun = (bool) $this->option('dry-run');
        $limit = $this->option('limit');
        $limit = is_numeric($limit) && (int) $limit > 0 ? (int) $limit : null;

        $byId = $this->input->hasParameterOption('--release-id');
        $byName = $this->input->hasParameterOption('--searchname');
        $targeted = $byId || $byName;

        if (($byId && $byName) || ($targeted && $this->option('repair-links'))) {
            $this->error('Use only one of --release-id, --searchname or --repair-links.');

            return self::FAILURE;
        }

        if ($this->option('repair-links')) {
            return $this->repairLinks($dryRun, $limit);
        }

        $query = $this->movieReleases()->select(['id', 'searchname', 'imdbid', 'movieinfo_id']);
        if ($targeted) {
            $id = filter_var($this->option('release-id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $name = (string) $this->option('searchname');
            if (($byId && $id === false) || ($byName && trim($name) === '')) {
                $this->error('Supply a positive --release-id or a non-empty --searchname.');

                return self::FAILURE;
            }

            // Resolve the target before applying any limit or IMDb filter. A
            // duplicate name must never silently select the first matching row.
            $targets = ($byId ? $query->whereKey($id) : $query->where('searchname', $name))->limit(2)->get();
            if ($targets->isEmpty()) {
                $this->error('No movie release matched the supplied selector.');

                return self::FAILURE;
            }
            if ($targets->count() > 1) {
                $this->error('Multiple movie releases matched. Use --release-id to select one. First IDs: '.$targets->pluck('id')->implode(', '));

                return self::FAILURE;
            }
        } else {
            $query->whereNotNull('imdbid')
                ->where('imdbid', '<>', '')
                ->whereNotIn('imdbid', imdb_id_pending_values());
            if ($limit !== null) {
                $query->limit($limit);
            }
        }

        $checked = $skipped = $mismatched = $reset = 0;
        $process = function (Collection $releases) use (&$checked, &$skipped, &$mismatched, &$reset, $movieService, $dryRun, $targeted): void {
            $movies = MovieInfo::query()
                ->whereIn('imdbid', $releases->pluck('imdbid')->uniqueStrict()->all())
                ->get(['imdbid', 'title', 'year'])
                ->keyBy('imdbid');

            foreach ($releases as $release) {
                $checked++;
                $movie = $movies->get($release->imdbid);
                $result = $movie === null ? null : $movieService->verifyReleaseMovieMatch($release->searchname, $movie);
                $description = "release {$release->id} ({$release->searchname})";
                if ($movie !== null) {
                    $description .= " matched to tt{$release->imdbid} — {$movie->title} ({$movie->year})";
                }

                if ($result === null) {
                    $skipped++;
                    if ($targeted || $this->output->isVerbose()) {
                        $this->line("Unverifiable: {$description}".($movie === null ? ' (no local movie metadata)' : ''));
                    }
                } elseif ($result) {
                    if ($targeted) {
                        $this->info("Match: {$description}");
                    }
                } else {
                    $mismatched++;
                    $this->warn("Mismatch: {$description}");
                    if (! $dryRun && $this->resetMismatch($release)) {
                        $reset++;
                    }
                }
            }
        };

        if (isset($targets)) {
            $process($targets);
        } else {
            $query->chunkById(500, $process);
        }

        $this->info("Checked {$checked} movie releases, skipped {$skipped} unverifiable, found {$mismatched} mismatches.");
        if ($dryRun) {
            $this->info('Dry run: no changes made.');
        } elseif ($mismatched > 0) {
            if ($reset > 0) {
                ReleaseBrowseService::bumpCacheVersion();
            }
            $this->info("Reset imdbid/movieinfo_id for {$reset} mismatched releases.");
        }

        return self::SUCCESS;
    }

    private function resetMismatch(Release $release): bool
    {
        // A worker or an admin may have corrected the link since we read it.
        $changed = $this->movieReleases()->whereKey($release->id)
            ->where('searchname', $release->searchname)
            ->where('imdbid', $release->imdbid)
            ->where('movieinfo_id', $release->movieinfo_id)
            ->update(['imdbid' => null, 'movieinfo_id' => null]);

        if ($changed === 0) {
            $this->warn("Skipped release {$release->id} because it changed during verification.");

            return false;
        }

        ReleaseSearchIndexSync::forIds([$release->id]);

        return true;
    }

    /**
     * A rename used to reset imdbid but keep movieinfo_id, and a failed lookup then stored
     * imdbid = '' next to the old (usually wrong) movie. Those releases get a fresh lookup.
     * Releases whose imdbid already has a movieinfo row but no link get linked to it.
     */
    private function repairLinks(bool $dryRun, ?int $limit): int
    {
        $stale = $this->movieReleases()
            ->where('imdbid', '')
            ->where('movieinfo_id', '>', 0);

        $unlinked = $this->movieReleases()
            ->whereNotNull('imdbid')
            ->where('imdbid', '<>', '')
            ->whereNotIn('imdbid', imdb_id_pending_values())
            ->where(static function (Builder $query): void {
                $query->whereNull('movieinfo_id')->orWhere('movieinfo_id', 0);
            })
            ->whereExists(static function ($query): void {
                $query->selectRaw('1')->from('movieinfo')->whereColumn('movieinfo.imdbid', 'releases.imdbid');
            });

        $requeued = $this->eachChunk($stale, ['id'], $dryRun, $limit, static function (Collection $releases): void {
            Release::query()->whereIn('id', $releases->pluck('id'))->update(['imdbid' => null, 'movieinfo_id' => null]);
        });

        $linked = $this->eachChunk($unlinked, ['id', 'imdbid'], $dryRun, $limit, static function (Collection $releases): void {
            $movieInfoIds = MovieInfo::query()
                ->whereIn('imdbid', $releases->pluck('imdbid')->unique()->values())
                ->pluck('id', 'imdbid');

            foreach ($releases->groupBy('imdbid') as $imdbId => $group) {
                $movieInfoId = $movieInfoIds[$imdbId] ?? null;
                if ($movieInfoId === null) {
                    continue;
                }

                Release::query()
                    ->whereIn('id', $group->pluck('id'))
                    ->where(static function (Builder $query): void {
                        $query->whereNull('movieinfo_id')->orWhere('movieinfo_id', 0);
                    })
                    ->update(['movieinfo_id' => $movieInfoId]);
            }
        });

        if (! $dryRun && $requeued + $linked > 0) {
            ReleaseBrowseService::bumpCacheVersion();
        }

        $this->table(['Repair', $dryRun ? 'Would change' : 'Changed'], [
            ['Stale movie links requeued for lookup', number_format($requeued)],
            ['Releases linked to existing movieinfo', number_format($linked)],
        ]);

        return self::SUCCESS;
    }

    /**
     * @return Builder<Release>
     */
    private function movieReleases(): Builder
    {
        return Release::query()->whereBetween('categories_id', [Category::MOVIE_ROOT, Category::MOVIE_OTHER]);
    }

    /**
     * Walk the matching releases in id order and repair each chunk, then sync it to the search index.
     *
     * @param  Builder<Release>  $query
     * @param  list<string>  $columns
     * @param  callable(Collection<int, Release>): void  $repair
     */
    private function eachChunk(Builder $query, array $columns, bool $dryRun, ?int $limit, callable $repair): int
    {
        if ($dryRun) {
            $count = (clone $query)->count();

            return $limit === null ? $count : min($count, $limit);
        }

        $changed = 0;
        $query->select($columns)->chunkById(500, function (Collection $releases) use ($repair, $limit, &$changed): bool {
            if ($limit !== null) {
                $releases = $releases->take($limit - $changed);
            }

            $repair($releases);
            ReleaseSearchIndexSync::forIds($releases->pluck('id')->all());
            $changed += $releases->count();

            return $limit === null || $changed < $limit;
        });

        return $changed;
    }
}
