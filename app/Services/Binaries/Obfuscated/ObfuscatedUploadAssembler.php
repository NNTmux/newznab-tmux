<?php

declare(strict_types=1);

namespace App\Services\Binaries\Obfuscated;

use App\Enums\CollectionFileCheckStatus;
use App\Services\Binaries\BinaryHandler;
use App\Services\Binaries\CollectionHandler;
use App\Services\NNTP\NNTPService;
use App\Support\CollectionSubject;
use App\Support\Database\RawSql;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Rebuilds uploads whose every article carries its own random subject.
 *
 * Uploaders such as Nyuu can randomize the subject per article while keeping the real
 * `[fn/tf]` file counter and `yEnc (k/tp)` part counter. Ingestion keys collections by the
 * cleaned subject, so each article becomes a one-part collection that the stale path later
 * deletes. This service finds those articles by poster and counters, rebuilds the files,
 * groups them into uploads ({@see ObfuscatedUploadPlanner}) and merges each upload into one
 * collection in place, so the normal pipeline creates the release, NZB and PAR2 rename.
 */
final class ObfuscatedUploadAssembler
{
    /** collection_regexes_id written on merged collections, next to the generic (-10) and music (-20) ids. */
    public const int ASSEMBLED_REGEX_ID = -30;

    /** Only assigned after verifying every segment of a standalone media file. */
    public const int VERIFIED_MEDIA = -31;

    public const int NUMBERED_PACK = -32;

    /** A collection the pipeline has not turned into a release yet. */
    private const string UNRELEASED_SQL = '(c.releases_id IS NULL OR c.releases_id = 0)';

    private const string CANDIDATE_REGEX_SQL = 'c.collection_regexes_id NOT IN ('.self::ASSEMBLED_REGEX_ID.', '.self::VERIFIED_MEDIA.', '
        .self::NUMBERED_PACK.', '.CollectionSubject::ARCHIVE.', '.CollectionSubject::MEDIA.', '.CollectionSubject::AUDIOBOOK.')';

    private const string ARTICLE_COLUMNS = 'b.id AS binary_id, c.id AS collection_id, b.name, b.totalparts,'
        .' p.partnumber, p.number, p.size, c.date, c.dateadded';

    private readonly ObfuscatedUploadPlanner $planner;

    private ?bool $hasCollectionGroups = null;

    public function __construct(
        private readonly ObfuscatedUploadConfig $config,
        ?ObfuscatedUploadPlanner $planner = null,
        private readonly BinaryHandler $binaryHandler = new BinaryHandler,
        private readonly CollectionHandler $collectionHandler = new CollectionHandler,
        private readonly ?RandomPosterVerifier $verifier = null,
    ) {
        $this->planner = $planner ?? new ObfuscatedUploadPlanner($config);
    }

    public function isEnabled(): bool
    {
        return $this->config->enabled;
    }

    /**
     * Plan, and unless $dryRun, hold and merge the obfuscated uploads of one group.
     */
    public function assembleGroup(int $groupId, bool $dryRun = false, ?int $limit = null): ObfuscatedAssemblyResult
    {
        if ($dryRun) {
            return $this->run($groupId, true, $limit);
        }

        $result = Cache::lock('cbp:obfuscated:'.$groupId, 1800)->get(fn (): ObfuscatedAssemblyResult => $this->run($groupId, false, $limit));

        return $result instanceof ObfuscatedAssemblyResult ? $result : new ObfuscatedAssemblyResult;
    }

