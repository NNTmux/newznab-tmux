<?php

declare(strict_types=1);

namespace App\Services\AdditionalProcessing\Media;

use App\Services\AdditionalProcessing\Enums\DownloadKind;
use App\Services\AdditionalProcessing\State\MediaByteBudget;
use App\Services\AdditionalProcessing\State\ReleaseProcessingContext;
use App\Services\AdditionalProcessing\UsenetDownloadService;
use App\Services\Yenc\YencPart;

/**
 * Appends consecutive articles of one NZB file to a local file.
 *
 * Every article's yEnc header must say it starts where the previous one ended,
 * so a missing article or out-of-order NZB never produces a file with a hole in it.
 */
class MediaArticleFetcher
{
    public function __construct(private readonly UsenetDownloadService $downloadService) {}

    /**
     * Random access requires a verified yEnc range, even on cache hits.
     *
     * @return array{string, YencPart}|null
     */
    public function rangeArticle(ReleaseProcessingContext $context, int $source, int $index, MediaByteBudget $budget, float $deadline, int $limit): ?array
    {
        $file = $context->nzbContents[$source] ?? [];
        $id = $file['segments'][$index] ?? '';
        $estimate = (int) ceil(($file['size'] ?? 0) / max(1, count($file['segments'] ?? [])));
        foreach ($file['segment_metadata'] ?? [] as $segment) {
            if ($segment['message_id'] === $id) {
                $estimate = (int) $segment['bytes'];
                break;
            }
        }
        if ($id === '' || $context->groupUnavailable || hrtime(true) / 1e9 >= $deadline
            || $estimate <= 0 || $estimate > $limit || ! $budget->allows($estimate)) {
            return null;
        }

        $result = $this->downloadService->downloadArticle(DownloadKind::MediaSource, $id, $context->releaseGroupName, $context->release->id);
        $context->groupUnavailable = $result['groupUnavailable'];
        $data = $result['data'];
        if (! $result['success'] || ! is_string($data) || $data === '') {
            return null;
        }

        $length = strlen($data);
        $fits = $budget->allows($length) && $length <= $limit;
        $budget->spend($length);
        $part = $result['part'];
        if (! $fits || $part === null || $part->name === '' || $part->offset() < 0
            || ($part->part !== null && $part->part !== $index + 1)
            || ($part->length() ?? $part->size) !== $length || $part->offset() + $length > $part->size) {
            return null;
        }

        return [$data, $part];
    }

    /**
     * @param  list<string>  $segments  the NZB file's message IDs, in order
     * @param  int|null  $expectedOffset  file offset the first article must start at, or null to accept any
     * @param  float  $deadline  hrtime seconds after which no article is requested
     * @return int bytes appended to $path
     */
    public function append(
        ReleaseProcessingContext $context,
        array $segments,
        int $fromSegment,
        ?int $expectedOffset,
        int $maxBytes,
        string $path,
        MediaByteBudget $budget,
        float $deadline,
        int $articleEstimate,
        ?YencPart &$firstPart = null,
    ): int {
        $written = 0;

        for ($index = max(0, $fromSegment); $index < count($segments) && $written < $maxBytes; $index++) {
            if ($context->groupUnavailable || hrtime(true) / 1e9 >= $deadline || ! $budget->allows($articleEstimate)) {
                break;
            }

            $result = $this->downloadService->downloadArticle(
                DownloadKind::MediaSource,
                (string) $segments[$index],
                $context->releaseGroupName,
                $context->release->id,
            );
            if ($result['groupUnavailable']) {
                $context->groupUnavailable = true;

                break;
            }
            if (! $result['success'] || ! is_string($result['data'])) {
                break;
            }

            $length = strlen($result['data']);
            $fits = $budget->allows($length);
            $budget->spend($length);
            $part = $result['part'];
            if (! $fits || $length === 0 || ($part?->length() !== null && $part->length() !== $length)
                || ($firstPart !== null && $part !== null && ($part->name !== $firstPart->name || $part->size !== $firstPart->size))) {
                break;
            }
            // A cached copy has no yEnc header; only a file's first article is placed without one.
            $offset = $result['part']?->offset() ?? ($index === 0 && $expectedOffset === 0 ? 0 : null);
            if ($offset === null || ($expectedOffset !== null && $offset !== $expectedOffset)) {
                break;
            }

            if ($index === 0) {
                $firstPart = $result['part'];
            }
            $chunk = substr($result['data'], 0, $maxBytes - $written);
            if (file_put_contents($path, $chunk, FILE_APPEND) === false) {
                break;
            }
            $written += strlen($chunk);
            $expectedOffset = $offset + strlen($result['data']);
        }

        return $written;
    }
}
