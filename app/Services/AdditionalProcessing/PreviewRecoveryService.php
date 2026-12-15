<?php

declare(strict_types=1);

namespace App\Services\AdditionalProcessing;

use App\Enums\ImageAssetProfile;
use App\Models\Release;
use App\Services\AdditionalProcessing\Config\ProcessingConfiguration;
use App\Services\AdditionalProcessing\DTO\ArchiveCandidate;
use App\Services\AdditionalProcessing\DTO\MediaSourceHints;
use App\Services\AdditionalProcessing\Media\ArchivedMediaSlicer;
use App\Services\AdditionalProcessing\Media\ImageCandidateRanker;
use App\Services\AdditionalProcessing\Media\MediaArticleFetcher;
use App\Services\AdditionalProcessing\Media\MediaSourceResolver;
use App\Services\AdditionalProcessing\Media\MediaSourceStage;
use App\Services\AdditionalProcessing\State\MediaByteBudget;
use App\Services\AdditionalProcessing\State\ReleaseProcessingContext;
use App\Services\Nzb\NzbParserService;
use App\Services\Nzb\NzbService;
use App\Services\ReleaseImageService;
use App\Services\TempWorkspaceService;
use App\Support\ReleaseSearchIndexSync;
use dariusiii\rarinfo\ArchiveInfo;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Throwable;