    private function run(int $groupId, bool $dryRun, ?int $limit): ObfuscatedAssemblyResult
    {
        $result = new ObfuscatedAssemblyResult;
        $now = $this->databaseNow();
        $budget = $limit ?? $this->config->maxUploadsPerRun;

        if (! $dryRun) {
            $result->released = $this->releaseExpiredHolds($groupId, $now);
        }

        // One probe budget for the group, including dry runs and both verification paths.
        $verifier = $this->config->verifyArticles > 0
            ? ($this->verifier === null ? new RandomPosterVerifier($this->config, new NNTPService) : clone $this->verifier)
            : null;
        foreach ($this->signaturePosters($groupId) as $poster => $signature) {
            $poster = (string) $poster;
            if ($budget > 0) {
                foreach ($this->planner->candidates($poster, $this->loadFiles($groupId, $poster, $signature)) as $upload) {
                    if ($budget <= 0) {
                        break;
                    }
                    if (! $this->planner->accepts($upload, $now)) {
                        if ($verifier === null || ! $this->planner->readyForVerification($upload, $now)) {
                            continue;
                        }
                        $evidence = $verifier->confirmDisputed($groupId, $upload);
                        if ($evidence === []) {
                            continue;
                        }
                        $upload = new ObfuscatedUpload($poster, $upload->totalFiles, $upload->files, $evidence);
                    }
                    $budget--;
                    $this->processUpload($groupId, $upload, $result, $dryRun);
                }
            }

            if (! $dryRun) {
                $result->held += $this->holdPoster($groupId, $poster, $now, $signature);
            }
        }

        if ($budget > 0 && $verifier !== null) {
            foreach ($verifier->uploads($groupId, $now) as $upload) {
                if ($this->planner->accepts($upload, $now)) {
                    $this->processUpload($groupId, $upload, $result, $dryRun);
                    if (--$budget === 0) {
                        break;
                    }
                }
            }
        }

        if ($budget > 0) {
            $packs = new NumberedPackPlanner($this->config);
            foreach ($packs->candidates($groupId, $now) as [$pack, $sources]) {
                $result->planned[] = $pack;
                if (! $dryRun) {
                    try {
                        $this->mergePack($packs, $groupId, $now, $pack, $sources);
                        $result->merged++;
                        $result->mergedArticles += $pack->articles();
                    } catch (Throwable $e) {
                        $result->failed++;
                        Log::warning('Numbered pack skipped', ['group' => $groupId, 'error' => $e->getMessage()]);
                    }
                }
                if (--$budget === 0) {
                    break;
                }
            }
        }

        return $result;
    }

    /** @param list<int> $sources */
    private function mergePack(NumberedPackPlanner $planner, int $groupId, int $now, ObfuscatedUpload $pack, array $sources): void
    {
        DB::transaction(function () use ($planner, $groupId, $now, $pack, $sources): void {
            if (! $this->collectionHandler->lockForWrite($sources)
                || $planner->load($groupId, $pack->poster, $pack->totalFiles, $now) != [$pack, $sources]) {
                throw new RuntimeException('Numbered pack changed since planning');
            }
            // Keep the first file's subject and every original file number, hash and part.
            $target = $sources[0];
            foreach (array_chunk(array_slice($sources, 1), $this->config->sqlChunkSize) as $chunk) {
                DB::table('binaries')->whereIn('collections_id', $chunk)->update(['collections_id' => $target]);
            }
            $this->moveGroupsAndDeleteSources($sources, $target);
            DB::table('collections')->where('id', $target)->update(['collection_regexes_id' => self::NUMBERED_PACK]);
            if (! $this->collectionHandler->refreshAggregates([$target], $this->config->sqlChunkSize)) {
                throw new RuntimeException('Numbered pack refresh failed');
            }
        }, 3);
    }

