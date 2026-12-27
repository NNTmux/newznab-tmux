<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Category;
use App\Services\Configuration\ConfigurationProvider;
use App\Services\NameFixing\PcGameReview;
use App\Services\NameFixing\ReleaseUpdateService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class RepairPcGames extends Command
{
    protected $signature = 'releases:repair-pc-games
        {--release-id=* : Restrict to these release IDs}
        {--guid=* : Restrict to these GUIDs}
        {--days= : Only releases posted within this many days}
        {--limit= : Maximum number of releases to inspect}
        {--batch=100 : Releases per query (1-1000)}
        {--dry-run : Preview only (default)}
        {--execute : Apply high-confidence corrections}';

    protected $description = 'Review PC Games for incorrectly named or categorized releases (dry run by default)';

    public function handle(ReleaseUpdateService $updates, ConfigurationProvider $configuration): int
    {
        if ($this->option('dry-run') && $this->option('execute')) {
            $this->error('Choose either --execute or --dry-run.');

            return self::INVALID;
        }

        $ids = (array) $this->option('release-id');
        $guids = (array) $this->option('guid');
        foreach ([$this->option('days'), $this->option('limit'), $this->option('batch'), ...$ids] as $value) {
            if ($value !== null && ! filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
                $this->error('IDs, days, limit and batch must be positive integers.');

                return self::INVALID;
            }
        }
        $batch = (int) $this->option('batch');
        if ($batch > 1000 || in_array('', $guids, true)) {
            $this->error('Use a batch size up to 1000 and nonempty GUIDs.');

            return self::INVALID;
        }

        $query = DB::table('releases as r')
            ->join('usenet_groups as g', 'g.id', '=', 'r.groups_id')
            ->leftJoin('predb as p', 'p.id', '=', 'r.predb_id')
            ->where('r.categories_id', Category::PC_GAMES)
            ->select(['r.id', 'r.guid', 'r.name', 'r.searchname', 'r.categories_id', 'r.predb_id', 'r.gamesinfo_id',
                'r.groups_id', 'r.isrenamed', 'r.additional_pp_claim_token', 'g.name as group_name', 'p.title as predb_title']);
        if ($ids !== []) {
            $query->whereIn('r.id', $ids);
        }
        if ($guids !== []) {
            $query->whereIn('r.guid', $guids);
        }
        if ($this->option('days') !== null) {
            $query->where('r.postdate', '>=', now()->subDays((int) $this->option('days')));
        }
        if ($this->option('limit') !== null) {
            $query->limit((int) $this->option('limit'));
        }

        $execute = (bool) $this->option('execute');
        $foreign = (bool) $configuration->ingestion()->categorizeForeign;
        $counts = ['unchanged' => 0, 'review' => 0, 'repair' => 0, 'applied' => 0, 'skipped' => 0];
        $this->info($execute ? 'Applying verified corrections' : 'Dry run (use --execute to apply)');
        $query->chunkByIdDesc($batch, function (Collection $rows) use ($execute, $foreign, $updates, &$counts): void {
            $ids = $rows->pluck('id');
            $files = DB::table('release_files')->whereIn('releases_id', $ids)->orderByDesc('size')
                ->get(['releases_id', 'name'])->groupBy('releases_id');
            $videos = DB::table('video_data')->whereIn('releases_id', $ids)
                ->get(['releases_id', 'videoheight'])->keyBy('releases_id');
            $report = [];
            foreach ($rows as $row) {
                $names = $files->get($row->id)?->pluck('name')->all() ?? [];
                $decision = PcGameReview::inspectStored($row, $names, $foreign, $videos->get($row->id));
                $status = $decision->status;
                if ($execute && $status === 'repair') {
                    $result = $updates->applyPcGameReview($row, $decision);
                    $status = $result->written() ? 'applied' : 'skipped';
                }
                $counts[$status]++;
                $report[] = [$row->id, $status, $row->searchname, $decision->title ?? $row->searchname,
                    '4050 → '.($decision->category ?? 4050), $row->predb_id.' → '.($decision->category === null ? $row->predb_id : 0), $decision->reason];
            }
            $this->table(['ID', 'Status', 'Current', 'Proposed', 'Category', 'PreDB', 'Evidence'], $report);
        }, 'r.id', 'id');

        foreach ($counts as $status => $count) {
            $this->line($status.' '.$count);
        }

        return self::SUCCESS;
    }
}
