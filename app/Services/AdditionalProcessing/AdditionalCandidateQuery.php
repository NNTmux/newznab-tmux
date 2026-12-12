<?php

declare(strict_types=1);

namespace App\Services\AdditionalProcessing;

use App\Models\Release;
use App\Services\Configuration\ConfigurationProvider;
use App\Services\Runners\PostProcessRunner;
use App\Support\ReleaseSearchIndexSync;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Single source of truth for "needs additional postprocessing" release selection.
 *
 * Both the bucket-fanout query in
 * {@see PostProcessRunner::processAdditional()} and the
 * per-worker release fetch in
 * {@see AdditionalProcessingOrchestrator::fetchReleases()}
 * MUST go through this class so their predicates can never drift apart.
 *
 * History: the two queries were maintained independently, and a mismatch on
 * size filters / nzbstatus caused releases to be advertised by the bucket
 * query but rejected by the orchestrator, accumulating forever in the
 * "passwordstatus=-1, haspreview=-1" backlog.
 *
 * `haspreview = -1` marks a release as not yet processed. Its password status is the one
 * it was inserted with: see {@see self::UNPROCESSED_PASSWORD_STATUSES}.
 */
final class AdditionalCandidateQuery
{
    /** Default size lower bound when the setting is empty/unset (bytes, 1 MB). */
    public const int DEFAULT_MIN_SIZE_BYTES = 1048576;

    /** Default size upper bound when the setting is empty/unset (bytes, 100 GB). */
    public const int DEFAULT_MAX_SIZE_BYTES = 107374182400;

    /**
     * Hard cap on the bucket fan-out. `leftguid` is the first character of a
     * hex GUID, so there are at most 16 distinct values (0-9, a-f). There is
     * no reason to dispatch more buckets than that per scheduler cycle.
     * Per-cycle concurrency is governed by the existing `postthreads` setting
     * inside {@see PostProcessRunner::runPostProcess()},
     * so a separate setting is unnecessary.
     */
    public const int BUCKET_LIMIT = 16;

    /** Candidates read per claimed release, so rows held by other workers can be skipped. */
    public const int CLAIM_CANDIDATE_FACTOR = 4;

    public const string CLAIMED_AT_COLUMN = 'additional_pp_claimed_at';

    public const string CLAIM_TOKEN_COLUMN = 'additional_pp_claim_token';

    /** Set by `releases:retry-archive-inspection` when it requeues a release by hand, so it's only requeued once. */
    public const string ARCHIVE_RETRY_COLUMN = 'archive_retry_at';

    /**
     * Release columns the pipeline reads from a claimed release. `guid`, `name`, `searchname`
     * and `predb_id` also feed the stale-rename guard and must stay in this list.
     *
     * @var list<string>
     */
    public const array RELEASE_COLUMNS = [
        'id',
        'guid',
        'name',
        'size',
        'groups_id',
        'nfostatus',
        'fromname',
        'completion',
        'categories_id',
        'searchname',
        'predb_id',
        'pp_timeout_count',
        'isrenamed',
    ];

    /**
     * Password states a release that was not processed yet can be in, in claim order.
     *
     * {@see Release::insertRelease()} stores new releases as unknown (-1) while passwords are
     * checked and as not passworded (0) while they are not. Both must be claimable whatever
     * the setting is now, or releases stored before it was changed are never processed.
     *
     * @var list<int>
     */
    public const array UNPROCESSED_PASSWORD_STATUSES = [-1, 0];

    private static ?bool $supportsClaims = null;

    /**
     * Resolve the minimum-size filter (bytes). Returns 0 when disabled.
     *
     * An explicit '0' setting means "no minimum size filter". An empty/null
     * setting falls back to {@see self::DEFAULT_MIN_SIZE_BYTES}.
     */
    public static function minSizeBytes(): int
    {
        $value = app(ConfigurationProvider::class)->postProcessing()->minSizeToPostProcess;
        if ($value === '' || $value === null) {
            return self::DEFAULT_MIN_SIZE_BYTES;
        }

        return max(0, (int) $value);
    }

