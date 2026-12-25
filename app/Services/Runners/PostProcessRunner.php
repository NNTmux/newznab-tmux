<?php

declare(strict_types=1);

namespace App\Services\Runners;

use App\Models\Category;
use App\Services\AdditionalProcessing\AdditionalCandidateQuery;
use App\Services\AdditionalProcessing\AdditionalProcessingOrchestrator;
use App\Services\AniListRateLimiter;
use App\Services\BookProcessingCandidateQuery;
use App\Services\Configuration\ConfigurationProvider;
use App\Services\NfoService;
use App\Services\TempWorkspaceService;
use App\Services\TvProcessing\TvProcessingCandidateQuery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class PostProcessRunner extends BaseRunner
{
    public const int ADDITIONAL_WORKER_MAX_BATCHES = 4;

    private function guidBucketExpression(string $column = 'leftguid'): string
    {
        return DB::getDriverName() === 'sqlite'
            ? 'substr('.$column.', 1, 1)'
            : 'LEFT('.$column.', 1)';
    }

    /**
     * The postprocess:guid command for one GUID bucket. Movie buckets pass their lookup mode
     * (1 = all, 2 = renamed only) so workers honour "renamed only" runs.
     *
     * @param  object{id?: mixed, renamed?: mixed}  $release
     * @return list<string>
     */
    private function postProcessGuidCommand(string $type, object $release): array
    {
        // id may already be a single GUID bucket char; if not, take first char defensively
        $char = isset($release->id) ? substr((string) $release->id, 0, 1) : '';
        $command = [PHP_BINARY, base_path('artisan'), 'postprocess:guid', $type, $char];

        if ($type === 'movie' && isset($release->renamed)) {
            $command[] = (string) $release->renamed;
        }

        return $command;
    }

    /**
     * @param  array<int, object{id?: mixed, renamed?: mixed}>  $releases
     */
    private function runPostProcess(array $releases, int $maxProcesses, string $type, string $desc): void
    {
        if (empty($releases)) {
            $this->headerNone();

            return;
        }

        // Additional post-processing can run for a long time per bucket. Always
        // stream it so tmux shows active parallel children instead of buffering
        // all output until the entire pool finishes.
        if ((bool) config('nntmux.stream_fork_output', false) === true || $type === 'additional') {
            $commands = [];
            foreach ($releases as $release) {
                // Use postprocess:guid command which accepts the GUID character
                $command = $this->postProcessGuidCommand($type, $release);
                if ($type === 'additional') {
                    $command = [...$command, '--worker', '--max-batches='.self::ADDITIONAL_WORKER_MAX_BATCHES];
                }
                $commands[] = $command;
            }
            $this->runStreamingCommands($commands, $maxProcesses, $desc);

            return;
        }

        $count = count($releases);
        $this->headerStart('postprocess: '.$desc, $count, $maxProcesses);

        if ($count <= 1 || $maxProcesses <= 1) {
            foreach ($releases as $release) {
                echo $this->executeCommand($this->postProcessGuidCommand($type, $release));
                cli()->primary('Finished task for '.$desc);
            }

            return;
        }

        $commands = [];
        foreach ($releases as $idx => $release) {
            $commands[$idx] = $this->postProcessGuidCommand($type, $release);
        }

        try {
            $results = $this->runParallelCommands($commands, $maxProcesses, $this->concurrencyTimeout());

            foreach ($results as $output) {
                echo $output;
                cli()->primary('Finished task for '.$desc);
            }
        } catch (\Throwable $e) {
            Log::error('Postprocess batch failed: '.$e->getMessage());
            cli()->error('Postprocess batch failed: '.$e->getMessage());
            throw new RuntimeException('Worker batch failed.', 0, $e);
        }
    }

    /**
     * @param  array<int, object{type: string, id: string}>  $tasks
     */
    private function runPostProcessMixed(array $tasks, int $maxProcesses, string $desc): void
    {
        if ($tasks === []) {
            $this->headerNone();

            return;
        }

        if ((bool) config('nntmux.stream_fork_output', false) === true) {
            $commands = [];
            foreach ($tasks as $task) {
                $char = substr((string) $task->id, 0, 1);
                $commands[] = [PHP_BINARY, base_path('artisan'), 'postprocess:guid', $task->type, $char];
            }
            $this->runStreamingCommands($commands, $maxProcesses, $desc);

            return;
        }

        $count = count($tasks);
        $this->headerStart('postprocess: '.$desc, $count, $maxProcesses);

        if ($count <= 1 || $maxProcesses <= 1) {
            foreach ($tasks as $task) {
                $char = substr((string) $task->id, 0, 1);
                $command = [PHP_BINARY, base_path('artisan'), 'postprocess:guid', $task->type, $char];
                echo $this->executeCommand($command);
                cli()->primary('Finished task for '.$desc);
            }

            return;
        }

        $batches = array_chunk($tasks, max(1, $maxProcesses));

        foreach ($batches as $batchIndex => $batch) {
            $runTasks = [];
            foreach ($batch as $idx => $task) {
                $char = substr((string) $task->id, 0, 1);
                $command = [PHP_BINARY, base_path('artisan'), 'postprocess:guid', $task->type, $char];
                $runTasks[$idx] = $command;
            }

            try {
                $results = $this->runParallelCommands($runTasks, $maxProcesses);

                foreach ($results as $output) {
                    echo $output;
                    cli()->primary('Finished task for '.$desc);
                }
            } catch (\Throwable $e) {
                Log::error('Postprocess mixed batch failed: '.$e->getMessage());
                cli()->error('Batch '.($batchIndex + 1).' failed: '.$e->getMessage());
                throw new RuntimeException('Worker batch failed.', 0, $e);
            }
        }
    }

    /**
     * @return array<int, object{id: string}>
     */
    private function getBooksBuckets(): array
    {
        $bucketExpr = $this->guidBucketExpression();
        $workCondition = BookProcessingCandidateQuery::workCondition(
            (int) app(ConfigurationProvider::class)->metadata()->bookLookup->value
        );

        return DB::select('
            SELECT DISTINCT '.$bucketExpr.' AS id
            FROM releases
            WHERE '.$workCondition.'
            LIMIT 16');
    }

    /**
     * @return array<int, object{id: string}>
     */
    private function getMusicBuckets(): array
    {
        $bucketExpr = $this->guidBucketExpression();

        return DB::select('
            SELECT DISTINCT '.$bucketExpr.' AS id
            FROM releases
            WHERE categories_id IN ('.Category::MUSIC_MP3.', '.Category::MUSIC_LOSSLESS.', '.Category::MUSIC_OTHER.')
            AND musicinfo_id IS NULL
            LIMIT 16');
    }

    /**
     * @return array<int, object{id: string}>
     */
    private function getConsoleBuckets(): array
    {
        $bucketExpr = $this->guidBucketExpression();
        $renamedFilter = (int) app(ConfigurationProvider::class)->metadata()->gameLookup->value === 2 ? 'AND isrenamed = 1' : '';

        return DB::select('
            SELECT DISTINCT '.$bucketExpr.' AS id
            FROM releases
            WHERE categories_id BETWEEN '.Category::GAME_ROOT.' AND '.Category::GAME_OTHER.'
            AND consoleinfo_id IS NULL
            '.$renamedFilter.'
            LIMIT 16');
    }

    /**
     * @return array<int, object{id: string}>
     */
    private function getGamesBuckets(): array
    {
        $bucketExpr = $this->guidBucketExpression();
        $renamedFilter = (int) app(ConfigurationProvider::class)->metadata()->gameLookup->value === 2 ? 'AND isrenamed = 1' : '';

        return DB::select('
            SELECT DISTINCT '.$bucketExpr.' AS id
            FROM releases
            WHERE categories_id = '.Category::PC_GAMES.'
            AND gamesinfo_id = 0
            '.$renamedFilter.'
            LIMIT 16');
    }

    public function processAdditional(): void
    {
        // Bucket-selection predicates and size filters are owned by
        // AdditionalCandidateQuery so they cannot drift away from the
        // per-worker fetch in AdditionalProcessingOrchestrator::fetchReleases().
        $bucketCounts = AdditionalCandidateQuery::availableBucketCounts();
        $chars = array_column($bucketCounts, 'bucket');

        $maxProcesses = (int) app(ConfigurationProvider::class)->postProcessing()->postThreads;
        $queryLimit = (int) (app(ConfigurationProvider::class)->postProcessing()->maxAdditionalProcessed ?: 25);

        // Normalize to the shape the rest of runPostProcess() expects:
        // an array of objects with an `id` (first GUID char) property. If the
        // backlog is concentrated in fewer buckets than configured threads,
        // repeat buckets so claimBatch() can split one hot bucket across
        // multiple workers.
        $queue = $this->additionalQueue($bucketCounts, $maxProcesses, $queryLimit);
        if (! $this->prepareAdditionalTempBuckets($chars)) {
            return;
        }

        if ($maxProcesses <= 1) {
            if ($queue === []) {
                $this->headerNone();

                return;
            }

            $this->headerStart('postprocess: additional postprocessing', count($queue), 1);
            $orchestrator = app(AdditionalProcessingOrchestrator::class);
            foreach ($chars as $char) {
                $workerToken = bin2hex(random_bytes(16));
                $excludedReleaseIds = [];
                try {
                    for ($batch = 0; $batch < self::ADDITIONAL_WORKER_MAX_BATCHES; $batch++) {
                        $result = $orchestrator->start('', $char, $workerToken, $excludedReleaseIds);
                        if ($result->claimedCount() === 0) {
                            break;
                        }
                        $excludedReleaseIds = array_values(array_unique([
                            ...$excludedReleaseIds,
                            ...$result->claimedIds,
                        ]));
                    }
                } finally {
                    $orchestrator->finish();
                }
                cli()->primary('Finished task for additional postprocessing');
            }

            return;
        }

        $this->runPostProcess($queue, $maxProcesses, 'additional', 'additional postprocessing');
    }

    /**
     * @param  list<array{bucket: string, count: int}>  $bucketCounts
     * @return list<object{id: string}>
     */
    private function additionalQueue(array $bucketCounts, int $maxProcesses, int $queryLimit): array
    {
        if ($bucketCounts === []) {
            return [];
        }

        $chars = array_column($bucketCounts, 'bucket');
        $queue = array_map(static fn (string $c): object => (object) ['id' => $c], $chars);
        $allocations = array_fill(0, count($bucketCounts), 1);
        $demand = [];
        foreach ($bucketCounts as $index => $bucketCount) {
            // Demand is intentionally measured in immediately claimable batches:
            // postthreads remains the hard connection cap while hot buckets use
            // available parallelism instead of draining all batches serially.
            $demand[$index] = max(1, (int) ceil($bucketCount['count'] / max(1, $queryLimit)));
        }

        $target = max(count($queue), min(max(1, $maxProcesses), array_sum($demand)));

        while (count($queue) < $target) {
            $nextIndex = null;
            $largestRemainingDemand = 0;

            foreach ($chars as $index => $char) {
                $remainingDemand = $demand[$index] - $allocations[$index];
                if ($remainingDemand > $largestRemainingDemand) {
                    $largestRemainingDemand = $remainingDemand;
                    $nextIndex = $index;
                }
            }

            if ($nextIndex === null) {
                break;
            }

            $queue[] = (object) ['id' => $chars[$nextIndex]];
            $allocations[$nextIndex]++;
        }

        return $queue;
    }

    /**
     * @param  list<string>  $chars
     */
    private function prepareAdditionalTempBuckets(array $chars): bool
    {
        $tempWorkspace = app(TempWorkspaceService::class);
        $basePath = (string) config('nntmux.tmp_unrar_path');
        $staleAfterSeconds = max(
            3600,
            (int) config('nntmux.multiprocessing_max_child_time', 1800) * 2,
        );

        try {
            foreach ($chars as $char) {
                $tempWorkspace->ensureMainTempPath($basePath, $char);
            }

            // Sweep every bucket, including those without backlog this cycle, so crashed
            // workers' directories do not accumulate under the temp path.
            if ($basePath !== '' && File::isDirectory($basePath)) {
                foreach (File::directories($basePath) as $bucketPath) {
                    $tempWorkspace->pruneStaleWorkerDirectories($bucketPath, $staleAfterSeconds);
                }
            }
        } catch (\Throwable $e) {
            cli()->warning('Additional post-processing skipped: '.$e->getMessage());
            Log::error('Additional post-processing temp bucket preflight failed', [
                'tmp_unrar_path' => $basePath,
                'exception' => $e,
            ]);

            return false;
        }

        return true;
    }

    public function processNfo(): void
    {
        if ((int) app(ConfigurationProvider::class)->postProcessing()->lookupNfo !== 1) {
            $this->headerNone();

            return;
        }

        [$nfoQuery, $bindings] = NfoService::processingPredicate();

        $checkSql = 'SELECT r.id FROM releases r WHERE '.$nfoQuery.' LIMIT 1';
        if (count(DB::select($checkSql, $bindings)) === 0) {
            $this->headerNone();

            return;
        }

        $bucketExpr = $this->guidBucketExpression('r.leftguid');
        $sql = '
            SELECT DISTINCT '.$bucketExpr.' AS id
            FROM releases r
            WHERE '.$nfoQuery.'
            LIMIT 16';
        $queue = DB::select($sql, $bindings);

        $maxProcesses = (int) app(ConfigurationProvider::class)->postProcessing()->nfoThreads;
        $this->runPostProcess($queue, $maxProcesses, 'nfo', 'nfo postprocessing');
    }

    public function processMovies(bool $renamedOnly): void
    {
        if ((int) app(ConfigurationProvider::class)->metadata()->movieLookup->value <= 0) {
            $this->headerNone();

            return;
        }

        $condLookup = ((int) app(ConfigurationProvider::class)->metadata()->movieLookup->value === 2 ? 'AND isrenamed = 1' : '');
        $condRenamedOnly = ($renamedOnly ? 'AND isrenamed = 1' : '');

        $checkSql = '
            SELECT id
            FROM releases
            WHERE categories_id BETWEEN 2000 AND 2999
            AND '.imdb_id_needs_lookup_sql('imdbid').'
            '.$condLookup.' '.$condRenamedOnly.'
            LIMIT 1';
        if (count(DB::select($checkSql)) === 0) {
            $this->headerNone();

            return;
        }

        // Workers re-apply the configured "renamed only" mode themselves; flag 2 makes it explicit.
        $renamedFlag = ($renamedOnly || (int) app(ConfigurationProvider::class)->metadata()->movieLookup->value === 2) ? 2 : 1;
        $bucketExpr = $this->guidBucketExpression();
        $sql = '
            SELECT DISTINCT '.$bucketExpr.' AS id, '.$renamedFlag.' AS renamed
            FROM releases
            WHERE categories_id BETWEEN 2000 AND 2999
            AND '.imdb_id_needs_lookup_sql('imdbid').'
            '.$condLookup.' '.$condRenamedOnly.'
            LIMIT 16';
        $queue = DB::select($sql);

        $maxProcesses = (int) app(ConfigurationProvider::class)->postProcessing()->postThreadsNon;
        $this->runPostProcess($queue, $maxProcesses, 'movie', 'movies postprocessing');
    }

    public function processTv(bool $renamedOnly): void
    {
        $workCondition = $this->tvWorkCondition($renamedOnly);
        if ($workCondition === null || ! $this->hasTvWork($renamedOnly)) {
            $this->headerNone();

            return;
        }

        // Workers re-apply the configured "renamed only" mode themselves; flag 2 makes it explicit.
        $renamedFlag = ($renamedOnly || (int) app(ConfigurationProvider::class)->metadata()->tvLookup->value === 2) ? 2 : 1;
        $bucketExpr = $this->guidBucketExpression();
        $sql = '
            SELECT DISTINCT '.$bucketExpr.' AS id, '.$renamedFlag.' AS renamed
            FROM releases
            WHERE '.$workCondition.'
            LIMIT 16';
        $queue = DB::select($sql);

        $maxProcesses = (int) app(ConfigurationProvider::class)->postProcessing()->postThreadsNon;

        $this->runPostProcessTvPipeline($queue, $maxProcesses, 'tv postprocessing (pipelined)', $renamedOnly);
    }

    /**
     * SQL selecting the releases the TV workers will pick up, or null when TV lookups are disabled.
     */
    private function tvWorkCondition(bool $renamedOnly): ?string
    {
        $lookupMode = (int) app(ConfigurationProvider::class)->metadata()->tvLookup->value;
        if ($lookupMode <= 0) {
            return null;
        }

        return TvProcessingCandidateQuery::workCondition($renamedOnly ? 2 : $lookupMode);
    }

    /**
     * Run pipelined TV post-processing across multiple GUID buckets in parallel.
     * Each parallel process runs the full provider pipeline sequentially.
     *
     * @param  array<string, mixed>  $releases
     */
    private function runPostProcessTvPipeline(array $releases, int $maxProcesses, string $desc, bool $renamedOnly): void
    {
        if (empty($releases)) {
            $this->headerNone();

            return;
        }

        // If streaming is enabled, run commands with real-time output
        if ((bool) config('nntmux.stream_fork_output', false) === true) {
            $commands = [];
            foreach ($releases as $release) {
                $char = isset($release->id) ? substr((string) $release->id, 0, 1) : '';
                $renamed = isset($release->renamed) ? $release->renamed : '';
                $commands[] = [PHP_BINARY, base_path('artisan'), 'postprocess:tv-pipeline', $char, ...($renamed ? [(string) $renamed] : [])];
            }
            $this->runStreamingCommands($commands, $maxProcesses, $desc);

            return;
        }

        $count = count($releases);
        $this->headerStart('postprocess: '.$desc, $count, $maxProcesses);

        // Run bounded batches through the shared worker pool
        $batches = array_chunk($releases, max(1, $maxProcesses));

        foreach ($batches as $batchIndex => $batch) {
            $tasks = [];
            foreach ($batch as $idx => $release) {
                $char = isset($release->id) ? substr((string) $release->id, 0, 1) : '';
                $renamed = isset($release->renamed) ? $release->renamed : '';
                $command = [PHP_BINARY, base_path('artisan'), 'postprocess:tv-pipeline', $char, ...($renamed ? [(string) $renamed] : [])];
                $tasks[$idx] = $command;
            }

            try {
                $results = $this->runParallelCommands($tasks, $maxProcesses);

                foreach ($results as $taskIdx => $output) {
                    echo $output;
                    cli()->primary('Finished task for '.$desc);
                }
            } catch (\Throwable $e) {
                Log::error('TV pipeline batch failed: '.$e->getMessage());
                cli()->error('Batch '.($batchIndex + 1).' failed: '.$e->getMessage());
                throw new RuntimeException('Worker batch failed.', 0, $e);
            }
        }
    }

    /**
     * Lightweight check to determine if there is any TV work to process.
     */
    public function hasTvWork(bool $renamedOnly): bool
    {
        $workCondition = $this->tvWorkCondition($renamedOnly);

        return $workCondition !== null && DB::table('releases')->whereRaw($workCondition)->exists();
    }

    public function processAnime(): void
    {
        if ((int) app(ConfigurationProvider::class)->metadata()->animeLookup->value <= 0) {
            $this->headerNone();

            return;
        }

        $wait = AniListRateLimiter::remainingSeconds();
        if ($wait > 0) {
            if (config('nntmux.echocli')) {
                cli()->info("AniList paused for {$wait}s. Anime releases remain queued.");
            }

            return;
        }

        $checkSql = '
            SELECT id
            FROM releases
            WHERE categories_id = 5070
            AND anidbid IS NULL
            LIMIT 1';
        if (count(DB::select($checkSql)) === 0) {
            $this->headerNone();

            return;
        }

        $bucketExpr = $this->guidBucketExpression();
        $sql = '
            SELECT DISTINCT '.$bucketExpr.' AS id
            FROM releases
            WHERE categories_id = 5070
            AND anidbid IS NULL
            LIMIT 16';
        $queue = DB::select($sql);

        $maxProcesses = (int) app(ConfigurationProvider::class)->postProcessing()->postThreadsNon;
        $this->runPostProcess($queue, $maxProcesses, 'anime', 'anime postprocessing');
    }

    public function processBooks(): void
    {
        if ((int) app(ConfigurationProvider::class)->metadata()->bookLookup->value <= 0) {
            $this->headerNone();

            return;
        }

        $queue = $this->getBooksBuckets();

        $maxProcesses = (int) app(ConfigurationProvider::class)->postProcessing()->postThreadsAmazon;
        $this->runPostProcess($queue, $maxProcesses, 'books', 'books postprocessing');
    }

    public function processMusic(): void
    {
        if ((int) app(ConfigurationProvider::class)->metadata()->musicLookup->value <= 0) {
            $this->headerNone();

            return;
        }

        $checkSql = '
            SELECT id
            FROM releases
            WHERE categories_id IN ('.Category::MUSIC_MP3.', '.Category::MUSIC_LOSSLESS.', '.Category::MUSIC_OTHER.')
            AND musicinfo_id IS NULL
            LIMIT 1';
        if (count(DB::select($checkSql)) === 0) {
            $this->headerNone();

            return;
        }

        $queue = $this->getMusicBuckets();
        $maxProcesses = (int) app(ConfigurationProvider::class)->postProcessing()->postThreadsAmazon;
        $this->runPostProcess($queue, $maxProcesses, 'music', 'music postprocessing');
    }

    public function processConsoles(): void
    {
        if ((int) app(ConfigurationProvider::class)->metadata()->gameLookup->value <= 0) {
            $this->headerNone();

            return;
        }

        $renamedFilter = (int) app(ConfigurationProvider::class)->metadata()->gameLookup->value === 2 ? 'AND isrenamed = 1' : '';
        $checkSql = '
            SELECT id
            FROM releases
            WHERE categories_id BETWEEN '.Category::GAME_ROOT.' AND '.Category::GAME_OTHER.'
            AND consoleinfo_id IS NULL
            '.$renamedFilter.'
            LIMIT 1';
        if (count(DB::select($checkSql)) === 0) {
            $this->headerNone();

            return;
        }

        $queue = $this->getConsoleBuckets();
        $maxProcesses = (int) app(ConfigurationProvider::class)->postProcessing()->postThreadsAmazon;
        $this->runPostProcess($queue, $maxProcesses, 'console', 'console postprocessing');
    }

    public function processGames(): void
    {
        if ((int) app(ConfigurationProvider::class)->metadata()->gameLookup->value <= 0) {
            $this->headerNone();

            return;
        }

        $renamedFilter = (int) app(ConfigurationProvider::class)->metadata()->gameLookup->value === 2 ? 'AND isrenamed = 1' : '';
        $checkSql = '
            SELECT id
            FROM releases
            WHERE categories_id = '.Category::PC_GAMES.'
            AND gamesinfo_id = 0
            '.$renamedFilter.'
            LIMIT 1';
        if (count(DB::select($checkSql)) === 0) {
            $this->headerNone();

            return;
        }

        $queue = $this->getGamesBuckets();
        $maxProcesses = (int) app(ConfigurationProvider::class)->postProcessing()->postThreadsAmazon;
        $this->runPostProcess($queue, $maxProcesses, 'games', 'games postprocessing');
    }

    public function processAmazon(): void
    {
        $maxProcesses = (int) app(ConfigurationProvider::class)->postProcessing()->postThreadsAmazon;
        $tasks = [];

        if ((int) app(ConfigurationProvider::class)->metadata()->bookLookup->value > 0) {
            foreach ($this->getBooksBuckets() as $row) {
                $tasks[] = (object) ['type' => 'books', 'id' => (string) $row->id];
            }
        }

        if ((int) app(ConfigurationProvider::class)->metadata()->musicLookup->value > 0) {
            foreach ($this->getMusicBuckets() as $row) {
                $tasks[] = (object) ['type' => 'music', 'id' => (string) $row->id];
            }
        }

        if ((int) app(ConfigurationProvider::class)->metadata()->gameLookup->value > 0) {
            foreach ($this->getConsoleBuckets() as $row) {
                $tasks[] = (object) ['type' => 'console', 'id' => (string) $row->id];
            }

            foreach ($this->getGamesBuckets() as $row) {
                $tasks[] = (object) ['type' => 'games', 'id' => (string) $row->id];
            }
        }

        $this->runPostProcessMixed($tasks, $maxProcesses, 'amazon (books+music+console+games)');
    }
}
