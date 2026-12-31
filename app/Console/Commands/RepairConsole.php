<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Category;
use App\Services\Categorization\CategorizationPipeline;
use App\Services\Categorization\ConsoleReview;
use App\Services\NameFixing\ReleaseUpdateService;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class RepairConsole extends Command
{
    protected $signature = 'releases:repair-console
        {--category=* : Restrict to current category IDs}
        {--release-id=* : Restrict to release IDs}
        {--guid=* : Restrict to release GUIDs}
        {--days= : Only releases posted within this many days}
        {--limit= : Maximum candidates to inspect}
        {--batch=100 : Releases per query (1-1000)}
        {--include-misplaced : Include modern console candidates outside Console (requires days, IDs or GUIDs)}
        {--dry-run : Preview only (default)}
        {--execute : Apply high-confidence category changes}';

    protected $description = 'Review console categories using stored release evidence, without renaming releases';

    public function handle(CategorizationPipeline $pipeline, ReleaseUpdateService $updates): int
    {
        $execute = (bool) $this->option('execute');
        $outside = (bool) $this->option('include-misplaced');
        $ids = (array) $this->option('release-id');
        $guids = (array) $this->option('guid');
        $categories = (array) $this->option('category');
        $days = $this->option('days');
        if ($execute && $this->option('dry-run')) {
            $this->error('Choose either --execute or --dry-run.');

            return self::INVALID;
        }
        foreach ([$days, $this->option('limit'), $this->option('batch'), ...$categories, ...$ids] as $value) {
            if ($value !== null && ! filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
                $this->error('IDs, days, limit and batch must be positive integers.');

                return self::INVALID;
            }
        }
        $batch = (int) $this->option('batch');
        if ($batch > 1000 || in_array('', array_map('trim', $guids), true)) {
            $this->error('Use a batch size up to 1000 and nonempty GUIDs.');

            return self::INVALID;
        }
        if ($outside && ! $ids && ! $guids && $days === null) {
            $this->error('Use --days, --release-id or --guid with --include-misplaced.');

            return self::INVALID;
        }
        if (! $outside && array_filter($categories, static fn ($id): bool => ! ConsoleReview::isConsole((int) $id))) {
            $this->error('Use --include-misplaced for categories outside Console.');

            return self::INVALID;
        }

        if ($execute) {
            $expected = [Category::GAME_SWITCH => 'Nintendo Switch', Category::GAME_XBOX_SERIES => 'Xbox Series X/S', Category::GAME_PS5 => 'PS5'];
            $installed = DB::table('categories')->where('root_categories_id', Category::GAME_ROOT)
                ->whereIn('id', array_keys($expected))->pluck('title', 'id')->all();
            if (array_diff_assoc($expected, $installed)) {
                $this->error('Install the modern Console categories before applying corrections.');

                return self::FAILURE;
            }
        }

        $query = DB::table('releases as r')
            ->join('usenet_groups as g', 'g.id', '=', 'r.groups_id')
            ->leftJoin('predb as p', 'p.id', '=', 'r.predb_id')
            ->select(['r.id', 'r.guid', 'r.name', 'r.searchname', 'r.categories_id', 'r.predb_id', 'r.groups_id', 'r.isrenamed',
                'r.additional_pp_claim_token', 'r.nzb_creation_claim_token', 'g.name as group_name', 'p.title as predb_title',
                ...array_map(static fn (string $field): string => 'r.'.$field, ConsoleReview::METADATA)]);
        if (! $outside || (! $ids && ! $guids)) {
            $query->where(function (Builder $scope) use ($outside): void {
                $scope->whereBetween('r.categories_id', [Category::GAME_ROOT, Category::GAME_OTHER]);
                if ($outside) {
                    foreach (['PS5', 'PS4', 'PlayStation', 'PPSA', 'CUSA', 'NSW', 'Switch', 'NSP', 'XCI', 'Xbox', 'XBSX', 'XSX', 'XSS'] as $tag) {
                        $scope->orWhere('r.searchname', 'like', '%'.$tag.'%');
                    }
                }
            });
        }
        foreach (['r.id' => $ids, 'r.guid' => $guids, 'r.categories_id' => $categories] as $field => $values) {
            if ($values !== []) {
                $query->whereIn($field, $values);
            }
        }
        if ($days !== null) {
            $query->where('r.postdate', '>=', now()->subDays((int) $days));
        }
        if ($this->option('limit') !== null) {
            $query->limit((int) $this->option('limit'));
        }

        $counts = ['unchanged' => 0, 'review' => 0, 'repair' => 0, 'applied' => 0, 'skipped' => 0];
        $transitions = [];
        $this->info($execute ? 'Applying verified corrections' : 'Dry run (use --execute to apply)');
        $query->chunkByIdDesc($batch, function (Collection $rows) use ($execute, $pipeline, $updates, &$counts, &$transitions): void {
            $ids = $rows->pluck('id');
            $files = DB::table('release_files')->whereIn('releases_id', $ids)->orderByDesc('size')
                ->get(['releases_id', 'name'])->groupBy('releases_id');
            $heights = DB::table('video_data')->whereIn('releases_id', $ids)->groupBy('releases_id')
                ->selectRaw('releases_id, MAX(videoheight) as height')->pluck('height', 'releases_id');
            $report = [];
            foreach ($rows as $row) {
                $decision = ConsoleReview::inspect($pipeline, $row, $files->get($row->id)?->pluck('name')->all() ?? [],
                    (int) $heights->get($row->id, 0));
                $status = $decision->status;
                $reason = $decision->reason;
                if ($execute && $status === 'repair') {
                    $result = $updates->applyConsoleReview($row, $decision);
                    $status = $result->written() ? 'applied' : 'skipped';
                    if ($status === 'skipped') {
                        $reason = $result->name;
                    }
                }
                $counts[$status]++;
                if ($status === 'repair' || $status === 'applied') {
                    $change = $row->categories_id.' → '.$decision->category;
                    $transitions[$change] = ($transitions[$change] ?? 0) + 1;
                }
                $report[] = [$row->id, $status, $row->searchname, $row->categories_id, $decision->category ?? '-', $reason];
            }
            $this->table(['ID', 'Status', 'Title', 'Current', 'Proposed', 'Evidence'], $report);
        }, 'r.id', 'id');

        foreach ($transitions + $counts as $label => $count) {
            $this->line($label.' '.$count);
        }

        return self::SUCCESS;
    }
}