    /**
     * Resolve the maximum-size filter (bytes). Returns 0 when disabled.
     *
     * An explicit '0' setting means "no maximum size filter". An empty/null
     * setting falls back to {@see self::DEFAULT_MAX_SIZE_BYTES}.
     */
    public static function maxSizeBytes(): int
    {
        $value = app(ConfigurationProvider::class)->postProcessing()->maxSizeToPostProcess;
        if ($value === '' || $value === null) {
            return self::DEFAULT_MAX_SIZE_BYTES;
        }

        return max(0, (int) $value);
    }

    /**
     * Restrict a releases query to rows that were not processed yet.
     *
     * Pass one password status to read the claim queue index in `postdate` order; a list
     * of statuses cannot be read in order and is sorted by the database instead.
     */
    private static function applyUnprocessed(Builder $query, string $prefix = '', ?int $passwordStatus = null): void
    {
        if ($passwordStatus === null) {
            $query->whereIn($prefix.'passwordstatus', self::UNPROCESSED_PASSWORD_STATUSES);
        } else {
            $query->where($prefix.'passwordstatus', $passwordStatus);
        }
        $query->where($prefix.'haspreview', -1);
    }

    /**
     * Apply the candidate-selection predicates to a query builder.
     *
     * The builder MUST already be aliased as `r` for releases and joined to
     * `categories as c`. Optional group / GUID-character constraints can be
     * applied on top. `$passwordStatus` narrows the selection to one of
     * {@see self::UNPROCESSED_PASSWORD_STATUSES}.
     */
    public static function applyPredicates(
        Builder $query,
        int|string $groupID = '',
        string $guidChar = '',
        ?int $minSizeBytes = null,
        ?int $maxSizeBytes = null,
        bool $includeClaimed = false,
        ?int $passwordStatus = null,
    ): Builder {
        $min = $minSizeBytes ?? self::minSizeBytes();
        $max = $maxSizeBytes ?? self::maxSizeBytes();
        self::applyUnprocessed($query, 'r.', $passwordStatus);
        $query
            ->where('r.nzbstatus', 1)
            ->where('c.disablepreview', 0);
        if ($min > 0) {
            $query->where('r.size', '>', $min);
        }
        if ($max > 0) {
            $query->where('r.size', '<', $max);
        }
        if ($groupID !== '' && $groupID !== 0 && $groupID !== '0') {
            $query->where('r.groups_id', $groupID);
        }
        if ($guidChar !== '') {
            $query->where('r.leftguid', $guidChar);
        }
        if (! $includeClaimed) {
            self::applyClaimWindow($query);
        }

        return $query;
    }

    /**
     * Return a fresh query builder, joined and predicate-applied, ready for
     * the caller to add selects / order / limit. It returns plain rows, not models.
     */
    public static function baseBuilder(
        int|string $groupID = '',
        string $guidChar = '',
        ?int $minSizeBytes = null,
        ?int $maxSizeBytes = null,
        bool $includeClaimed = false,
        ?int $passwordStatus = null,
    ): Builder {
        $query = DB::table('releases as r')
            ->leftJoin('categories as c', 'c.id', '=', 'r.categories_id');

        return self::applyPredicates($query, $groupID, $guidChar, $minSizeBytes, $maxSizeBytes, $includeClaimed, $passwordStatus);
    }

    /**
     * Return up to {@see self::BUCKET_LIMIT} distinct GUID first-characters
     * that have at least one release matching the candidate predicates.
     *
     * The fan-out is capped at 16 because `leftguid` is a single hex digit.
     * Worker concurrency is then capped further by the `postthreads` setting
     * in {@see PostProcessRunner::runPostProcess()}.
     *
     * @return array<int, string>
     */
    public static function bucketChars(?int $limit = null): array
    {
        $effectiveLimit = $limit !== null && $limit > 0
            ? min($limit, self::BUCKET_LIMIT)
            : self::BUCKET_LIMIT;

        return array_slice(
            array_column(self::availableBucketCounts(), 'bucket'),
            0,
            $effectiveLimit,
        );
    }

