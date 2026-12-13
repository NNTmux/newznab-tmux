<?php

declare(strict_types=1);

namespace App\Services\NameFixing;

use App\Models\Category;
use App\Services\Crc\CrcEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class NameFixingQueryService
{
    public const SOURCE_NFO = NameFixSource::Nfo->value;

    public const SOURCE_FILES = NameFixSource::Files->value;

    public const SOURCE_SRR = NameFixSource::Srr->value;

    public const SOURCE_CRC = NameFixSource::Crc->value;

    public const SOURCE_UID = NameFixSource::Uid->value;

    public const SOURCE_HASH = NameFixSource::Hash->value;

    public const SOURCE_PAR2 = NameFixSource::Par2->value;

    public const SOURCE_XXX = NameFixSource::Xxx->value;

    public const SOURCE_MEDIA_MOVIE = NameFixSource::MediaMovie->value;

    public const BATCH_SIZE = 1000;

    private ConnectionInterface $database;

    /**
     * @var array<string, string>
     */
    private const SOURCE_EXISTS = [
        self::SOURCE_NFO => 'EXISTS (SELECT 1 FROM release_nfos source_nfo WHERE source_nfo.releases_id = r.id)',
        self::SOURCE_FILES => 'EXISTS (SELECT 1 FROM release_files source_file WHERE source_file.releases_id = r.id)',
        self::SOURCE_SRR => "EXISTS (SELECT 1 FROM release_files source_srr WHERE source_srr.releases_id = r.id AND (source_srr.name LIKE '%.srr' OR source_srr.name LIKE '%.srs'))",
        self::SOURCE_CRC => "EXISTS (SELECT 1 FROM release_files source_crc WHERE source_crc.releases_id = r.id AND source_crc.crc32 IS NOT NULL AND source_crc.crc32 != '')",
        self::SOURCE_UID => "EXISTS (SELECT 1 FROM media_infos source_media WHERE source_media.releases_id = r.id AND source_media.unique_id IS NOT NULL AND source_media.unique_id != '')",
        self::SOURCE_HASH => "EXISTS (SELECT 1 FROM par_hashes source_hash WHERE source_hash.releases_id = r.id AND source_hash.hash != '')",
        self::SOURCE_PAR2 => '1 = 1',
        self::SOURCE_XXX => "r.searchname LIKE 'SDX264XXX-%' OR EXISTS (SELECT 1 FROM release_files source_xxx WHERE source_xxx.releases_id = r.id AND (source_xxx.name LIKE '%SDPORN%' OR source_xxx.name LIKE '%SDX264XXX-%'))",
        self::SOURCE_MEDIA_MOVIE => "EXISTS (SELECT 1 FROM media_infos source_movie WHERE source_movie.releases_id = r.id AND source_movie.movie_name IS NOT NULL AND source_movie.movie_name != '')",
    ];

    public function __construct(?ConnectionInterface $database = null)
    {
        $this->database = $database ?? DB::connection();
    }

    public function highestReleaseId(): int
    {
        return (int) ($this->database->select('SELECT MAX(id) AS last_id FROM releases')[0]->last_id ?? 0);
    }

    /**
     * Keep a fixed window even if releases are inserted or the six-hour cutoff moves.
     * Recent runs often have no work. Check that without sorting or hydrating rows.
     *
     * @return \Generator<int, list<object>>
     */
    public function candidateBatches(string $source, int $time, int $categories): \Generator
    {
        $cutoff = $time === 1 ? CarbonImmutable::now()->subHours(6)->toDateTimeString() : null;
        if ($cutoff !== null) {
            [$where, $bindings] = $this->candidateWhere($source, $categories, $cutoff);
            $rows = $this->database->select(
                "SELECT (SELECT MAX(id) FROM releases) AS last_id WHERE EXISTS (SELECT 1 FROM releases r WHERE {$where})",
                $bindings
            );
            $lastId = (int) ($rows[0]->last_id ?? 0);
        } else {
            $lastId = $this->highestReleaseId();
        }

        $afterId = 0;
        while ($afterId < $lastId) {
            $batch = $this->candidateBatch($source, $time, $categories, $afterId, self::BATCH_SIZE, $lastId, $cutoff);
            if ($batch === []) {
                break;
            }
            $afterId = (int) $batch[array_key_last($batch)]->releases_id;
            yield $batch;
            if (count($batch) < self::BATCH_SIZE) {
                break;
            }
        }
    }

    /** @return list<object> */
    public function candidateBatch(
        string $source,
        int $time,
        int $categories,
        int $afterId = 0,
        int $limit = self::BATCH_SIZE,
        int $lastId = PHP_INT_MAX,
        ?string $cutoff = null,
    ): array {
        if ($time === 1) {
            $cutoff ??= CarbonImmutable::now()->subHours(6)->toDateTimeString();
        }
        [$where, $bindings] = $this->candidateWhere($source, $categories, $cutoff);
        $bindings[] = $afterId;
        $bindings[] = $lastId;
        $bindings[] = max(1, $limit);

        return $this->database->select(
            "SELECT r.id AS releases_id, r.id, r.name, r.searchname, r.fromname, r.groups_id,
                    r.categories_id, r.size AS relsize, r.guid, r.predb_id
             FROM releases r
             WHERE {$where}
             AND r.id > ? AND r.id <= ?
             ORDER BY r.id ASC
             LIMIT ?",
            $bindings
        );
    }

    /**
     * @return list<object>
     */
    public function standardCandidateBatch(string $leftGuid, int $limit): array
    {
        return $this->database->select(
            'SELECT r.id AS releases_id, r.id, r.name, r.searchname, r.fromname, r.guid,
                    r.groups_id, r.categories_id, r.size AS relsize, r.predb_id, r.nfostatus,
                    r.proc_nfo, r.proc_uid, r.proc_files, r.proc_par2, r.proc_hash16k,
                    r.proc_srr, r.proc_crc32
             FROM releases r
             WHERE r.leftguid = ?
             AND r.isrenamed = 0
             AND r.predb_id = 0
             AND r.passwordstatus >= 0
             AND r.nfostatus > -1
             AND (
                r.proc_files = 0
                OR r.proc_uid = 0
                OR r.proc_par2 = 0
                OR r.proc_srr = 0
                OR r.proc_hash16k = 0
                OR r.proc_crc32 = 0
                OR (r.nfostatus = 1 AND r.proc_nfo = 0 AND EXISTS (SELECT 1 FROM release_nfos rn WHERE rn.releases_id = r.id))
             )
             AND r.categories_id IN ('.implode(',', Category::OTHERS_GROUP).')
             ORDER BY r.id DESC
             LIMIT ?',
            [$leftGuid, max(1, $limit)]
        );
    }

    /**
     * @param  list<int>  $releaseIds
     * @return list<object>
     */
    public function nfoRows(array $releaseIds): array
    {
        return $this->selectForReleaseIds(
            'SELECT rn.releases_id, UNCOMPRESS(rn.nfo) AS textstring
             FROM release_nfos rn
             WHERE rn.releases_id IN (%s)
             ORDER BY rn.releases_id',
            $releaseIds
        );
    }

    /**
     * @param  list<int>  $releaseIds
     * @return list<object>
     */
    public function fileRows(array $releaseIds, string $source = self::SOURCE_FILES): array
    {
        $filter = match ($source) {
            self::SOURCE_FILES => '',
            self::SOURCE_SRR => " AND (rf.name LIKE '%.srr' OR rf.name LIKE '%.srs')",
            self::SOURCE_CRC => " AND rf.crc32 IS NOT NULL AND rf.crc32 != ''",
            self::SOURCE_XXX => " AND (rf.name LIKE '%SDPORN%' OR rf.name LIKE '%SDX264XXX-%')",
            default => throw new InvalidArgumentException("Unsupported release-file source [{$source}]."),
        };

        return $this->selectForReleaseIds(
            'SELECT rf.releases_id, rf.name AS textstring, rf.crc32, rf.size AS filesize
             FROM release_files rf
             WHERE rf.releases_id IN (%s)'.$filter.'
             ORDER BY rf.releases_id, rf.name',
            $releaseIds
        );
    }

    /**
     * @param  list<int>  $releaseIds
     * @return list<object>
     */
    public function mediaRows(array $releaseIds): array
    {
        return $this->selectForReleaseIds(
            'SELECT mi.releases_id, mi.unique_id AS uid, mi.movie_name, mi.file_name
             FROM media_infos mi
             WHERE mi.releases_id IN (%s)
             ORDER BY mi.releases_id, mi.id',
            $releaseIds
        );
    }

    /**
     * @param  list<int>  $releaseIds
     * @return list<object>
     */
    public function hashRows(array $releaseIds): array
    {
        return $this->selectForReleaseIds(
            'SELECT ph.releases_id, ph.hash
             FROM par_hashes ph
             WHERE ph.releases_id IN (%s)
             ORDER BY ph.releases_id, ph.hash',
            $releaseIds
        );
    }

    /**
     * @param  list<string>  $uniqueIds
     * @return array<string, list<object>>
     */
    public function uidDonors(array $uniqueIds): array
    {
        return $this->donors(
            'SELECT mi.unique_id AS match_key, r.id AS releases_id, r.size AS relsize,
                    r.searchname, r.fromname, r.predb_id
             FROM media_infos mi
             INNER JOIN releases r ON r.id = mi.releases_id
             WHERE mi.unique_id IN (%s)
             AND (r.predb_id > 0 OR r.anidbid > 0 OR r.fromname = ?)',
            $uniqueIds,
            ['nonscene@Ef.net (EF)']
        );
    }

    /**
     * @param  list<string>  $hashes
     * @return array<string, list<object>>
     */
    public function hashDonors(array $hashes): array
    {
        return $this->donors(
            'SELECT ph.hash AS match_key, r.id AS releases_id, r.size AS relsize,
                    r.searchname, r.fromname, r.predb_id
             FROM par_hashes ph
             INNER JOIN releases r ON r.id = ph.releases_id
             WHERE ph.hash IN (%s)
             AND (r.predb_id > 0 OR r.anidbid > 0)',
            $hashes
        );
    }

    /**
     * @param  list<string>  $crcs
     * @return array<string, list<object>>
     */
    public function crcDonors(array $crcs): array
    {
        return $this->crcRows(
            'SELECT rf.crc32 AS match_key, r.id AS releases_id, r.size AS relsize,
                    rf.crc32 AS crchash, rf.size AS filesize,
                    r.searchname, r.fromname, r.predb_id
             FROM release_files rf
             INNER JOIN releases r ON r.id = rf.releases_id
             WHERE rf.crc32 IN (%s)
             AND r.predb_id > 0',
            $crcs
        );
    }

    /**
     * Include legacy unpadded/lowercase hashes without losing index lookups.
     *
     * @param  list<string>  $crcs
     * @return array<string, list<object>>
     */
    private function crcRows(string $sql, array $crcs): array
    {
        $variants = [];
        foreach ($crcs as $crc) {
            $normalized = CrcEvidence::normalizeCrc($crc);
            if ($normalized === '') {
                continue;
            }

            $short = ltrim($normalized, '0');
            $short = $short === '' ? '0' : $short;
            for ($length = strlen($short); $length <= 8; $length++) {
                $variant = str_pad($short, $length, '0', STR_PAD_LEFT);
                $variants[$variant] = $variant;
                $variants[strtolower($variant)] = strtolower($variant);
            }
        }

        $grouped = [];
        foreach (array_chunk(array_values($variants), 500) as $values) {
            foreach ($this->database->select(sprintf($sql, $this->placeholders(count($values))), $values) as $row) {
                $key = CrcEvidence::normalizeCrc($row->match_key ?? null);
                if ($key !== '') {
                    $row->crchash = $key;
                    $grouped[$key][] = $row;
                }
            }
        }

        return $grouped;
    }

    private const PREDB_WHERE = 'WHERE LENGTH(p.title) >= 15
             AND p.title NOT REGEXP \'["<> ]\'
             AND p.searched = 0
             AND p.predate < ?';

    public function predbWorkerCount(int $limit): int
    {
        if ($limit <= 0) {
            return 0;
        }

        // The 16th partition is needed as soon as 15 batches are full and one row remains.
        $rows = $this->database->select(
            'SELECT COUNT(*) AS available FROM (SELECT 1 FROM predb p '.self::PREDB_WHERE.' LIMIT ?) pending',
            [CarbonImmutable::now()->subDay()->toDateTimeString(), 15 * $limit + 1]
        );

        return min(16, (int) ceil((int) $rows[0]->available / $limit));
    }

    /**
     * @return list<object>
     */
    public function predbBatch(int $worker, int $workers, int $limit): array
    {
        $workerCount = max(1, min(16, $workers));
        $workerSlot = max(1, min($workerCount, $worker)) - 1;

        return $this->database->select(
            'SELECT p.id AS predb_id, p.title, p.source, p.searched
             FROM predb p
             '.self::PREDB_WHERE.'
             AND MOD(p.id, ?) = ?
             ORDER BY p.predate ASC, p.id ASC
             LIMIT ?',
            [
                CarbonImmutable::now()->subDay()->toDateTimeString(),
                $workerCount,
                $workerSlot,
                max(1, $limit),
            ]
        );
    }

    /**
     * @param  list<int>  $candidateIds
     * @return list<object>
     */
    public function confirmPredbCandidates(array $candidateIds, string $title): array
    {
        if ($candidateIds === []) {
            return [];
        }

        $like = '%'.$this->escapeLike($title).'%';

        return $this->database->select(
            'SELECT r.id AS releases_id, r.name, r.fromname, r.searchname,
                    r.groups_id, r.categories_id, r.guid, r.predb_id
             FROM releases r
             WHERE r.id IN ('.$this->placeholders(count($candidateIds)).')
             AND r.predb_id = 0
             AND (r.name LIKE ? ESCAPE \'\\\\\' OR r.searchname LIKE ? ESCAPE \'\\\\\')
             ORDER BY r.id ASC
             LIMIT 21',
            array_merge($candidateIds, [$like, $like])
        );
    }

    /** @return list<object> */
    public function prefileCandidateBatch(int $cursor, int $limit, bool $descending, int $lastId = PHP_INT_MAX): array
    {
        $operator = $descending ? '<' : '>';
        $direction = $descending ? 'DESC' : 'ASC';

        return $this->database->select(
            'SELECT r.id AS releases_id, r.name, r.searchname, r.fromname,
                    r.groups_id, r.categories_id, r.guid, r.predb_id
             FROM releases r
             WHERE r.predb_id = 0
             AND r.isrenamed = 0
             AND r.categories_id IN ('.implode(',', Category::OTHERS_GROUP).")
             AND r.id {$operator} ? AND r.id <= ?
             AND EXISTS (
                SELECT 1 FROM release_files rf
                WHERE rf.releases_id = r.id
                AND rf.name IS NOT NULL
             )
             ORDER BY r.id {$direction}
             LIMIT ?",
            [$cursor, $lastId, max(1, $limit)]
        );
    }

    /**
     * XXX SD plus the retired XXX ids that fold into it, which keep their releases until releases:recategorize-xxx runs.
     *
     * @return list<int>
     */
    private function xxxSdCategoryIds(): array
    {
        return [Category::XXX_SD, ...array_keys(Category::XXX_RETIRED_FALLBACKS, Category::XXX_SD, true)];
    }

    /**
     * @param  list<object>  $rows
     * @return array<int, list<object>>
     */
    public function groupByReleaseId(array $rows): array
    {
        return $this->groupByKey($rows, 'releases_id');
    }

    /**
     * @return array{0: string, 1: list<mixed>}
     */
    private function candidateWhere(string $source, int $categories, ?string $cutoff): array
    {
        if (! isset(self::SOURCE_EXISTS[$source])) {
            throw new InvalidArgumentException("Unsupported name-fixing source [{$source}].");
        }

        $where = ['r.predb_id = 0', '('.self::SOURCE_EXISTS[$source].')'];
        $bindings = [];

        if ($categories !== 3) {
            $statusColumn = NameFixSource::from($source)->column();
            $where[] = '(r.isrenamed = 0 OR r.categories_id IN (?, ?))';
            $bindings[] = Category::OTHER_MISC;
            $bindings[] = Category::OTHER_HASHED;
            $where[] = "r.{$statusColumn} = 0";
        }

        if ($cutoff !== null) {
            $where[] = 'r.adddate > ?';
            $bindings[] = $cutoff;
        }

        if ($categories === 1) {
            $categoryIds = Category::OTHERS_GROUP;
            if ($source === self::SOURCE_XXX) {
                array_push($categoryIds, ...$this->xxxSdCategoryIds());
            }

            $where[] = 'r.categories_id IN ('.implode(',', array_unique($categoryIds)).')';
        }

        return [implode(' AND ', $where), $bindings];
    }

    /**
     * @param  list<int>  $releaseIds
     * @return list<object>
     */
    private function selectForReleaseIds(
        string $sql,
        array $releaseIds
    ): array {
        if ($releaseIds === []) {
            return [];
        }

        $placeholder = $this->placeholders(count($releaseIds));
        $sql = str_replace('%s', $placeholder, $sql);

        return $this->database->select($sql, $releaseIds);
    }

    /**
     * @param  list<string>  $values
     * @param  list<string>  $extraBindings
     * @return array<string, list<object>>
     */
    private function donors(string $sql, array $values, array $extraBindings = []): array
    {
        $grouped = [];
        foreach (array_chunk(array_unique($values), 500) as $chunk) {
            $rows = $this->database->select(
                sprintf($sql, $this->placeholders(count($chunk))),
                [...$chunk, ...$extraBindings]
            );
            foreach ($rows as $row) {
                $grouped[$row->match_key][] = $row;
            }
        }

        return $grouped;
    }

    /**
     * @param  list<object>  $rows
     * @return array<int|string, list<object>>
     */
    private function groupByKey(array $rows, string $key): array
    {
        $grouped = [];

        foreach ($rows as $row) {
            $grouped[$row->{$key}][] = $row;
        }

        return $grouped;
    }

    private function placeholders(int $count): string
    {
        return implode(',', array_fill(0, $count, '?'));
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
