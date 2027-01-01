<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Facades\Search;
use App\Services\Categorization\CategorizationPipeline;
use App\Services\Categorization\MiscReview;
use App\Services\Categorization\SecondaryCategories;
use App\Services\Releases\ReleaseBrowseService;
use App\Services\Search\Support\ReleaseIndexProjection;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

class RepairMisc extends Command
{
    protected $signature = 'releases:repair-misc
        {--guid= : Only inspect this release}
        {--category= : Restrict to Other Misc (10) or Hashed (20)}
        {--limit= : Maximum releases to inspect, newest first}
        {--batch=250 : Releases per batch (1-1000)}
        {--details : Show individual decisions}
        {--execute : Save verified category changes (default is preview)}';

    protected $description = 'Review and repair verified Misc and Hashed releases without renaming them';

    private const array COLUMNS = ['id', 'guid', 'categories_id', 'groups_id', 'searchname', 'name', 'fromname', 'predb_id',
        'isrenamed', 'iscategorized', 'additional_pp_claim_token', 'additional_pp_claimed_at', 'passwordstatus', 'rarinnerfilecount'];

    public function handle(CategorizationPipeline $pipeline): int
    {
        $category = $this->option('category');
        $guid = $this->option('guid');
        $execute = (bool) $this->option('execute');
        $details = $this->option('details') || $guid !== null;
        // A bare filter must not turn a targeted repair into an unrestricted run.
        foreach (['category', 'guid', 'limit'] as $option) {
            if ($this->input->hasParameterOption('--'.$option) && $this->option($option) === null) {
                $this->error("Supply a value for --$option.");

                return self::INVALID;
            }
        }
        foreach (['limit', 'batch'] as $option) {
            $value = $this->option($option);
            if ($value !== null && ! filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
                $this->error('Limit and batch must be positive integers.');

                return self::INVALID;
            }
        }
        $batch = (int) $this->option('batch');
        if ($batch > 1000 || ($category !== null && ! in_array((string) $category, ['10', '20'], true))
            || ($guid !== null && trim($guid) === '')) {
            $this->error('Use category 10 or 20, a nonempty GUID and a batch size up to 1000.');

            return self::INVALID;
        }

        $query = DB::table('releases')->select(self::COLUMNS)
            ->whereIn('categories_id', $category === null ? MiscReview::CATEGORIES : [(int) $category]);
        if ($guid !== null) {
            $query->where('guid', $guid);
        }
        if ($this->option('limit') !== null) {
            $query->limit((int) $this->option('limit'));
        }

        $this->info($execute ? 'Applying verified repairs' : 'Preview only. Use --execute to save verified repairs.');
        $inspected = $proposed = $updated = $skipped = $failed = $unresolved = 0;
        $decisions = [];
        try {
            $query->chunkByIdDesc($batch, function (Collection $rows) use ($pipeline, $execute, $details, &$inspected, &$proposed,
                &$updated, &$skipped, &$failed, &$unresolved, &$decisions): void {
                $groups = DB::table('usenet_groups')->whereIn('id', $rows->pluck('groups_id'))->pluck('name', 'id');
                $files = DB::table('release_files')->whereIn('releases_id', $rows->pluck('id'))
                    ->get(['releases_id', 'name'])->groupBy('releases_id');

                $saved = [];
                foreach ($rows as $row) {
                    $inspected++;
                    $id = (int) $row->id;
                    $group = $groups->get($row->groups_id);
                    $names = $files->get($id, collect())->pluck('name')->all();
                    try {
                        $skip = match (true) {
                            $row->additional_pp_claim_token !== null || $row->additional_pp_claimed_at !== null => 'Active processing claim',
                            $group === null => 'Missing group',
                            (int) $row->passwordstatus > 0 => 'Password protected',
                            (int) $row->rarinnerfilecount > count($names) => 'Incomplete listing',
                            default => null,
                        };
                        if ($skip !== null) {
                            $review = new MiscReview($skip);
                            $skipped++;
                        } else {
                            $review = MiscReview::inspect($pipeline, $row->searchname, $row->groups_id, $group, $names, (string) $row->name, (string) $row->fromname);
                            if ($review->category === null) {
                                $unresolved++;
                            }
                        }
                        $move = $row->categories_id.' -> '.($review->category ?? 'unchanged').' / '.$review->reason;
                        $decisions[$move] = ($decisions[$move] ?? 0) + 1;
                        if ($details) {
                            $this->line("#$id $row->guid $row->searchname  $move");
                        }
                        if ($review->category === null) {
                            continue;
                        }
                        $proposed++;
                        if (! $execute) {
                            continue;
                        }
                        if (! $this->apply($row, $group, $names, $review->category)) {
                            $skipped++;
                            $this->warn("#$id changed during review. Skipped.");

                            continue;
                        }
                        $updated++;
                        $saved[] = $id;
                    } catch (Throwable $exception) {
                        $failed++;
                        $this->error("#$id review or write failed — ".$exception->getMessage());
                    }
                }
                if ($saved !== []) {
                    $failed += $this->refreshSearch($saved);
                }
            });
        } finally {
            if ($updated > 0) {
                ReleaseBrowseService::bumpCacheVersion();
            }
        }

        arsort($decisions);
        foreach ($decisions as $move => $count) {
            $this->line("$move  $count");
        }
        $this->info("Inspected $inspected, proposed $proposed, updated $updated, unresolved $unresolved, skipped $skipped, failed $failed.");
        if ($guid !== null && $inspected === 0) {
            $this->warn('No matching release in the selected Misc categories.');
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** Both drivers report bulk results, including errors swallowed by individual updateRelease calls.
     * @param  list<int>  $ids
     */
    private function refreshSearch(array $ids): int
    {
        try {
            $documents = ReleaseIndexProjection::query()->whereIn('r.id', $ids)->get()
                ->map(static fn (object $row): array => (array) $row)->all();
            $result = Search::bulkInsertReleases($documents);
            $missing = max((int) $result['errors'], count($ids) - (int) $result['success']);
            if ($missing === 0) {
                return 0;
            }
            $message = "$missing unconfirmed updates";
        } catch (Throwable $exception) {
            $missing = count($ids);
            $message = $exception->getMessage();
        }
        $this->error("Categories saved, search refresh failed — $message. Reindex batch ".implode(', ', $ids));

        return $missing;
    }

    /** The decision is valid only while every input still matches the batch snapshot.
     * @param  list<string>  $names
     */
    private function apply(object $row, string $group, array $names, int $target): bool
    {
        return DB::transaction(function () use ($row, $group, $names, $target): bool {
            $stored = DB::table('releases')->where('id', $row->id)->lockForUpdate()->first(self::COLUMNS);
            if ($stored === null || (array) $stored !== (array) $row
                || DB::table('usenet_groups')->where('id', $row->groups_id)->sharedLock()->value('name') !== $group) {
                return false;
            }
            $current = DB::table('release_files')->where('releases_id', $row->id)->lockForUpdate()->pluck('name')->all();
            sort($current);
            sort($names);
            if ($current !== $names) {
                return false;
            }

            DB::table('releases')->where('id', $row->id)->update(['categories_id' => $target, 'iscategorized' => 1]);
            SecondaryCategories::sync((int) $row->id, $target, $row->searchname);

            return true;
        }, 3);
    }
}