    /**
     * Return available candidate counts keyed by GUID bucket.
     *
     * @return list<array{bucket: string, count: int}>
     */
    public static function availableBucketCounts(): array
    {
        $counts = [];

        foreach (self::bucketBacklog() as $backlog) {
            if ($backlog['available'] > 0) {
                $counts[] = [
                    'bucket' => $backlog['bucket'],
                    'count' => $backlog['available'],
                ];
            }
        }

        return $counts;
    }

    /**
     * Return total and currently claimable candidates for every GUID bucket.
     *
     * @return list<array{bucket: string, total: int, available: int}>
     */
    public static function bucketBacklog(): array
    {
        $query = self::baseBuilder(includeClaimed: true)
            ->select('r.leftguid')
            ->selectRaw('COUNT(*) AS total_count')
            ->groupBy('r.leftguid')
            ->orderBy('r.leftguid');

        if (self::supportsClaims()) {
            $query->selectRaw(
                'SUM(CASE WHEN r.'.self::CLAIMED_AT_COLUMN.' IS NULL OR r.'.self::CLAIMED_AT_COLUMN.' < ? THEN 1 ELSE 0 END) AS available_count',
                [self::claimStaleBefore()],
            );
        } else {
            $query->selectRaw('COUNT(*) AS available_count');
        }

        $backlog = [];
        foreach ($query->get() as $row) {
            $bucket = strtolower(substr((string) ($row->leftguid ?? ''), 0, 1));
            if ($bucket === '') {
                continue;
            }

            $backlog[] = [
                'bucket' => $bucket,
                'total' => (int) ($row->total_count ?? 0),
                'available' => (int) ($row->available_count ?? 0),
            ];
        }

        return $backlog;
    }

    /**
     * @return array{total: int, available: int}
     */
    public static function backlogCounts(): array
    {
        $query = self::baseBuilder(includeClaimed: true)
            ->selectRaw('COUNT(*) AS total_count');

        if (self::supportsClaims()) {
            $query->selectRaw(
                'SUM(CASE WHEN r.'.self::CLAIMED_AT_COLUMN.' IS NULL OR r.'.self::CLAIMED_AT_COLUMN.' < ? THEN 1 ELSE 0 END) AS available_count',
                [self::claimStaleBefore()],
            );
        } else {
            $query->selectRaw('COUNT(*) AS available_count');
        }

        /** @var object{total_count: int|string|null, available_count: int|string|null}|null $counts */
        $counts = $query->first();

        return [
            'total' => (int) ($counts->total_count ?? 0),
            'available' => (int) ($counts->available_count ?? 0),
        ];
    }

    /**
     * True when there is at least one candidate release anywhere (any char).
     * Used by the drain command to know when to stop looping.
     */
    public static function hasAnyCandidate(): bool
    {
        return self::baseBuilder()->limit(1)->exists();
    }

    /**
     * Lock and claim one release by id, for single-release runs.
     */
    public static function claimSingle(int $id, string $token): ?Release
    {
        return DB::transaction(function () use ($id, $token): ?Release {
            $query = DB::table('releases as r')->where('r.id', $id);
            self::applyClaimWindow($query);
            $row = $query->lockForUpdate()->first(self::qualifiedColumns(self::RELEASE_COLUMNS));
            if ($row === null) {
                return null;
            }
            if (self::supportsClaims()) {
                DB::table('releases')
                    ->where('id', $id)
                    ->update([self::CLAIMED_AT_COLUMN => now(), self::CLAIM_TOKEN_COLUMN => $token]);
            }

            return (new Release)->newFromBuilder((array) $row);
        }, 3);
    }

