<?php

declare(strict_types=1);

namespace App\Services\Binaries\Obfuscated;

use App\Enums\CollectionFileCheckStatus;
use App\Services\NNTP\NNTPService;
use App\Support\CollectionSubject;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A changing poster gives no evidence that two files belong together. Only recover
 * standalone media, and only after checking every segment, including in dry runs.
 */
final class RandomPosterVerifier
{
    private int $remaining;

    public function __construct(private readonly ObfuscatedUploadConfig $config, private readonly NNTPService $nntp)
    {
        $this->remaining = min(256, $config->verifyArticles);
    }

    /** @return \Generator<int, ObfuscatedUpload> */
    public function uploads(int $groupId, int $now): \Generator
    {
        if ($this->remaining < 2) {
            return;
        }

        // Bound the source window before the join. A busy group can contain millions of rows.
        $window = DB::table('collections')->where('groups_id', $groupId)
            ->whereIn('collection_regexes_id', [CollectionSubject::OPAQUE, CollectionSubject::ISOLATED])
            ->where('filecheck', CollectionFileCheckStatus::Default->value)
            ->whereRaw('COALESCE(last_seen_at, dateadded) < ?', [date('Y-m-d H:i:s', $now - $this->config->quietMinutes * 60)])
            ->whereRaw('(releases_id IS NULL OR releases_id = 0)')
            ->orderByDesc('id')->limit(4096)
            ->select(['id', 'collection_regexes_id', 'totalfiles', 'fromname', 'date', 'dateadded', 'last_seen_at']);
        $rows = DB::query()->fromSub($window, 'c')->join('binaries as b', 'b.collections_id', '=', 'c.id')
            ->join('parts as p', 'p.binaries_id', '=', 'b.id')
            ->where('b.currentparts', 1)->where('b.totalparts', '>', 1)
            ->orderBy('p.number')->get(['c.*', 'b.id as binary', 'b.totalparts', 'p.number', 'p.partnumber', 'p.messageid', 'p.size'])->all();

        $connected = false;
        try {
            foreach ($rows as $index => $row) {
                $count = (int) $row->totalparts;
                if ((int) $row->partnumber !== 1 || $count > min($this->remaining, $this->config->maxPartsPerUpload)) {
                    continue;
                }
                $parts = array_slice($rows, $index, $count);
                if (count($parts) !== $count || ! $this->consistent($parts, $now)
                    || ($index > 0 && $rows[$index - 1]->number === $row->number)
                    || (isset($rows[$index + $count]) && $rows[$index + $count]->number === $parts[$count - 1]->number)) {
                    continue;
                }

                if (! $connected) {
                    if ($this->nntp->doConnect() !== true) {
                        return;
                    }
                    $connected = true;
                }
                $this->remaining -= $count;
                if ($this->verify($parts, true) === null) {
                    continue;
                }

                $times = array_map(static fn ($part) => (int) strtotime($part->date), $parts);
                $seen = array_map(static fn ($part) => (int) strtotime($part->last_seen_at ?? $part->dateadded), $parts);
                $file = new ObfuscatedFile(
                    totalFiles: 1, fileNumber: 1, totalParts: $count, articles: $count, distinctParts: $count,
                    minNumber: (int) $row->number, maxNumber: (int) $parts[$count - 1]->number,
                    minTime: min($times), maxTime: max($times), lastSeen: max($seen),
                    bytes: array_sum(array_column($parts, 'size')),
                    binaryIds: array_map('intval', array_column($parts, 'binary')),
                    verifiedMessages: array_column($parts, 'messageid'),
                );

                yield new ObfuscatedUpload((string) $row->fromname, 1, [$file]);
            }
        } catch (Throwable $e) {
            Log::warning('Random poster verification stopped', ['group' => $groupId, 'error' => $e::class]);
        } finally {
            if ($connected) {
                $this->nntp->doQuit();
            }
        }
    }