/** Image-only processing. Never invoke the full worker, NZB repair or release finalization here. */
final readonly class PreviewRecoveryService
{
    public function __construct(
        private ProcessingConfiguration $config,
        private NzbService $nzbs,
        private NzbParserService $parser,
        private AdditionalWorkPlanner $planner,
        private MediaSourceResolver $resolver,
        private MediaArticleFetcher $fetcher,
        private ArchivedMediaSlicer $slicer,
        private MediaSourceStage $stage,
        private UsenetDownloadService $downloads,
        private MediaExtractionService $media,
        private ReleaseImageService $images,
        private TempWorkspaceService $workspace,
    ) {}

    public static function candidates(bool $control = false): Builder
    {
        $query = DB::table('releases')
            ->where('nzbstatus', 1)->where('passwordstatus', 0)
            ->whereNull(AdditionalCandidateQuery::CLAIM_TOKEN_COLUMN)
            ->whereNull(AdditionalCandidateQuery::CLAIMED_AT_COLUMN)
            ->whereIn('categories_id', DB::table('categories')->select('id')->where('status', 1)->where('disablepreview', 0));

        if ($control) {
            return $query->whereIn('haspreview', [0, 1])->where(function (Builder $query): void {
                $query->where('haspreview', 1)->orWhere('jpgstatus', 1);
            });
        }

        return $query->where('haspreview', 0)->where('jpgstatus', 0);
    }

    /** @return array{result:string,source:string,tail:string,bytes:int} */
    public function inspect(Release $release, string $group, string $mode, bool $control = false): array
    {
        $context = new ReleaseProcessingContext($release);
        $context->releaseGroupName = $group;
        $context->mediaBudget = new MediaByteBudget($this->config->mediaMaxBytes);
        $source = 'none';
        $this->downloads->beginReleaseScope();
        try {
            $result = $this->inspectRelease($context, $mode, $control, $source);
        } finally {
            $metrics = $this->downloads->finishReleaseScope();
            if ($context->tmpPath !== '') {
                File::deleteDirectory($context->tmpPath);
            }
        }

        return ['result' => $result, 'source' => $source, 'tail' => $context->mp4TailStatus, 'bytes' => $metrics->bytesDownloaded];
    }

    private function inspectRelease(ReleaseProcessingContext $context, string $mode, bool $control, string &$source): string
    {
        $release = $context->release;
        if (! preg_match('/^[a-z0-9_-]+$/iD', $release->guid)) {
            return 'invalid-guid';
        }
        if (! $control) {
            foreach (['jpgstatus' => $this->images->jpgSavePath, 'haspreview' => $this->images->imgSavePath] as $flag => $directory) {
                $existing = $this->images->imagePath($directory, $release->guid.'_thumb');
                if ($existing !== null && $this->media->isUsableImage($existing)) {
                    $source = 'existing-'.$flag;

                    return $mode === 'apply' ? $this->publish($release, $flag, $existing, true) : 'recoverable';
                }
            }
        }

        $xml = $this->nzbs->readNzbContents($release->guid);
        if ($xml === false) {
            return 'missing-nzb';
        }
        // Keep distinct XML file nodes separate even when their subjects coincide.
        try {
            $context->nzbContents = array_values($this->parser->parseNzbFileList($xml, ['no-file-key' => true]));
        } catch (\ErrorException) {
            return 'unreadable-nzb';
        }
        if ($context->nzbContents === []) {
            return 'unreadable-nzb';
        }
        $plan = $context->workPlan = $this->planner->plan($context->nzbContents, $context->releaseGroupName);
        if ($mode === 'dry-run') {
            $source = sprintf('pictures=%d,archives=%d,videos=%d,par2=%d', count($plan->imageCandidates),
                count($plan->archiveCandidates), count($plan->mainVideoSourceIndexes) + (int) ($plan->sampleMessageIds !== []),
                count($plan->par2IndexCandidates));

            return 'inspected';
        }
        $context->tmpPath = $this->workspace->createReleaseTempFolder($this->config->tmpUnrarPath, 'preview-'.bin2hex(random_bytes(12)));
        $context->mediaClockStart = hrtime(true) / 1e9;
        $deadline = min($context->mediaClockStart + $this->config->mediaStageMaxSeconds, $context->workDeadline($this->config->releaseProcessingTimeout));
        try {
            $mapping = $context->mediaPlan = $this->resolver->resolve($context);
        } catch (Throwable) {
            // A failed optional PAR2 lookup must not hide directly posted images.
            $mapping = null;
        }
        if ($mapping !== null) {
            $renamed = $this->planner->mappedNames($context->nzbContents, $mapping);
            $plan = $context->workPlan = $plan->withMappedNames($this->planner->plan($renamed, $context->releaseGroupName));
        }

        $path = $this->findPicture($context, $deadline, $source);
        $flag = 'jpgstatus';
        if ($path === null && $this->config->processThumbnails && ! $context->groupUnavailable && hrtime(true) / 1e9 < $deadline) {
            $flag = 'haspreview';
            $path = $this->findFrame($context, $deadline, $source);
        }
        if ($path === null) {
            return match (true) {
                $context->groupUnavailable => 'group-unavailable',
                hrtime(true) / 1e9 >= $deadline => 'deadline',
                $context->mediaBudget?->exhausted() => 'budget-exhausted',
                $plan->imageCandidates === [] && $plan->archiveCandidates === [] && $plan->mainVideoSourceIndexes === [] && $plan->sampleMessageIds === [] => 'no-source',
                $source === 'posted-picture' => 'picture-unavailable-or-rejected',
                $source === 'archive' => 'no-readable-archive-media',
                $source === 'none' => 'no-source',
                default => 'no-usable-frame',
            };
        }

        return $mode === 'apply' && ! $control ? $this->publish($release, $flag, $path) : 'recoverable';
    }

    private function findPicture(ReleaseProcessingContext $context, float $deadline, string &$source): ?string
    {
        $plan = $context->workPlan;
        if ($plan === null) {
            return null;
        }
        foreach ($plan->imageCandidates as $image) {
            $source = 'posted-picture';
            $path = $this->download($context, $image->messageIds, $this->config->mediaImageMaxBytes, $deadline);
            if ($path !== null && $this->media->isUsableImage($path)) {
                return $path;
            }
        }

        $attempts = 0;
        foreach ($plan->prioritizedArchiveCandidates() as $candidate) {
            if (! $candidate->likelyFirstVolume || ! $candidate->hasFirstSegment) {
                continue;
            }
            if (++$attempts > 3 || $context->groupUnavailable || hrtime(true) / 1e9 >= $deadline) {
                break;
            }
            $source = 'archive';
            $path = $this->readArchive($context, $candidate, $deadline);
            if ($path !== null) {
                $source = 'archive-picture';

                return $path;
            }
            if ($context->archivedMedia !== []) {
                break;
            }
        }

        return null;
    }

    private function readArchive(ReleaseProcessingContext $context, ArchiveCandidate $candidate, float $deadline): ?string
    {
        $path = $this->download($context, $candidate->messageIds, $this->config->mediaSampleMaxBytes, $deadline);
        if ($path === null) {
            return null;
        }
        $data = File::get($path);
        $archive = new ArchiveInfo;
        if (! $archive->setData($data, true) || $archive->error || ! empty($archive->isEncrypted)) {
            return null;
        }
        $files = $archive->getArchiveFileList(false);
        if (! is_array($files)) {
            return null;
        }
        $this->slicer->register($context, $data, $files, $candidate);
        if (! $this->config->processJPGSample) {
            return null;
        }
        $complete = ArchiveExtractionService::completeStoredEntries($files);
        $pictures = array_filter($files, fn ($file): bool => isset($complete[$file['name'] ?? ''])
            && $complete[$file['name']] <= $this->config->mediaImageMaxBytes && preg_match('/\.(jpe?g|png|webp)$/i', $file['name']) === 1);
        $pictures = ImageCandidateRanker::sort(array_values($pictures), fn ($file) => $file['name'], fn ($file) => (int) $file['size']);
        foreach (array_slice($pictures, 0, 3) as $file) {
            $offset = (int) explode('-', $file['range'])[0];
            if ($offset < 0 || $offset + $file['size'] > strlen($data)) {
                continue;
            }
            $picture = $context->tmpPath.'stored.img';
            File::put($picture, substr($data, $offset, $file['size']));
            if ($this->media->isUsableImage($picture)) {
                return $picture;
            }
        }

        return null;
    }

    private function findFrame(ReleaseProcessingContext $context, float $deadline, string &$source): ?string
    {
        $frame = null;
        $capture = function (string $path, MediaSourceHints $hints, string $kind) use ($context, &$source, &$frame, $deadline): bool {
            if (hrtime(true) / 1e9 >= $deadline) {
                return false;
            }
            $source = $kind;
            $frame = $this->media->previewFrame($path, $context->tmpPath, $hints);

            return $frame !== null;
        };
        $sample = $context->workPlan->sampleMessageIds ?? [];
        if ($sample !== []) {
            $path = $this->download($context, $sample, $this->config->mediaSampleMaxBytes, $deadline);
            if ($path !== null && $capture($path, MediaSourceHints::head(null, (int) File::size($path)), 'video-sample')) {
                return $frame;
            }
        }
        if ($this->stage->hasWork($context)) {
            $this->stage->run($context, $capture);
        }

        return $frame;
    }

    /** @param list<string> $ids */
    private function download(ReleaseProcessingContext $context, array $ids, int $max, float $deadline): ?string
    {
        $path = $context->tmpPath.bin2hex(random_bytes(6)).'.bin';
        $budget = $context->mediaBudget;
        if ($budget === null || $ids === [] || count($ids) > 128) {
            return null;
        }
        $estimate = 0;
        foreach ($context->nzbContents as $file) {
            if (($file['segments'][0] ?? null) === $ids[0]) {
                $estimate = (int) ceil($file['size'] / count($file['segments']));
                break;
            }
        }
        if ($estimate <= 0) {
            return null;
        }
        $written = $this->fetcher->append($context, $ids, 0, 0, $max, $path, $budget, $deadline, $estimate);

        return $written > 0 ? $path : null;
    }

    private function publish(Release $release, string $flag, string $path, bool $existing = false): string
    {
        $directory = $flag === 'jpgstatus' ? $this->images->jpgSavePath : $this->images->imgSavePath;
        $name = $release->guid.'_thumb';
        $staged = null;
        if (! $existing) {
            $profile = $flag === 'jpgstatus' ? ImageAssetProfile::Sample : ImageAssetProfile::Preview;
            $staged = $this->images->saveLocalImage('recover-'.bin2hex(random_bytes(12)), $path, $directory, $profile)->path;
            if ($staged === null) {
                return 'save-failed';
            }
        }
        try {
            $result = DB::transaction(function () use ($release, $directory, $name, $flag, $staged, $path): string {
                $query = self::candidates()->where('id', $release->id)->where('guid', $release->guid)
                    ->where('categories_id', $release->categories_id)->where('groups_id', $release->groups_id);
                if ((clone $query)->lockForUpdate()->first(['id']) === null) {
                    return 'changed';
                }
                if ($staged !== null) {
                    // A hard link publishes atomically without overwriting a concurrent writer.
                    $target = rtrim($directory, '/').'/'.$name.'.'.$this->images->outputExtension();
                    if ($this->images->imageExists($directory, $name) || ! @link($staged, $target)) {
                        return 'publish-failed';
                    }
                } elseif ($this->images->imagePath($directory, $name) !== $path) {
                    return 'changed';
                }

                return $query->update([$flag => 1]) === 1 ? 'saved' : 'changed';
            });
        } finally {
            if ($staged !== null) {
                File::delete($staged);
            }
        }
        if ($result === 'saved') {
            try {
                ReleaseSearchIndexSync::forIds([$release->id]);
            } catch (Throwable) {
                return 'saved-search-failed';
            }
        }

        return $result;
    }
}
