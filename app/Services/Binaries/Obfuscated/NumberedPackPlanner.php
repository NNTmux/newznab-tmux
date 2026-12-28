<?php

declare(strict_types=1);

namespace App\Services\Binaries\Obfuscated;

use App\Enums\CollectionFileCheckStatus;
use App\Services\Binaries\CollectionCompletion;
use App\Support\CollectionSubject;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Complete media packs split into multiple collections by their individual filenames. */
final readonly class NumberedPackPlanner
{
    public function __construct(private ObfuscatedUploadConfig $config) {}

    private function sources(int $groupId): Builder
    {
        return DB::table('collections as c')->join('binaries as b', 'b.collections_id', '=', 'c.id')
            ->where('c.groups_id', $groupId)->whereRaw('(c.releases_id IS NULL OR c.releases_id = 0)')
            ->whereIn('c.collection_regexes_id', [CollectionSubject::MEDIA, CollectionSubject::ARCHIVE])
            ->whereIn('c.filecheck', [CollectionFileCheckStatus::Default->value, CollectionFileCheckStatus::PendingCompletion->value]);
    }

    /** @return \Generator<int, array{ObfuscatedUpload, list<int>}> */
    public function candidates(int $groupId, int $now): \Generator
    {
        // Reject incomplete and competing sets before touching the much larger parts table.
        $keys = $this->sources($groupId)->whereBetween('c.totalfiles', [2, 4096])
            ->groupBy('c.fromname', 'c.totalfiles')
            ->havingRaw('COUNT(DISTINCT c.id) > 1 AND COUNT(*) = c.totalfiles AND COUNT(DISTINCT b.filenumber) = c.totalfiles')
            ->havingRaw('MIN(b.filenumber) = 1 AND MAX(b.filenumber) = c.totalfiles AND SUM(b.totalparts) <= ?', [$this->config->maxPartsPerUpload])
            ->havingRaw('SUM(CASE WHEN b.currentparts = b.totalparts THEN 0 ELSE 1 END) = 0')
            ->havingRaw('COUNT(DISTINCT CASE WHEN c.collection_regexes_id = ? THEN c.id END) >= 2', [CollectionSubject::MEDIA])
            ->get(['c.fromname', 'c.totalfiles']);

        foreach ($keys as $key) {
            if (trim($key->fromname) === '') {
                continue;
            }
            $pack = $this->load($groupId, $key->fromname, (int) $key->totalfiles, $now);
            if ($pack !== null) {
                yield $pack;
            }
        }
    }

    /** @return array{ObfuscatedUpload, list<int>}|null */
    public function load(int $groupId, string $poster, int $total, int $now): ?array
    {
        $rows = $this->sources($groupId)->where('c.fromname', $poster)->where('c.totalfiles', $total)
            ->orderBy('b.filenumber')->limit($total + 1)
            ->get(['c.id', 'c.fromname', 'c.date', 'c.last_seen_at', 'c.dateadded', 'c.collection_regexes_id',
                'b.id as binary', 'b.name', 'b.filenumber', 'b.totalparts', 'b.currentparts', 'b.partsize']);
        if ($rows->count() !== $total) {
            return null;
        }

        $coverage = new CollectionCompletion;
        $dates = $media = $sources = [];
        foreach ($rows as $i => $row) {
            $seen = strtotime((string) ($row->last_seen_at ?? $row->dateadded));
            $date = strtotime((string) $row->date);
            if (! $date || ! $seen || $seen >= $now - $this->config->quietMinutes * 60
                || $poster !== $row->fromname || (int) $row->filenumber !== $i + 1
                || $row->totalparts !== $row->currentparts || $row->partsize <= 0) {
                return null;
            }
            $dates[] = $date;
            $sources[(int) $row->id] = true;
            if ((int) $row->collection_regexes_id === CollectionSubject::MEDIA) {
                $media[$row->id] = true;
            }
            $coverage->add($row->name, $i + 1, (int) $row->totalparts, (int) $row->currentparts);
        }
        if (count($media) < 2 || ! $coverage->eligible($total, 100) || $coverage->expected > $this->config->maxPartsPerUpload
            || max($dates) - min($dates) > $this->config->holdMinutes * 60) {
            return null;
        }
        sort($dates);
        foreach ($dates as $index => $date) {
            if ($index > 0 && $date - $dates[$index - 1] > $this->config->gapMinutes * 60) {
                return null;
            }
        }

        // Files may be posted in parallel. Require distinct articles in one bounded span.
        $parts = DB::table('parts')->whereIntegerInRaw('binaries_id', $rows->pluck('binary')->all());
        $span = (clone $parts)->selectRaw('COUNT(*) AS n, COUNT(DISTINCT number) AS articles, MIN(number) AS lo, MAX(number) AS hi')->first();
        if ((int) $span->n !== $coverage->expected || (int) $span->articles !== $coverage->expected
            || $span->lo <= 0 || $span->hi - $span->lo + 1 > 2 * $coverage->expected) {
            return null;
        }
        $ranges = $parts->groupBy('binaries_id')
            ->selectRaw('binaries_id, MIN(number) AS lo, MAX(number) AS hi, MIN(partnumber) AS first_part, MAX(partnumber) AS last_part,
                COUNT(DISTINCT partnumber) AS segments, SUM(size) AS bytes')->get()->keyBy('binaries_id');
        $files = [];
        foreach ($rows as $row) {
            $range = $ranges->get($row->binary);
            $count = (int) $row->totalparts;
            if (! $range || (int) $range->first_part !== 1 || (int) $range->last_part !== $count
                || (int) $range->segments !== $count || (int) $range->bytes !== (int) $row->partsize) {
                return null;
            }
            $date = (int) strtotime($row->date);
            $files[] = new ObfuscatedFile($total, (int) $row->filenumber, $count, $count, $count,
                (int) $range->lo, (int) $range->hi, $date, $date, (int) strtotime($row->last_seen_at ?? $row->dateadded),
                (int) $row->partsize, binaryIds: [(int) $row->binary]);
        }

        return [new ObfuscatedUpload($poster, $total, $files), array_keys($sources)];
    }
}