    /** @param list<object> $parts */
    private function consistent(array $parts, int $now): bool
    {
        foreach (['id', 'fromname', 'messageid'] as $field) {
            if (count(array_unique(array_column($parts, $field))) !== count($parts)) {
                return false;
            }
        }

        $first = strtotime((string) $parts[0]->date);
        foreach ($parts as $i => $part) {
            $time = strtotime((string) $part->date);
            $seen = strtotime((string) ($part->last_seen_at ?? $part->dateadded));
            if ($part->collection_regexes_id !== $parts[0]->collection_regexes_id
                || ((int) $part->collection_regexes_id === CollectionSubject::OPAQUE && (int) $part->totalfiles !== 0)
                || ! $time || ! $first || ! $seen || $seen >= $now - $this->config->quietMinutes * 60
                || abs($time - $first) > $this->config->gapMinutes * 60
                || (int) $part->number !== (int) $parts[0]->number + $i
                || (int) $part->partnumber !== $i + 1 || (int) $part->totalparts !== count($parts)
                || trim($part->fromname) === '' || ! $this->validArticle($part)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Require every contested segment to decode as one complete file. Confirm its
     * upload stem against the largest file, even when only a sidecar is disputed.
     *
     * @return array<int, object> Original segment rows keyed by binary id for the locked recheck
     */
    public function confirmDisputed(int $groupId, ObfuscatedUpload $upload): array
    {
        $disputed = array_filter($upload->files, static fn (ObfuscatedFile $file) => $file->ambiguous);
        $anchor = $upload->files[0];
        $cost = array_sum(array_column($disputed, 'articles')) + (int) ! $anchor->ambiguous;
        if ($cost > $this->remaining || count($upload->files) < 2 || $disputed === []) {
            return [];
        }

        $batches = [];
        foreach ($disputed as $file) {
            if (! $file->isComplete() || $file->binaryIds === null) {
                return [];
            }
            $rows = self::source($groupId, $upload->poster)->whereIn('b.id', $file->binaryIds)
                ->orderBy('p.partnumber')->get()->all();
            if (count($rows) !== $file->totalParts || ! $this->ordered($rows, $file)) {
                return [];
            }
            $batches[] = $rows;
        }

        $evidence = [];
        $names = [];
        $stem = null;
        $connected = false;
        try {
            if ($this->nntp->doConnect() !== true) {
                return [];
            }
            $connected = true;
            $this->remaining -= $cost;
            if (! $anchor->ambiguous) {
                $rows = self::source($groupId, $upload->poster)->where('p.number', $anchor->minNumber)
                    ->where('b.totalparts', $anchor->totalParts)->limit(2)->get();
                $row = $rows->first();
                if ($rows->count() !== 1 || ! $this->validArticle($row) || ! in_array((int) $row->binary, $anchor->binaryIds ?? [], true)) {
                    return [];
                }
                $article = $this->nntp->getArticleByMessageID($row->messageid);
                $frame = is_array($article) ? $article['part'] : null;
                if ($frame === null || $frame->part !== 1 || (int) $row->partnumber !== 1 || $frame->size < $frame->end
                    || $frame->length() !== strlen($article['data']) || $frame->begin !== 1
                    || ($stem = CollectionSubject::stem($frame->name)) === null) {
                    return [];
                }
                $names[$frame->name] = true;
                $evidence[(int) $row->binary] = $row;
            }
            foreach ($batches as $batch) {
                $name = $this->verify($batch, false);
                if ($name === null || isset($names[$name]) || ($base = CollectionSubject::stem($name)) === null
                    || ($stem !== null && $base !== $stem)) {
                    return [];
                }
                $stem = $base;
                $names[$name] = true;
                foreach ($batch as $row) {
                    $evidence[(int) $row->binary] = $row;
                }
            }

            return count($evidence) === $cost && count(array_unique(array_column($evidence, 'messageid'))) === $cost ? $evidence : [];
        } catch (Throwable $e) {
            Log::warning('Disputed upload verification stopped', ['group' => $groupId, 'error' => $e::class]);

            return [];
        } finally {
            if ($connected) {
                $this->nntp->doQuit();
            }
        }
    }

    /** Must run inside the merge transaction after locking the source collections. */
    public static function unchanged(int $groupId, ObfuscatedUpload $upload): bool
    {
        $rows = self::source($groupId, $upload->poster)->whereIn('b.id', array_keys($upload->evidence))
            ->lockForUpdate()->get();
        if ($rows->count() !== count($upload->evidence)) {
            return false;
        }
        foreach ($rows as $row) {
            if ((array) $row !== (array) $upload->evidence[$row->binary]) {
                return false;
            }
        }

        return true;
    }

    private static function source(int $groupId, string $poster): Builder
    {
        return DB::table('parts as p')->join('binaries as b', 'b.id', '=', 'p.binaries_id')
            ->join('collections as c', 'c.id', '=', 'b.collections_id')
            ->where('c.groups_id', $groupId)->where('c.fromname', $poster)->where('b.currentparts', 1)
            ->select(['b.id as binary', 'c.id as collection', 'b.totalparts', 'p.partnumber', 'p.number', 'p.messageid', 'p.size', 'c.date']);
    }

    private function validArticle(object $row): bool
    {
        return $row->size > 0 && $row->size <= 2_097_152 && preg_match('/^<?[^\s<>@]+@[^\s<>@]+>?$/D', $row->messageid) === 1;
    }

    /** @param list<object> $rows */
    private function ordered(array $rows, ObfuscatedFile $file): bool
    {
        $previous = 0;
        foreach ($rows as $index => $row) {
            if (! $this->validArticle($row) || (int) $row->totalparts !== $file->totalParts
                || (int) $row->partnumber !== $index + 1 || (int) $row->number <= $previous
                || abs((int) strtotime($row->date) - $file->minTime) > $this->config->gapMinutes * 60
                || ($index + 1 < count($rows) && abs($row->size - $rows[0]->size) > max(16, $rows[0]->size * 0.05))) {
                return false;
            }
            $previous = (int) $row->number;
        }

        return true;
    }

    /** @param list<object> $parts */
    private function verify(array $parts, bool $mediaOnly): ?string
    {
        $first = null;
        $end = 0;
        foreach ($parts as $i => $row) {
            $article = $this->nntp->getArticleByMessageID($row->messageid);
            $part = is_array($article) ? $article['part'] : null;
            $first ??= $part;
            if ($part === null || ($mediaOnly && ! preg_match('~^.+\.(?:mp4|mkv|avi|webm|mov|m4v)$~iD', $part->name))
                || $part->name !== $first->name || $part->size !== $first->size) {
                return null;
            }
            if (! $mediaOnly && count($parts) === 1 && $part->part === null && $part->begin === null && $part->end === null) {
                return $part->size > 0 && $part->size === strlen($article['data']) ? $part->name : null;
            }
            if ($part->part !== $i + 1 || $part->begin !== $end + 1
                || $part->end === null || $part->end <= $end || $part->end > $part->size
                || $part->length() !== strlen($article['data'])) {
                return null;
            }
            $end = $part->end;
        }

        return $end === $first?->size ? $first->name : null;
    }
}
