<?php

declare(strict_types=1);

namespace App\Services\AdditionalProcessing\Media;

use App\Services\AdditionalProcessing\DTO\ArchiveCandidate;
use App\Services\AdditionalProcessing\DTO\ArchivedMediaEntry;
use App\Services\AdditionalProcessing\Enums\VideoContainer;
use App\Services\AdditionalProcessing\State\MediaByteBudget;
use App\Services\AdditionalProcessing\State\ReleaseProcessingContext;
use App\Services\Yenc\YencPart;

/**
 * Keep the original chunk offsets. Only the downloaded head and verified boxes
 * following mdat are written to the seekable temporary file.
 */
final readonly class Mp4TailRecovery
{
    private const int MAX_TAIL = 4_194_304;

    private const int MAX_FILE = 1_099_511_627_776;

    public function __construct(private MediaArticleFetcher $fetcher, private ArchivedMediaSlicer $slicer) {}

    public function recover(
        ReleaseProcessingContext $context,
        ArchivedMediaEntry|int $source,
        ?YencPart $first,
        string $path,
        MediaByteBudget $budget,
        float $deadline,
    ): bool {
        // A partial or malformed volume must not abort normal release finalization.
        try {
            return $this->restoreIndex($context, $source, $first, $path, $budget, $deadline);
        } catch (\Exception) {
            $context->mp4TailStatus = 'tail-read-error';

            return false;
        }
    }

    private function restoreIndex(
        ReleaseProcessingContext $context,
        ArchivedMediaEntry|int $source,
        ?YencPart $first,
        string $path,
        MediaByteBudget $budget,
        float $deadline,
    ): bool {
        $context->mp4TailStatus = 'no-trailing-index-candidate';
        $head = file_get_contents($path, false, null, 0, 1048576);
        if ($head === false || VideoContainer::detect($head) !== VideoContainer::Mp4) {
            return false;
        }
        $offset = $this->afterMediaData($head);
        if ($offset === null) {
            return false;
        }

        $context->mp4TailStatus = 'unverified-source';
        if ($source instanceof ArchivedMediaEntry) {
            $volume = $this->lastVolume($context, $source);
            if ($volume === null) {
                return false;
            }
            $index = $volume->sourceIndex;
            $size = $source->realSize;
        } else {
            if ($first === null || $first->offset() !== 0 || $first->name === ''
                || ($first->part !== null && $first->part !== 1)) {
                return false;
            }
            $index = $source;
            $size = $first->size;
        }

        $needed = $size - $offset;
        $file = $context->nzbContents[$index] ?? [];
        $count = count($file['segments'] ?? []);
        if ($offset < filesize($path) || $needed < 8 || $needed > self::MAX_TAIL || $size > self::MAX_FILE
            || $count === 0 || ($file['filecount'] ?? 1) !== 1 || ! ($file['firstsegment'] ?? true)
            || ($file['partstotal'] ?? $count) > $count) {
            return false;
        }

        $remaining = self::MAX_TAIL;
        $end = $size;
        $header = null;
        if ($source instanceof ArchivedMediaEntry) {
            $context->mp4TailStatus = 'unverified-final-volume';
            $header = $this->fetcher->rangeArticle($context, $index, 0, $budget, $deadline, self::MAX_TAIL);
            if ($header === null || $header[1]->offset() !== 0) {
                return false;
            }
            [$bytes, $first] = $header;
            $remaining -= strlen($bytes);
            $expected = ArchiveCandidate::fileName($volume->title);
            $mapped = $context->mediaPlan?->mappedFiles[$index]->file ?? null;
            if (strtolower($first->name) !== $expected
                && ($mapped === null || $mapped->size !== $first->size || ! $mapped->matchesStartOf($bytes))) {
                return false;
            }
            $range = $this->slicer->finalRange($bytes, $source, $source->sourceIndex !== $index);
            if ($range === null || $range[1] > $first->size || $needed > $range[1] - $range[0]) {
                return false;
            }
            $end = $range[1];
        }

        $context->mp4TailStatus = 'tail-unavailable';
        $next = $first->size;
        $tail = '';
        for ($i = $count - 1; $i >= 0 && $i >= $count - 32 && $next > $end - $needed; $i--) {
            $article = $i === 0 && $header !== null ? $header
                : $this->fetcher->rangeArticle($context, $index, $i, $budget, $deadline, $remaining - strlen($tail));
            if ($article === null) {
                return false;
            }
            [$data, $part] = $article;
            if ($part->size !== $first->size || $part->name !== $first->name
                || $part->offset() + strlen($data) !== $next || strlen($tail) + strlen($data) > self::MAX_TAIL) {
                return false;
            }
            $tail = $data.$tail;
            $next = $part->offset();
        }

        $context->mp4TailStatus = 'invalid-tail';
        if ($next > $end - $needed || hrtime(true) / 1e9 >= $deadline) {
            return false;
        }
        $boxes = substr($tail, $end - $needed - $next, $needed);
        if (! $this->hasIndex($boxes)) {
            return false;
        }

        $context->mp4TailStatus = 'sparse-write-failed';
        $handle = fopen($path, 'r+b');
        if ($handle === false) {
            return false;
        }
        try {
            if (fseek($handle, $offset) !== 0 || fwrite($handle, $boxes) !== $needed) {
                return false;
            }
        } finally {
            fclose($handle);
            clearstatcache(true, $path);
        }
        $context->mp4TailStatus = 'index-restored';

        return true;
    }

    /** Only accept an unambiguous, consecutive set beginning at the actual first volume. */
    private function lastVolume(ReleaseProcessingContext $context, ArchivedMediaEntry $entry): ?ArchiveCandidate
    {
        $candidates = $context->workPlan->archiveCandidates ?? [];
        $first = null;
        foreach ($candidates as $candidate) {
            if ($candidate->sourceIndex === $entry->sourceIndex) {
                $first = $candidate;
                break;
            }
        }
        if ($first === null || ! str_starts_with($first->volumeSet(), 'rar:')) {
            return null;
        }
        $volumes = [];
        $numbered = preg_match('/\.part0*1\.rar$/', ArchiveCandidate::fileName($first->title)) === 1;
        foreach ($candidates as $candidate) {
            if ($candidate->volumeSet() !== $first->volumeSet()) {
                continue;
            }
            $name = ArchiveCandidate::fileName($candidate->title);
            $number = match (true) {
                $numbered && preg_match('/\.part(\d+)\.rar$/', $name, $match) === 1 => (int) $match[1],
                ! $numbered && preg_match('/\.r(\d+)$/', $name, $match) === 1 => (int) $match[1] + 2,
                ! $numbered && ! preg_match('/\.part\d+\.rar$/', $name) && str_ends_with($name, '.rar') => 1,
                default => 0,
            };
            if ($number < 1 || isset($volumes[$number]) || ! $candidate->hasFirstSegment
                || ($context->nzbContents[$candidate->sourceIndex]['filecount'] ?? 1) !== 1) {
                return null;
            }
            $volumes[$number] = $candidate;
        }

        if (($volumes[1] ?? null) !== $first || max(array_keys($volumes)) !== count($volumes)) {
            return null;
        }
        $split = $entry->inVolumeEnd + 1 - $entry->rangeStart < $entry->realSize;

        return $split === (count($volumes) > 1) ? $volumes[count($volumes)] : null;
    }

    private function afterMediaData(string $head): ?int
    {
        $at = 0;
        for ($i = 0; $i < 64 && ($box = $this->box($head, $at)) !== null; $i++) {
            [$type, $length] = $box;
            if ($type === 'moov' || $type === 'moof') {
                return null;
            }
            $at += $length;
            if ($type === 'mdat' && $at >= strlen($head)) {
                return $at;
            }
        }

        return null;
    }

    private function hasIndex(string $boxes): bool
    {
        $found = false;
        $at = 0;
        for ($i = 0; $i < 64 && $at < strlen($boxes); $i++) {
            $box = $this->box($boxes, $at);
            if ($box === null || $at + $box[1] > strlen($boxes)) {
                return false;
            }
            if ($box[0] === 'moov') {
                if ($found || $box[1] < 16) {
                    return false;
                }
                $found = true;
            }
            $at += $box[1];
        }

        return $found && $at === strlen($boxes);
    }

    /** @return array{string,int}|null */
    private function box(string $data, int $offset): ?array
    {
        if ($offset + 8 > strlen($data)) {
            return null;
        }
        $length = unpack('N', $data, $offset)[1];
        if ($length === 1) {
            if ($offset + 16 > strlen($data)) {
                return null;
            }
            $length = unpack('J', $data, $offset + 8)[1];
            if ($length < 16) {
                return null;
            }
        }

        return $length < 8 || $length > self::MAX_FILE ? null : [substr($data, $offset + 4, 4), $length];
    }
}