    private function processUpload(int $groupId, ObfuscatedUpload $upload, ObfuscatedAssemblyResult $result, bool $dryRun): void
    {
        $result->planned[] = $upload;
        if ($dryRun) {
            return;
        }

        try {
            $result->mergedArticles += $this->merge($groupId, $upload);
            $result->merged++;
        } catch (Throwable $e) {
            $result->failed++;
            Log::warning('Obfuscated upload merge skipped', [
                'group' => $groupId,
                'poster' => $upload->poster,
                'first_article' => $upload->minNumber(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Posters with many single-part collections of one (file count, part count) shape. In a
     * normal post every part of a file shares one binary, so this shape only appears when
     * subjects change per article.
     *
     * @return array<string, array{totals: array<int, true>, first: int, last: int}>
     */
    private function signaturePosters(int $groupId): array
    {
        $rows = DB::select(
            'SELECT c.fromname, c.totalfiles, MIN(c.date) AS first_date, MAX(c.date) AS last_date
             FROM collections c
             INNER JOIN binaries b ON b.collections_id = c.id
             WHERE c.groups_id = ?
               AND '.self::UNRELEASED_SQL.'
               AND c.filecheck IN ('.$this->statusList([CollectionFileCheckStatus::Default, CollectionFileCheckStatus::ObfuscatedHold]).')
               AND '.self::CANDIDATE_REGEX_SQL.'
               AND b.currentparts = 1 AND b.totalparts > 1
             GROUP BY c.fromname, c.totalfiles, b.totalparts
             HAVING COUNT(*) >= ?',
            [$groupId, $this->config->minArticles]
        );

        // One poster can match with several (file count, part count) shapes.
        $signatures = [];
        foreach ($rows as $row) {
            $poster = (string) $row->fromname;
            if (trim($poster) === '') {
                continue;
            }
            $signatures[$poster]['totals'][(int) $row->totalfiles] = true;
            $signatures[$poster]['first'] = min($signatures[$poster]['first'] ?? PHP_INT_MAX, $this->timestamp($row->first_date));
            $signatures[$poster]['last'] = max($signatures[$poster]['last'] ?? 0, $this->timestamp($row->last_date));
        }

        return $signatures;
    }

    /**
     * Read each poster once. Fetching each repeated key separately scans the
     * group hundreds of times when one poster has several simultaneous uploads.
     *
     * @param  array{totals: array<int, true>, first: int, last: int}  $signature
     * @return list<ObfuscatedFile>
     */
    private function loadFiles(int $groupId, string $poster, array $signature): array
    {
        $gap = $this->config->gapMinutes * 60;
        $rows = DB::cursor(
            'SELECT c.totalfiles AS tf, b.filenumber AS fn, b.totalparts AS tp,
                    b.id, p.partnumber, p.number, p.size, c.date, COALESCE(c.last_seen_at,c.dateadded) AS seen'
            .$this->candidateArticlesSql()
            .' AND c.date BETWEEN ? AND ?
               ORDER BY c.totalfiles, b.totalparts',
            [$groupId, $poster, $this->dateString($signature['first'] - $gap), $this->dateString($signature['last'] + $gap)]
        );

        $files = $bucket = [];
        $tf = $tp = $count = 0;
        $mirrored = true;
        foreach ($rows as $row) {
            if ($tf !== (int) $row->tf || $tp !== (int) $row->tp) {
                array_push($files, ...$this->filesForBucket($tf, $tp, $bucket, $mirrored));
                $tf = (int) $row->tf;
                $tp = (int) $row->tp;
                $mirrored = $tf > 1 && $tf === $tp;
                $bucket = [];
                $count = 0;
            }
            if (++$count > $this->config->maxPartsPerUpload) {
                // Never plan a partial bucket when the source exceeds the memory bound.
                return [];
            }
            if (! isset($signature['totals'][$tf]) && $tf !== $tp) {
                continue;
            }
            $mirrored = $mirrored && (int) $row->fn === (int) $row->partnumber;
            $bucket[(int) $row->fn][] = [
                'binary' => (int) $row->id, 'part' => (int) $row->partnumber,
                'number' => (int) $row->number, 'time' => $this->timestamp($row->date),
                'size' => (int) $row->size, 'seen' => $this->timestamp($row->seen),
            ];
        }
        array_push($files, ...$this->filesForBucket($tf, $tp, $bucket, $mirrored));

        return $files;
    }

    /**
     * A single coincidence (file 2, part 2) cannot establish a mirrored counter.
     *
     * @param  array<int, list<array{binary:int,part:int,number:int,time:int,size:int,seen:int}>>  $bucket
     * @return list<ObfuscatedFile>
     */
    private function filesForBucket(int $tf, int $tp, array $bucket, bool $mirrored): array
    {
        $mirrored = $mirrored && count($bucket) > 1;
        if ($mirrored) {
            $bucket = [array_merge(...array_values($bucket))];
            $tf = 0;
        }
        $files = [];
        foreach ($bucket as $fn => $articles) {
            $last = max(array_column($articles, 'seen'));
            if (count(array_unique(array_column($articles, 'part'))) === count($articles)) {
                $files[] = new ObfuscatedFile(
                    $tf, $fn, $tp, count($articles), count($articles),
                    min(array_column($articles, 'number')), max(array_column($articles, 'number')),
                    min(array_column($articles, 'time')), max(array_column($articles, 'time')),
                    $last, array_sum(array_column($articles, 'size')),
                    binaryIds: array_column($articles, 'binary'), counterIsPart: $mirrored,
                );
            } else {
                array_push($files, ...$this->planner->splitDuplicateKey($tf, $fn, $tp, $articles, $last, $mirrored));
            }
        }

        return $files;
    }

    /**
     * Merge one upload into a single collection: one binary per rebuilt file, every part moved
     * onto it, the emptied rows deleted. Returns the number of articles merged.
     */
    private function merge(int $groupId, ObfuscatedUpload $upload): int
    {
        $files = [];
        foreach ($upload->files as $file) {
            $rows = $this->articlesByBinaryIds($file->binaryIds ?? [], $groupId, $file->verifiedMessages === null ? $upload->poster : null);
            $parts = array_map(static fn ($row): int => (int) $row->partnumber, $rows);
            if ($rows === [] || count($rows) !== $file->articles || count(array_unique($parts)) !== count($rows)
                || min($parts) < 1 || max($parts) > $file->totalParts
                || min(array_column($rows, 'number')) !== $file->minNumber || max(array_column($rows, 'number')) !== $file->maxNumber
                || array_sum(array_column($rows, 'size')) !== $file->bytes) {
                throw new RuntimeException('file changed since planning');
            }
            usort($rows, static fn ($a, $b): int => (int) $a->partnumber <=> (int) $b->partnumber);
            $files[] = $rows;
        }

        if ($upload->evidence !== []) {
            $members = [];
            foreach ($files as $rows) {
                foreach ($rows as $row) {
                    if (isset($upload->evidence[$row->binary_id])) {
                        $members[(int) $row->binary_id] = true;
                    }
                }
            }
            if (count($members) !== count($upload->evidence)) {
                throw new RuntimeException('disputed membership changed');
            }
        }

        $targetCollection = (int) $files[0][0]->collection_id;
        $collectionHash = sha1('obf:'.$groupId.'|'.$upload->poster.'|'.$upload->totalFiles.'|'.$upload->minNumber(), true);
        $subject = $this->subjectFor((string) $files[0][0]->name, $collectionHash);
        $sourceCollections = [];
        $dates = [];
        $added = [];
        foreach ($files as $rows) {
            foreach ($rows as $row) {
                $sourceCollections[(int) $row->collection_id] = true;
                $dates[] = (string) $row->date;
                if ($row->dateadded !== null) {
                    $added[] = (string) $row->dateadded;
                }
            }
        }
        $sourceCollections = array_keys($sourceCollections);

        DB::transaction(function () use ($groupId, $upload, $files, $targetCollection, $collectionHash, $subject, $sourceCollections, $dates, $added): void {
            $this->lockSources($sourceCollections);
            if ($upload->evidence !== [] && ! RandomPosterVerifier::unchanged($groupId, $upload)) {
                throw new RuntimeException('disputed segment changed');
            }
            $verified = $upload->files[0];
            if ($verified->verifiedMessages !== null) {
                // NNTP verification runs outside the transaction. Reject any changed membership.
                $current = DB::table('collections as c')->join('binaries as b', 'b.collections_id', '=', 'c.id')
                    ->leftJoin('parts as p', 'p.binaries_id', '=', 'b.id')
                    ->whereIn('c.id', $sourceCollections)->where('c.groups_id', $groupId)
                    ->whereIn('c.collection_regexes_id', [CollectionSubject::OPAQUE, CollectionSubject::ISOLATED])
                    ->orderBy('p.partnumber')->lockForUpdate()
                    ->get(['b.id', 'b.totalparts', 'p.partnumber', 'p.messageid', 'p.number']);
                if ($current->count() !== $verified->totalParts) {
                    throw new RuntimeException('verified source membership changed');
                }
                foreach ($current as $index => $row) {
                    if ((int) $row->id !== $verified->binaryIds[$index] || (int) $row->partnumber !== $index + 1
                        || (int) $row->totalparts !== $verified->totalParts || (int) $row->number !== $verified->minNumber + $index
                        || $row->messageid !== $verified->verifiedMessages[$index]) {
                        throw new RuntimeException('verified segment changed');
                    }
                }
            }
            if (DB::selectOne('SELECT 1 AS present FROM collections WHERE collectionhash = ? LIMIT 1', [$collectionHash]) !== null) {
                throw new RuntimeException('upload already assembled');
            }

            $targetBinaries = [];
            foreach ($files as $ordinal => $rows) {
                $target = (int) $rows[0]->binary_id;
                $targetBinaries[] = $target;
                $this->retargetBinary($target, $targetCollection, $ordinal, (string) $rows[0]->name, (int) $rows[0]->totalparts);

                $others = array_map(static fn ($row): int => (int) $row->binary_id, \array_slice($rows, 1));
                foreach (array_chunk($others, $this->config->sqlChunkSize) as $chunk) {
                    $placeholders = RawSql::placeholders(\count($chunk));
                    DB::update("UPDATE parts SET binaries_id = ? WHERE binaries_id IN ({$placeholders})", [$target, ...$chunk]);
                    DB::delete("DELETE FROM binaries WHERE id IN ({$placeholders})", $chunk);
                }
            }

            $this->moveGroupsAndDeleteSources($sourceCollections, $targetCollection);

            DB::update(
                'UPDATE collections
                 SET subject = ?, collectionhash = ?, collection_regexes_id = ?, totalfiles = ?,
                     date = ?, dateadded = ?, filecheck = ?
                 WHERE id = ?',
                [
                    $subject,
                    $collectionHash,
                    $verified->verifiedMessages !== null ? self::VERIFIED_MEDIA : self::ASSEMBLED_REGEX_ID,
                    \count($files),
                    min($dates),
                    $added === [] ? now()->format('Y-m-d H:i:s') : min($added),
                    CollectionFileCheckStatus::Default->value,
                    $targetCollection,
                ]
            );

            if (! $this->binaryHandler->refreshAggregates($targetBinaries, $this->config->sqlChunkSize)
                || ! $this->collectionHandler->refreshAggregates([$targetCollection], $this->config->sqlChunkSize)) {
                throw new RuntimeException('aggregate refresh failed');
            }
        }, 3);

        return array_sum(array_map('count', $files));
    }

    /**
     * @param  list<int>  $collectionIds
     */
    private function lockSources(array $collectionIds): void
    {
        // SQLite has no row locks; its single writer already serializes merges.
        $lockClause = DB::getDriverName() === 'sqlite' ? '' : ' FOR UPDATE';
        $locked = 0;
        sort($collectionIds);
        foreach (array_chunk($collectionIds, $this->config->sqlChunkSize) as $chunk) {
            $locked += (int) DB::scalar(
                'SELECT COUNT(*) FROM collections c
                 WHERE '.self::UNRELEASED_SQL.'
                   AND c.id IN ('.RawSql::placeholders(\count($chunk)).')
                   AND c.filecheck IN ('.$this->statusList($this->mergeableStatuses()).')'.$lockClause,
                $chunk,
                false
            );
        }
        if ($locked !== \count($collectionIds)) {
            throw new RuntimeException('source collection claimed or removed');
        }
    }

    /**
     * Give the file's binary a hash that is unique inside the merged collection, then move it.
     * Ingestion's `md5('file:'.fn)` would collide for files without a usable file number.
     */
    private function retargetBinary(int $binaryId, int $collectionId, int $ordinal, string $name, int $totalParts): void
    {
        $hash = md5('obf:'.$ordinal);
        $values = [$name, $ordinal + 1, $totalParts, $collectionId, $binaryId];
        if (DB::getDriverName() === 'sqlite') {
            DB::update('UPDATE binaries SET binaryhash = ?, name = ?, filenumber = ?, totalparts = ?, collections_id = ? WHERE id = ?', [$hash, ...$values]);

            return;
        }
        DB::update('UPDATE binaries SET binaryhash = UNHEX(?), name = ?, filenumber = ?, totalparts = ?, collections_id = ? WHERE id = ?', [$hash, ...$values]);
    }

    /**
     * @param  list<int>  $sourceCollections
     */
    private function moveGroupsAndDeleteSources(array $sourceCollections, int $targetCollection): void
    {
        $sources = array_values(array_diff($sourceCollections, [$targetCollection]));
        $this->hasCollectionGroups ??= Schema::hasTable('collection_groups');

        $insertIgnore = DB::getDriverName() === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';

        foreach (array_chunk($sources, $this->config->sqlChunkSize) as $chunk) {
            $placeholders = RawSql::placeholders(\count($chunk));
            if ($this->hasCollectionGroups) {
                $bindings = [];
                foreach (DB::select("SELECT DISTINCT group_name FROM collection_groups WHERE collections_id IN ({$placeholders})", $chunk) as $row) {
                    $bindings[] = $targetCollection;
                    $bindings[] = (string) $row->group_name;
                }
                if ($bindings !== []) {
                    DB::insert(
                        $insertIgnore.' INTO collection_groups (collections_id, group_name) VALUES '
                        .RawSql::placeholders(intdiv(\count($bindings), 2), '(?, ?)'),
                        $bindings
                    );
                }
                DB::delete("DELETE FROM collection_groups WHERE collections_id IN ({$placeholders})", $chunk);
            }
            DB::delete(
                "DELETE FROM collections WHERE id IN ({$placeholders})
                 AND NOT EXISTS (SELECT 1 FROM binaries WHERE binaries.collections_id = collections.id)",
                $chunk
            );
        }
    }

    /**
     * Hold the poster's remaining single-part articles so the stale path does not promote and
     * delete an upload before it is complete. Holds lapse after the hold window ({@see releaseExpiredHolds()}).
     *
     * @param  array{totals: array<int, true>, first: int, last: int}  $signature
     */
    private function holdPoster(int $groupId, string $poster, int $now, array $signature): int
    {
        $cutoff = $this->dateString($now - $this->config->holdMinutes * 60);
        $limit = $this->config->sqlChunkSize * 10;
        $held = 0;

        $totals = implode(',', array_keys($signature['totals']));
        $gap = $this->config->gapMinutes * 60;
        $first = $this->dateString($signature['first'] - $gap);
        $last = $this->dateString($signature['last'] + $gap);
        $holdable = $this->statusList([CollectionFileCheckStatus::Default, CollectionFileCheckStatus::Sized]);
        $selectSql = 'SELECT c.id FROM collections c
             WHERE '.self::UNRELEASED_SQL.'
               AND c.groups_id = ? AND c.fromname = ?
               AND c.filecheck IN ('.$holdable.')
               AND '.self::CANDIDATE_REGEX_SQL.'
               AND (c.last_seen_at >= ? OR (c.last_seen_at IS NULL AND c.dateadded >= ?))
               AND c.totalfiles IN ('.$totals.') AND c.date BETWEEN ? AND ?
               AND EXISTS (SELECT 1 FROM binaries hb WHERE hb.collections_id = c.id AND hb.currentparts = 1
                           AND (hb.totalparts > 1 OR c.totalfiles > 1))
               AND (SELECT COUNT(*) FROM binaries mb WHERE mb.collections_id = c.id) = 1
             LIMIT '.$limit;

        do {
            $ids = RawSql::ids($selectSql, [$groupId, $poster, $cutoff, $cutoff, $first, $last]);
            if ($ids === []) {
                break;
            }
            foreach (array_chunk($ids, $this->config->sqlChunkSize) as $chunk) {
                $held += DB::update(
                    'UPDATE collections SET filecheck = ? WHERE id IN ('.RawSql::placeholders(\count($chunk)).')'
                    .' AND filecheck IN ('.$holdable.')',
                    [CollectionFileCheckStatus::ObfuscatedHold->value, ...$chunk]
                );
            }
        } while (\count($ids) === $limit);

        return $held;
    }

    /**
     * Held articles that saw nothing new for the hold window go back to Default, where the
     * stale path and the size filters handle them as before.
     */
    private function releaseExpiredHolds(int $groupId, int $now): int
    {
        $cutoff = $this->dateString($now - $this->config->holdMinutes * 60);

        return DB::update(
            'UPDATE collections SET filecheck = ?
             WHERE groups_id = ? AND filecheck = ?
               AND (last_seen_at < ? OR (last_seen_at IS NULL AND (dateadded < ? OR dateadded IS NULL)))',
            [
                CollectionFileCheckStatus::Default->value,
                $groupId,
                CollectionFileCheckStatus::ObfuscatedHold->value,
                $cutoff,
                $cutoff,
            ]
        );
    }

    /**
     * FROM and WHERE for the articles of one poster that are still single-part collections the
     * pipeline has not released. Binds the group id, then the poster.
     */
    private function candidateArticlesSql(): string
    {
        return ' FROM collections c
             INNER JOIN binaries b ON b.collections_id = c.id
             INNER JOIN parts p ON p.binaries_id = b.id
             WHERE '.self::UNRELEASED_SQL.'
               AND c.groups_id = ? AND c.fromname = ?
               AND c.filecheck IN ('.$this->statusList($this->mergeableStatuses()).')
               AND '.self::CANDIDATE_REGEX_SQL.'
               AND b.currentparts = 1 AND (b.totalparts > 1 OR c.totalfiles > 1)
               AND NOT EXISTS (SELECT 1 FROM binaries sibling WHERE sibling.collections_id = c.id AND sibling.id <> b.id)';
    }

    /**
     * @param  list<int>  $binaryIds
     * @return list<object>
     */
    private function articlesByBinaryIds(array $binaryIds, int $groupId, ?string $poster): array
    {
        $rows = [];
        foreach (array_chunk($binaryIds, $this->config->sqlChunkSize) as $chunk) {
            array_push($rows, ...DB::select(
                'SELECT '.self::ARTICLE_COLUMNS.'
                 FROM collections c
                 INNER JOIN binaries b ON b.collections_id = c.id
                 INNER JOIN parts p ON p.binaries_id = b.id
                 WHERE '.self::UNRELEASED_SQL.'
                   AND b.id IN ('.RawSql::placeholders(\count($chunk)).')
                   AND c.filecheck IN ('.$this->statusList($this->mergeableStatuses()).')
                   AND b.currentparts = 1 AND c.groups_id = ?'.($poster === null ? '' : ' AND c.fromname = ?'),
                [...$chunk, $groupId, ...($poster === null ? [] : [$poster])]
            ));
        }
        if (\count($rows) !== \count($binaryIds)) {
            throw new RuntimeException('file changed since planning');
        }

        return $rows;
    }

    /**
     * Status values as a literal SQL list; they come from the enum, never from input.
     *
     * @param  list<CollectionFileCheckStatus|int>  $statuses
     */
    private function statusList(array $statuses): string
    {
        return implode(', ', array_map(
            static fn (CollectionFileCheckStatus|int $status): int => $status instanceof CollectionFileCheckStatus ? $status->value : $status,
            $statuses
        ));
    }

    /**
     * Sized is included because one-part files (often the PAR2 index) are promoted at ingest.
     *
     * @return list<int>
     */
    private function mergeableStatuses(): array
    {
        return [
            CollectionFileCheckStatus::Default->value,
            CollectionFileCheckStatus::Sized->value,
            CollectionFileCheckStatus::ObfuscatedHold->value,
        ];
    }

    /**
     * A bare name without `[n/m]` or quotes: the quoted-filename cleaner would otherwise mark the
     * random name as a proper release name and the PAR2 rename would never run.
     */
    private function subjectFor(string $binaryName, string $collectionHash): string
    {
        $name = preg_match('/"([^"]+)"/', $binaryName, $quoted) === 1 ? $quoted[1] : $binaryName;
        $name = preg_replace('/\s*\byEnc\b.*$/i', '', $name) ?? $name;
        $name = trim(preg_replace('/^\s*[\[(]?\d+\s*\/\s*\d+[\])]?\s*-?\s*/', '', $name) ?? $name, " \t-\"");

        return substr($name !== '' ? $name : 'obfuscated-'.substr(bin2hex($collectionHash), 0, 16), 0, 255);
    }

    /**
     * Times stored by MariaDB's NOW() follow the database session time zone, so compare
     * against the database clock there and against the application clock in SQLite tests.
     */
    private function databaseNow(): int
    {
        if (DB::getDriverName() === 'sqlite') {
            return now()->timestamp;
        }

        return $this->timestamp(DB::selectOne('SELECT NOW() AS now')?->now);
    }

    private function timestamp(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        return (int) (is_numeric($value) ? $value : strtotime((string) $value));
    }

    private function dateString(int $timestamp): string
    {
        return date('Y-m-d H:i:s', $timestamp);
    }
}