    /**
     * Claim a bounded batch of release rows for one worker.
     *
     * @param  list<string>  $columns
     * @param  list<int>  $excludedReleaseIds
     * @return EloquentCollection<int, Release>
     */
    public static function claimBatch(
        string $guidChar,
        int $limit,
        string $token,
        int|string $groupID = '',
        ?int $minSizeBytes = null,
        ?int $maxSizeBytes = null,
        array $columns = ['*'],
        array $excludedReleaseIds = [],
    ): EloquentCollection {
        $effectiveLimit = max(1, $limit);

        return DB::transaction(function () use ($guidChar, $effectiveLimit, $token, $groupID, $minSizeBytes, $maxSizeBytes, $columns, $excludedReleaseIds): EloquentCollection {
            $supportsClaims = self::supportsClaims();
            // Pick candidates without a lock: FOR UPDATE would also lock the joined
            // category rows, which every release shares, and serialize all workers.
            // One query per password status, so each reads the claim queue index in order.
            $candidateLimit = $effectiveLimit * self::CLAIM_CANDIDATE_FACTOR;
            $candidateIds = [];
            foreach (self::UNPROCESSED_PASSWORD_STATUSES as $passwordStatus) {
                $query = self::baseBuilder($groupID, $guidChar, $minSizeBytes, $maxSizeBytes, passwordStatus: $passwordStatus)
                    ->select('r.id')
                    ->orderByDesc('r.postdate')
                    ->orderBy('r.id')
                    ->limit($candidateLimit - \count($candidateIds));

                if ($excludedReleaseIds !== []) {
                    $query->whereNotIn('r.id', $excludedReleaseIds);
                }

                foreach ($query->pluck('r.id') as $id) {
                    $candidateIds[] = (int) $id;
                }
                if (\count($candidateIds) >= $candidateLimit) {
                    break;
                }
            }
            if ($candidateIds === []) {
                return (new Release)->newCollection();
            }

            // Lock only release rows, in small chunks in candidate order, skipping rows
            // another worker holds. The locking read returns the requested columns itself,
            // so a claimed row is not read a second time.
            $selectColumns = self::lockedRowColumns(self::selectableColumns($columns, $supportsClaims));
            $rows = [];
            foreach (array_chunk($candidateIds, $effectiveLimit) as $chunk) {
                $lockQuery = DB::table('releases as r')
                    ->select($selectColumns)
                    ->whereIn('r.id', $chunk);
                self::applyUnprocessed($lockQuery, 'r.');
                $lockQuery->where('r.nzbstatus', 1);
                // Re-check what the unlocked candidate pick saw: rows may have changed meanwhile.
                $lockQuery->whereExists(function ($category): void {
                    $category->selectRaw('1')->from('categories as c')->whereColumn('c.id', 'r.categories_id')->where('c.disablepreview', 0);
                });
                $minimum = $minSizeBytes ?? self::minSizeBytes();
                $maximum = $maxSizeBytes ?? self::maxSizeBytes();
                if ($minimum > 0) {
                    $lockQuery->where('r.size', '>', $minimum);
                }
                if ($maximum > 0) {
                    $lockQuery->where('r.size', '<', $maximum);
                }
                if ($guidChar !== '') {
                    $lockQuery->where('r.leftguid', $guidChar);
                }
                if ($groupID !== '' && $groupID !== 0 && $groupID !== '0') {
                    $lockQuery->where('r.groups_id', $groupID);
                }
                self::applyClaimWindow($lockQuery);

                if (DB::getDriverName() !== 'sqlite') {
                    // A locking read locks every row it scans; the primary key keeps that to this chunk.
                    $lockQuery->forceIndex('PRIMARY')->lock('for update skip locked');
                }

                $locked = $lockQuery->get()->keyBy(static fn (object $row): int => (int) $row->id);
                foreach ($chunk as $id) {
                    if ($locked->has($id)) {
                        $rows[$id] = $locked->get($id);
                    }
                }
                if (count($rows) >= $effectiveLimit) {
                    break;
                }
            }
            $rows = array_slice($rows, 0, $effectiveLimit, true);

            if ($rows === []) {
                return (new Release)->newCollection();
            }

            if ($supportsClaims) {
                $claimedAt = now();
                DB::table('releases')
                    ->whereIn('id', array_keys($rows))
                    ->update([
                        self::CLAIMED_AT_COLUMN => $claimedAt,
                        self::CLAIM_TOKEN_COLUMN => $token,
                    ]);

                // The rows were read before the stamp: show the claim on any that carry its columns.
                foreach ($rows as $row) {
                    if (property_exists($row, self::CLAIMED_AT_COLUMN)) {
                        $row->{self::CLAIMED_AT_COLUMN} = $claimedAt->format('Y-m-d H:i:s');
                    }
                    if (property_exists($row, self::CLAIM_TOKEN_COLUMN)) {
                        $row->{self::CLAIM_TOKEN_COLUMN} = $token;
                    }
                }
            }

            return Release::hydrate(array_map(static fn (object $row): array => (array) $row, array_values($rows)));
        }, 3);
    }

