<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Category;
use App\Models\Release;
use App\Services\AdditionalProcessing\PreviewRecoveryService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class RecoverPreviews extends Command
{
    protected $signature = 'releases:recover-previews
        {--category= : Category ID or 6000 for all active XXX categories}
        {--group= : Restrict to one Usenet group ID}
        {--before-id= : Continue below this release ID}
        {--limit=100 : Maximum releases to inspect (1–1000)}
        {--dry-run : Inspect local NZB metadata only (default)}
        {--probe : Try image extraction in temporary storage without publishing}
        {--control : Probe releases with images for comparison}
        {--apply : Publish one missing image per release and sync search}';

    protected $description = 'Recover sample pictures and preview frames without resetting release processing.';

    public function handle(PreviewRecoveryService $recovery): int
    {
        $modes = array_filter(['dry-run', 'probe', 'apply'], fn (string $key): bool => (bool) $this->option($key));
        $mode = reset($modes) ?: 'dry-run';
        $control = (bool) $this->option('control');
        if (count($modes) > 1 || ($control && $mode !== 'probe')) {
            $this->error('Choose one mode. --control requires --probe.');

            return self::INVALID;
        }
        foreach (['category', 'limit', 'group', 'before-id'] as $option) {
            $value = $this->option($option);
            if ($value === null && in_array($option, ['group', 'before-id'], true)) {
                continue;
            }
            if (! ctype_digit((string) $value) || (int) $value < 1 || ($option === 'limit' && (int) $value > 1000)) {
                $this->error('Supply positive numeric IDs and a limit between 1 and 1000. Invalid --'.$option);

                return self::INVALID;
            }
        }

        $category = (int) $this->option('category');
        $categories = DB::table('categories')->where('status', 1)->where('disablepreview', 0)
            ->where($category === Category::XXX_ROOT ? 'root_categories_id' : 'id', $category)->pluck('id');
        if ($categories->isEmpty()) {
            $this->error('No active preview-enabled category matched.');

            return self::INVALID;
        }
        $query = PreviewRecoveryService::candidates($control)->whereIn('categories_id', $categories);
        if ($this->option('group') !== null) {
            $query->where('groups_id', (int) $this->option('group'));
        }
        if ($this->option('before-id') !== null) {
            $query->where('releases.id', '<', (int) $this->option('before-id'));
        }

        $rows = $query->join('usenet_groups as g', 'g.id', '=', 'releases.groups_id')
            ->orderByDesc('releases.id')->limit((int) $this->option('limit'))
            ->get(['releases.id', 'guid', 'groups_id', 'categories_id', 'g.name as group_name']);
        $this->info(sprintf('%s, %d releases%s', $mode, $rows->count(), $control ? ' (control)' : ''));
        $bytes = $success = $failed = $restored = 0;
        $start = hrtime(true);
        foreach ($rows as $row) {
            $release = (new Release)->setRawAttributes((array) $row);
            $before = hrtime(true);
            try {
                $report = $recovery->inspect($release, $row->group_name, $mode, $control);
                $bytes += $report['bytes'];
                $success += (int) in_array($report['result'], ['recoverable', 'saved', 'saved-search-failed'], true);
                $failed += (int) in_array($report['result'], ['save-failed', 'publish-failed', 'saved-search-failed'], true);
                $restored += (int) ($report['tail'] === 'index-restored');
                $this->line(sprintf('id=%d result=%s source=%s tail=%s bytes=%d elapsed=%.2fs', $row->id,
                    $report['result'], $report['source'], $report['tail'], $report['bytes'], (hrtime(true) - $before) / 1e9));
            } catch (Throwable $e) {
                $failed++;
                $this->error(sprintf('id=%d error=%s', $row->id, $e::class));
            }
        }
        $this->info(sprintf('Inspected %d, usable %d, indexes restored %d, failures %d, bytes %d, elapsed %.2fs',
            $rows->count(), $success, $restored, $failed, $bytes, (hrtime(true) - $start) / 1e9));
        if ($rows->isNotEmpty()) {
            $this->line('Continue with --before-id='.$rows->last()->id);
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