    public static function clearClaim(int $releaseId, ?string $token = null): void
    {
        if (! self::supportsClaims()) {
            return;
        }

        $query = DB::table('releases')->where('id', $releaseId);
        if ($token !== null && $token !== '') {
            $query->where(self::CLAIM_TOKEN_COLUMN, $token);
        }

        $query->update([
            self::CLAIMED_AT_COLUMN => null,
            self::CLAIM_TOKEN_COLUMN => null,
        ]);
    }

    /**
     * Finish a release whose processing failed, so it isn't selected again.
     *
     * The password status stays as it was (unknown, -1, when passwords are checked), the
     * same end state as an unreadable archive. A release that was already finalized is
     * left untouched.
     */
    public static function markFailed(int $releaseId): void
    {
        $query = DB::table('releases')->where('id', $releaseId);
        self::applyUnprocessed($query);
        $updated = $query->update(['haspreview' => 0, ...self::claimResetValues()]);

        if ($updated > 0) {
            ReleaseSearchIndexSync::forIds([$releaseId]);
        }
    }

    /**
     * @return array<string, null>
     */
    public static function claimResetValues(): array
    {
        if (! self::supportsClaims()) {
            return [];
        }

        return [
            self::CLAIMED_AT_COLUMN => null,
            self::CLAIM_TOKEN_COLUMN => null,
        ];
    }

    public static function supportsClaims(): bool
    {
        if (self::$supportsClaims !== null) {
            return self::$supportsClaims;
        }

        if (! Schema::hasTable('releases')) {
            return self::$supportsClaims = false;
        }

        return self::$supportsClaims = Schema::hasColumn('releases', self::CLAIMED_AT_COLUMN)
            && Schema::hasColumn('releases', self::CLAIM_TOKEN_COLUMN);
    }

    private static function applyClaimWindow(Builder $query): void
    {
        if (! self::supportsClaims()) {
            return;
        }

        $staleBefore = self::claimStaleBefore();

        $query->where(function (Builder $claimQuery) use ($staleBefore): void {
            $claimQuery
                ->whereNull('r.'.self::CLAIMED_AT_COLUMN)
                ->orWhere('r.'.self::CLAIMED_AT_COLUMN, '<', $staleBefore);
        });
    }

    public static function claimTtlSeconds(): int
    {
        $timeout = (int) (app(ConfigurationProvider::class)->postProcessing()->releaseTimeoutSeconds ?: 120);

        return max(300, $timeout * 2);
    }

    public static function claimStaleBefore(): Carbon
    {
        return now()->subSeconds(self::claimTtlSeconds());
    }

    /**
     * @param  list<string>  $columns
     * @return list<string>
     */
    private static function selectableColumns(array $columns, bool $supportsClaims): array
    {
        if ($supportsClaims || $columns === ['*']) {
            return $columns;
        }

        return array_values(array_filter(
            $columns,
            static fn (string $column): bool => ! in_array($column, [self::CLAIMED_AT_COLUMN, self::CLAIM_TOKEN_COLUMN], true),
        ));
    }

    /**
     * @param  list<string>  $columns
     * @return list<string>
     */
    private static function qualifiedColumns(array $columns): array
    {
        return array_map(static fn (string $column): string => 'r.'.$column, $columns);
    }

    /**
     * Columns for the locking read of a claim: the requested ones plus the id that keys the rows.
     *
     * @param  list<string>  $columns
     * @return list<string>
     */
    private static function lockedRowColumns(array $columns): array
    {
        if (in_array('*', $columns, true)) {
            return ['r.*'];
        }

        return self::qualifiedColumns(array_values(array_unique(['id', ...$columns])));
    }
}
