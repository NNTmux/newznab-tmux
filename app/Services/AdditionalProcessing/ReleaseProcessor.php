<?php

declare(strict_types=1);

namespace App\Services\AdditionalProcessing;

use App\Models\UsenetGroup;
use App\Services\AdditionalProcessing\Config\ProcessingConfiguration;
use App\Services\AdditionalProcessing\DTO\AdditionalWorkPlan;
use App\Services\AdditionalProcessing\DTO\ArchiveCandidate;
use App\Services\AdditionalProcessing\DTO\ReleaseProcessingResult;
use App\Services\AdditionalProcessing\Enums\DownloadKind;
use App\Services\AdditionalProcessing\Enums\ProcessingOutcome;
use App\Services\AdditionalProcessing\Enums\ProcessingStage;
use App\Services\AdditionalProcessing\Media\ArchivedMediaSlicer;
use App\Services\AdditionalProcessing\Media\ImageCandidateRanker;
use App\Services\AdditionalProcessing\Media\MediaArticleFetcher;
use App\Services\AdditionalProcessing\Media\MediaSourceResolver;
use App\Services\AdditionalProcessing\Media\MediaSourceStage;
use App\Services\AdditionalProcessing\State\PersistenceMetricsCollector;
use App\Services\AdditionalProcessing\State\ProcessingMetrics;
use App\Services\AdditionalProcessing\State\ReleaseProcessingContext;
use App\Services\NameFixing\SeasonPackDetector;
use App\Services\Releases\ReleaseBrowseService;
use App\Services\TempWorkspaceService;
use dariusiii\rarinfo\SzipInfo;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * Stateless release processor for additional post-processing.
 */
class ReleaseProcessor
{
    /**
     * @var array<int, string>
     */
    private array $groupNameCache = [];

    private readonly MediaSourceResolver $mediaSourceResolver;

    private readonly ArchivedMediaSlicer $archivedMediaSlicer;

    private readonly MediaSourceStage $mediaSourceStage;

    public function __construct(
        private readonly ProcessingConfiguration $config,
        private readonly NzbContentParser $nzbParser,
        private readonly AdditionalWorkPlanner $workPlanner,
        private readonly ArchiveExtractionService $archiveService,
        private readonly MediaExtractionService $mediaService,
        private readonly UsenetDownloadService $downloadService,
        private readonly ReleaseFileManager $releaseManager,
        private readonly ReleaseFilesArchiveFallback $archiveFallback,
        private readonly TempWorkspaceService $tempWorkspace,
        private readonly ConsoleOutputService $output,
        private readonly ?ReleaseSearchSyncCoordinator $searchSyncCoordinator = null,
        private readonly ?PersistenceMetricsCollector $persistenceMetricsCollector = null,
        private readonly ?ReleaseRenamingService $releaseRenamingService = null,
        ?MediaSourceResolver $mediaSourceResolver = null,
        ?ArchivedMediaSlicer $archivedMediaSlicer = null,
        ?MediaSourceStage $mediaSourceStage = null,
    ) {
        $this->mediaSourceResolver = $mediaSourceResolver ?? new MediaSourceResolver($config, $downloadService);
        $this->archivedMediaSlicer = $archivedMediaSlicer ?? new ArchivedMediaSlicer($config);
        $this->mediaSourceStage = $mediaSourceStage ?? new MediaSourceStage(
            $config,
            $mediaService,
            new MediaArticleFetcher($downloadService),
            $this->archivedMediaSlicer,
            $output,
        );
    }

    public function process(ReleaseProcessingContext $context, string $mainTmpPath): ReleaseProcessingResult
    {
        $metrics = new ProcessingMetrics;
        $releaseId = (int) $context->release->id;
        $persistenceMetricsCollector = $this->persistenceMetricsCollector ?? new PersistenceMetricsCollector;
        $searchSyncCoordinator = $this->searchSyncCoordinator
            ?? new ReleaseSearchSyncCoordinator(
                $persistenceMetricsCollector,
            );

        $persistenceMetricsCollector->beginReleaseScope($releaseId);
        $searchSyncCoordinator->beginReleaseScope($releaseId);
        $this->downloadService->beginReleaseScope();

        app(UnrarRunner::class)->setDeadline($context->workDeadline($this->config->releaseProcessingTimeout));
        try {
            $result = $this->processRelease($context, $mainTmpPath, $metrics);
        } finally {
            app(UnrarRunner::class)->setDeadline(null);
            $context->releaseDownloadedArchives();
            try {
                try {
                    $searchSyncCoordinator->finishReleaseScope();
                } catch (\Throwable) {
                    Log::warning('Additional processing search synchronization failed', ['release_id' => $releaseId]);
                }
            } finally {
                $persistenceMetrics = $persistenceMetricsCollector->finishReleaseScope();
                $downloadMetrics = $this->downloadService->finishReleaseScope();
            }
        }

        return $result->withPerformance(
            $metrics->elapsedSeconds(),
            $metrics->stageDurations(),
            $downloadMetrics,
            $persistenceMetrics,
        );
    }

    private function processRelease(
        ReleaseProcessingContext $context,
        string $mainTmpPath,
        ProcessingMetrics $metrics,
    ): ReleaseProcessingResult {
        $release = $context->release;

        $this->output->echoReleaseStart($release->id, $release->size);
        $this->output->setProcessTitle((int) $release->id);

        try {
            $context->tmpPath = $metrics->measure(
                ProcessingStage::WorkspacePreparation,
                fn (): string => $this->tempWorkspace->createReleaseTempFolder($mainTmpPath, $release->guid),
            );
        } catch (\Throwable $e) {
            $this->output->warning('Unable to prepare release temp directory: '.$e->getMessage());

            return $this->result(
                $context,
                ProcessingOutcome::TemporaryWorkspaceUnavailable,
                reason: $e->getMessage(),
            );
        }

        try {
            $releaseNameChanged = false;
            $releaseNeededNfo = false;
            $nzbResult = $metrics->measure(
                ProcessingStage::NzbParsing,
                fn (): array => $this->nzbParser->parseNzb($release->guid),
            );
            if ($nzbResult['error'] !== null) {
                $this->output->warning($nzbResult['error']);
                $this->releaseManager->deleteRelease($release);

                return $this->result(
                    $context,
                    ProcessingOutcome::DeletedBrokenNzb,
                    reason: $nzbResult['error'],
                );
            }

            $context->nzbContents = array_values($nzbResult['contents']);
            if (($timeoutResult = $this->processingTimeoutResult($context, $metrics)) !== null) {
                return $timeoutResult;
            }

            $releaseNameChanged = $metrics->measure(
                ProcessingStage::ReleaseInitialization,
                function () use ($context): bool {
                    $this->initializeContext($context);

                    return $this->releaseManager->processReleaseNameFromNzbContents($context->nzbContents, $context);
                },
            );
            $releaseNeededNfo = $context->releaseHasNoNFO;
            $bookFlood = $metrics->measure(
                ProcessingStage::MessageIdSelection,
                fn (): bool => $this->prepareMessageIds($context),
            );
            if ($context->workPlan?->par2IndexCandidates !== [] && $this->shouldProcessDownloads()) {
                $metrics->measure(
                    ProcessingStage::MediaSourcePlanning,
                    fn () => $this->applyMediaSourcePlan($context),
                );
                if (($timeoutResult = $this->processingTimeoutResult($context, $metrics)) !== null) {
                    return $timeoutResult;
                }
            }

            $probe = $this->downloadProbe($context);
            if ($probe !== null && $context->workPlan?->probeIsOnlyFile === true && str_starts_with($probe[1], "PAR2\0PKT")) {
                $this->output->warning('Release '.$release->id.' only contains PAR2 data, deleting.');
                $this->releaseManager->deleteRelease($release);

                return $this->result(
                    $context,
                    ProcessingOutcome::DeletedPar2Only,
                    reason: 'The release only contains PAR2 recovery data.',
                );
            }

            // The probed file may be an archive behind an obfuscated name.
            $probedArchive = $probe !== null && ArchiveExtractionService::hasArchiveSignature($probe[1]) ? $probe : null;
            if ($probedArchive !== null) {
                $context->nzbHasCompressedFile = true;
                $context->unplannedArchiveSeen = true;
            }

            if ($this->shouldProcessDownloads()) {
                $metrics->measure(
                    ProcessingStage::DirectDownloads,
                    fn () => $this->processMessageIdDownloads($context),
                );
                if (($timeoutResult = $this->processingTimeoutResult($context, $metrics)) !== null) {
                    return $timeoutResult;
                }

                if (! $bookFlood && $context->nzbHasRawMediaFile
                    && (! $context->nzbHasCompressedFile || ($context->archivesAreCompanions = $this->archivesAreCompanions($context)))
                ) {
                    $metrics->measure(
                        ProcessingStage::DirectDownloads,
                        fn () => $this->processNzbRawMediaFiles($context),
                    );
                    if (($timeoutResult = $this->processingTimeoutResult($context, $metrics)) !== null) {
                        return $timeoutResult;
                    }
                }

                if (! $bookFlood && $context->nzbHasCompressedFile) {
                    $triedCompressedMids = [];
                    $metrics->measure(
                        ProcessingStage::ArchiveDownloads,
                        function () use ($context, &$triedCompressedMids, $probedArchive): void {
                            if ($probedArchive !== null) {
                                $this->processProbedArchive($context, $probedArchive[0], $probedArchive[1]);
                            }
                            $this->processNzbCompressedFiles($context, false, $triedCompressedMids);
                        },
                    );
                    if (($timeoutResult = $this->processingTimeoutResult($context, $metrics)) !== null) {
                        return $timeoutResult;
                    }

                    if ($this->config->fetchLastFiles) {
                        $metrics->measure(
                            ProcessingStage::ArchiveDownloads,
                            function () use ($context, &$triedCompressedMids): void {
                                $this->processNzbCompressedFiles($context, true, $triedCompressedMids);
                            },
                        );
                        if (($timeoutResult = $this->processingTimeoutResult($context, $metrics)) !== null) {
                            return $timeoutResult;
                        }
                    }

                    if (! $context->releaseHasPassword) {
                        $metrics->measure(
                            ProcessingStage::ExtractedFiles,
                            fn () => $this->processExtractedFiles($context),
                        );
                        if (($timeoutResult = $this->processingTimeoutResult($context, $metrics)) !== null) {
                            return $timeoutResult;
                        }
                    }

                    $this->runDeferredArchiveNameChecks($context);
                }

                if (! $context->foundJPGSample && $this->config->processJPGSample && ! $context->releaseHasPassword && ! $context->groupUnavailable) {
                    $metrics->measure(ProcessingStage::ArchiveFallbacks, fn () => $this->archiveFallback->processJpgFromReleaseFiles($context));
                }

                if ($this->mediaSourceStage->hasWork($context)) {
                    $metrics->measure(
                        ProcessingStage::MediaSources,
                        fn () => $this->mediaSourceStage->run($context),
                    );
                    if (($timeoutResult = $this->processingTimeoutResult($context, $metrics)) !== null) {
                        return $timeoutResult;
                    }
                }

                $metrics->measure(ProcessingStage::ArchiveFallbacks, function () use ($context): void {
                    if ($context->releaseHasNoNFO) {
                        $this->archiveFallback->processNfoFromDownloadedArchives($context);
                    }

                    if ($context->releaseHasNoNFO) {
                        $this->archiveFallback->processNfoFromReleaseFiles($context);
                    }
                });
            }

            $metrics->measure(
                ProcessingStage::Finalization,
                fn () => $this->releaseManager->finalizeRelease($context, $this->config->processPasswords),
            );

            $artifactsCreated = $releaseNameChanged || $this->createdArtifacts($context, $releaseNeededNfo);
            $outcome = match (true) {
                $context->releaseHasPassword => ProcessingOutcome::Passworded,
                $context->groupUnavailable => ProcessingOutcome::GroupUnavailable,
                ! $artifactsCreated => ProcessingOutcome::NoUsefulArtifacts,
                default => ProcessingOutcome::Completed,
            };

            return $this->result(
                $context,
                $outcome,
                $artifactsCreated,
                reason: match ($outcome) {
                    ProcessingOutcome::Passworded => 'Password protection was detected.',
                    ProcessingOutcome::GroupUnavailable => 'The release group was unavailable during processing.',
                    ProcessingOutcome::NoUsefulArtifacts => 'Processing completed without creating useful artifacts.',
                    default => '',
                },
            );
        } finally {
            if ($context->tmpPath !== '') {
                try {
                    $metrics->measure(
                        ProcessingStage::WorkspaceCleanup,
                        fn () => $this->tempWorkspace->clearDirectory($context->tmpPath, false),
                    );
                } catch (\Throwable) {
                    Log::warning('Additional processing workspace cleanup failed', ['release_id' => $release->id]);
                }
            }
        }
    }

    /**
     * Sample the first segment of files the planner couldn't classify by name, stopping at the
     * first archive. Obfuscated uploads can post each PAR2 volume as its own release; the first
     * bytes of a lone file give them away, so its sample is returned whatever it holds.
     *
     * @return array{0: ArchiveCandidate, 1: string}|null
     */
    private function downloadProbe(ReleaseProcessingContext $context): ?array
    {
        foreach ($context->workPlan->probeCandidates ?? [] as $candidate) {
            if ($context->groupUnavailable) {
                return null;
            }

            $result = $this->downloadService->download(
                DownloadKind::Compressed,
                [$candidate->messageIds[0]],
                $context->releaseGroupName,
                $context->release->id,
            );

            if ($result['groupUnavailable']) {
                $context->groupUnavailable = true;
            }

            if (! $result['success'] || ! is_string($result['data'])) {
                continue;
            }

            if ($context->workPlan->probeIsOnlyFile || ArchiveExtractionService::hasArchiveSignature($result['data'])) {
                return [$candidate, $result['data']];
            }
        }

        return null;
    }

    private function processProbedArchive(ReleaseProcessingContext $context, ArchiveCandidate $candidate, string $data): void
    {
        if ($context->groupUnavailable) {
            return;
        }

        if (! str_starts_with($data, SzipInfo::MARKER_SIGNATURE)) {
            // Batch downloads can return a partial body as success when a later article is missing.
            foreach (array_slice($candidate->messageIds, 1) as $messageId) {
                $result = $this->downloadService->download(
                    DownloadKind::Compressed,
                    [$messageId],
                    $context->releaseGroupName,
                    $context->release->id,
                );
                if ($result['groupUnavailable']) {
                    $context->groupUnavailable = true;
                }
                if (! $result['success'] || ! is_string($result['data'])) {
                    return;
                }

                $data .= $result['data'];
            }
        }

        $this->output->echoCompressedDownload();
        $this->processArchiveData(
            $context,
            $data,
            $candidate->tailMessageIds,
            false,
            $candidate->title,
            $candidate,
        );
    }

    private function shouldProcessDownloads(): bool
    {
        return $this->config->processPasswords
            || $this->config->processThumbnails
            || $this->config->processMediaInfo
            || $this->config->processAudioInfo
            || $this->config->processVideo
            || $this->config->processJPGSample;
    }

    private function prepareMessageIds(ReleaseProcessingContext $context): bool
    {
        $workPlan = $this->workPlanner->plan(
            $context->nzbContents,
            $context->releaseGroupName,
        );
        $this->useWorkPlan($context, $workPlan);

        // The work planner does not detect raw (non-archive) media; scan for
        // those so raw-media releases still get processed.
        $rawMedia = $this->nzbParser->detectRawMediaFiles($context->nzbContents, $this->config);
        $context->nzbHasRawMediaFile = $rawMedia['hasRawMediaFile'];
        $context->rawMediaFileEntries = $rawMedia['rawMediaFileEntries'];
        $this->refreshSeasonPackState($context, $context->nzbContents);

        return $workPlan->bookFlood;
    }

    private function useWorkPlan(ReleaseProcessingContext $context, AdditionalWorkPlan $workPlan): void
    {
        $context->workPlan = $workPlan;
        $context->nzbHasCompressedFile = $workPlan->hasCompressedFile();
        $context->sampleMessageIDs = $workPlan->sampleMessageIds;
        $context->jpgMessageIDs = $workPlan->jpgMessageIds;
        $context->mediaInfoMessageIDs = $workPlan->mediaInfoMessageId;
        $context->audioInfoMessageIDs = $workPlan->audioInfoMessageId;
        $context->audioInfoExtension = $workPlan->audioInfoExtension;
    }

    /**
     * Plan again under the real names the PAR2 index gave obfuscated files,
     * filling in the samples, images and archives the posted names hid.
     */
    private function applyMediaSourcePlan(ReleaseProcessingContext $context): void
    {
        if ($context->workPlan === null) {
            return;
        }

        try {
            $plan = $this->mediaSourceResolver->resolve($context);
        } catch (\Throwable) {
            Log::warning('PAR2 media source planning failed', ['release_id' => $context->release->id]);
            $plan = null;
        }
        if ($plan === null) {
            return;
        }

        $context->mediaPlan = $plan;
        $this->output->echoPar2Mapped(count($plan->mappedFiles));

        $renamed = $this->workPlanner->mappedNames($context->nzbContents, $plan);
        $this->useWorkPlan(
            $context,
            $context->workPlan->withMappedNames($this->workPlanner->plan($renamed, $context->releaseGroupName)),
        );
        $this->refreshSeasonPackState($context, $renamed);
    }

    /**
     * Mark the release as a season pack when its name or its NZB file names say so.
     *
     * @param  array<int|string, mixed>  $nzbContents
     */
    private function refreshSeasonPackState(ReleaseProcessingContext $context, array $nzbContents): void
    {
        if ($context->seasonPack) {
            return;
        }

        if (SeasonPackDetector::isSeasonPack((string) $context->release->searchname)) {
            $context->seasonPack = true;

            return;
        }

        $names = [];
        foreach ($nzbContents as $file) {
            $title = \is_array($file) ? (string) ($file['title'] ?? '') : '';
            $names[] = preg_match('/"([^"\r\n]+)"/', $title, $quoted) === 1 ? $quoted[1] : $title;
        }
        $context->seasonPack = SeasonPackDetector::isMultiEpisodeSet($names);
    }

    /**
     * Record what an archive listed and whether that makes the release a season pack.
     *
     * @param  array<int, array<string, mixed>>  $files
     */
    private function noteArchiveListing(ReleaseProcessingContext $context, array $files): void
    {
        $context->rememberArchiveFileNames($files);
        if ($context->seasonPack) {
            return;
        }

        if (SeasonPackDetector::isMultiEpisodeSet($context->archiveFileNames)) {
            $context->seasonPack = true;
            $context->seasonPackProbable = false;

            return;
        }

        if (! $context->seasonPackProbable && ($context->workPlan?->archiveSetCount() ?? 0) >= 2) {
            foreach ($context->archiveFileNames as $name) {
                if (SeasonPackDetector::isEpisodeName(basename(str_replace('\\', '/', $name)))) {
                    $context->seasonPackProbable = true;

                    return;
                }
            }
        }
    }

    /**
     * Name the release once every archive set of a (possible) season pack was read.
     *
     * A confirmed pack is named after its season. When no second episode showed up,
     * the per-file checks deferred during the archive walk run as they would have
     * on the first listing.
     */
    private function runDeferredArchiveNameChecks(ReleaseProcessingContext $context): void
    {
        if ($context->releaseHasPassword
            || $context->archivesAreCompanions
            || ! $context->defersArchiveNameChecks()
            || $context->firstArchiveListing === null
        ) {
            return;
        }

        $listing = $context->firstArchiveListing;
        if (! $context->seasonPack) {
            $context->seasonPackProbable = false;
            $this->releaseManager->matchFileNamesToPreDb($listing['files'], $context);
        }

        $this->releaseRenamingService?->fileNameChecks($listing['files'], $context, $listing['dataSummary']);

        if (! $context->seasonPack && $context->reverseArchiveSummary !== null) {
            $this->releaseManager->processReleaseNameFromRar($context->reverseArchiveSummary, $context);
        }
    }

    /**
     * Raw videos are the payload when they outweigh every other non-PAR2 file, so archives
     * next to them (subtitles, extras) are companions rather than the release itself.
     */
    private function archivesAreCompanions(ReleaseProcessingContext $context): bool
    {
        $videoBytes = 0;
        $rawTitles = [];
        foreach ($context->rawMediaFileEntries as $entry) {
            $rawTitles[$entry['title']] = true;
            if ($this->isVideoExtension($entry['extension'])) {
                $videoBytes += (int) $entry['size'];
            }
        }
        if ($videoBytes === 0) {
            return false;
        }

        $otherBytes = 0;
        foreach ($context->nzbContents as $file) {
            $title = (string) ($file['title'] ?? '');
            if (isset($rawTitles[$title]) || stripos($title, 'sample') !== false || preg_match('/\.(?:par2|vol\d+[+-]\d+)/i', $title) === 1) {
                continue;
            }
            $otherBytes += (int) ($file['size'] ?? 0);
        }

        return $videoBytes > $otherBytes;
    }

    private function initializeContext(ReleaseProcessingContext $context): void
    {
        $context->initializeFromConfig(
            $this->config->processVideo,
            $this->config->processMediaInfo,
            $this->config->processAudioInfo,
            $this->config->processAudioSample,
            $this->config->processJPGSample,
            $this->config->processThumbnails
        );

        $context->passwordStatus = ReleaseBrowseService::PASSWD_NONE;
        $context->releaseHasPassword = false;
        try {
            $groupId = (int) $context->release->groups_id;
            if (! array_key_exists($groupId, $this->groupNameCache)) {
                $this->groupNameCache[$groupId] = UsenetGroup::getNameByID($groupId);
            }
            $context->releaseGroupName = $this->groupNameCache[$groupId];
        } catch (\Throwable) {
            $context->releaseGroupName = '';
        }
        $context->releaseHasNoNFO = (int) $context->release->nfostatus !== 1;
        $context->resetMessageIDs();
        $context->resetCounters();
    }

    /**
     * @phpstan-impure
     */
    private function processingTimeoutResult(
        ReleaseProcessingContext $context,
        ProcessingMetrics $metrics,
    ): ?ReleaseProcessingResult {
        if (! $context->isTimedOut($this->config->releaseProcessingTimeout)) {
            return null;
        }

        $deleted = $metrics->measure(
            ProcessingStage::TimeoutHandling,
            fn (): bool => $this->releaseManager->handleReleaseTimeout(
                $context->release,
                $this->config->maxPpTimeoutCount,
            ),
        );

        if ($deleted) {
            $this->output->echoReleaseTimeoutDeleted(
                $context->release->id,
                (int) ($context->release->pp_timeout_count ?? 0) + 1
            );
        } else {
            $this->output->echoReleaseTimeout($context->release->id, $context->getElapsedSeconds());
        }

        if ($context->tmpPath !== '') {
            $this->tempWorkspace->clearDirectory($context->tmpPath, false);
        }

        return $this->result(
            $context,
            $deleted ? ProcessingOutcome::DeletedAfterTimeout : ProcessingOutcome::TimedOut,
            reason: $deleted
                ? 'The release was deleted after reaching the post-processing timeout limit.'
                : 'The release exceeded the post-processing timeout.',
        );
    }

    private function createdArtifacts(ReleaseProcessingContext $context, bool $releaseNeededNfo): bool
    {
        return $context->releaseFilesChanged
            || $context->foundPAR2Info
            || ($releaseNeededNfo && ! $context->releaseHasNoNFO)
            || ($this->config->processVideo && $context->foundVideo)
            || ($this->config->processThumbnails && $context->foundSample)
            || ($this->config->processJPGSample && $context->foundJPGSample)
            || ($this->config->processMediaInfo && $context->foundMediaInfo)
            || ($this->config->processAudioInfo && $context->foundAudioInfo)
            || ($this->config->processAudioSample && $context->foundAudioSample);
    }

    private function result(
        ReleaseProcessingContext $context,
        ProcessingOutcome $outcome,
        bool $artifactsCreated = false,
        string $reason = '',
    ): ReleaseProcessingResult {
        return new ReleaseProcessingResult(
            releaseId: (int) $context->release->id,
            guid: (string) $context->release->guid,
            outcome: $outcome,
            artifactsCreated: $artifactsCreated,
            releaseFilesAdded: $context->addedFileInfo,
            reason: $reason,
            duplicateMessageIdCount: $context->duplicateMessageIdCount(),
            unsupportedReasons: $context->unsupportedReasons(),
        );
    }

    private function needsPreview(ReleaseProcessingContext $context): bool
    {
        return ! $context->foundSample && ! ($this->config->processJPGSample && $context->foundJPGSample);
    }

    private function processMessageIdDownloads(ReleaseProcessingContext $context): void
    {
        if (! $context->foundJPGSample && $context->jpgMessageIDs !== []) {
            $this->processImageDownloads($context);
        }

        if (($this->needsPreview($context) || ! $context->foundVideo) && $context->sampleMessageIDs !== []) {
            $result = $this->downloadService->download(
                DownloadKind::Sample,
                $context->sampleMessageIDs,
                $context->releaseGroupName,
                $context->release->id
            );

            if ($result['success'] && is_string($result['data']) && $this->downloadService->meetsMinimumSize($result['data'])) {
                $this->output->echoSampleDownload();
                $fileLocation = $context->tmpPath.'sample_'.random_int(0, 99999).'.avi';
                File::put($fileLocation, $result['data']);

                if ($this->needsPreview($context) && $this->mediaService->getSample($fileLocation, $context->tmpPath, $context->release->guid)) {
                    $context->markFound('sample');
                    $this->output->echoSampleCreated();
                }
                if (! $context->foundVideo && $this->mediaService->getVideo($fileLocation, $context->tmpPath, $context->release->guid)) {
                    $context->markFound('video');
                    $this->output->echoVideoCreated();
                }

                // The media-info article is the sample's first one; it is already here.
                if ($context->mediaInfoMessageIDs !== '' && $context->mediaInfoMessageIDs === ($context->sampleMessageIDs[0] ?? null)) {
                    if (! $context->foundMediaInfo && $this->mediaService->getMediaInfo($fileLocation, $context->release->id)) {
                        $context->markFound('mediaInfo');
                        $this->output->echoMediaInfoAdded();
                    }
                    $context->mediaInfoMessageIDs = '';
                }
            } elseif (! $result['success']) {
                $this->output->echoSampleFailure();
            }
        }

        if ((! $context->foundMediaInfo || $this->needsPreview($context) || ! $context->foundVideo)
            && ! empty($context->mediaInfoMessageIDs)
        ) {
            $result = $this->downloadService->download(
                DownloadKind::MediaInfo,
                $context->mediaInfoMessageIDs,
                $context->releaseGroupName,
                $context->release->id
            );

            if ($result['success'] && is_string($result['data']) && $this->downloadService->meetsMinimumSize($result['data'])) {
                $this->output->echoMediaInfoDownload();
                $fileLocation = $context->tmpPath.'media.avi';
                File::put($fileLocation, $result['data']);

                if (! $context->foundMediaInfo && $this->mediaService->getMediaInfo($fileLocation, $context->release->id)) {
                    $context->markFound('mediaInfo');
                    $this->output->echoMediaInfoAdded();
                }
                if ($this->needsPreview($context) && $this->mediaService->getSample($fileLocation, $context->tmpPath, $context->release->guid)) {
                    $context->markFound('sample');
                    $this->output->echoSampleCreated();
                }
                if (! $context->foundVideo && $this->mediaService->getVideo($fileLocation, $context->tmpPath, $context->release->guid)) {
                    $context->markFound('video');
                    $this->output->echoVideoCreated();
                }
            } elseif (! $result['success']) {
                $this->output->echoMediaInfoFailure();
            }
        }

        if ((! $context->foundAudioInfo || ! $context->foundAudioSample)
            && ! empty($context->audioInfoMessageIDs)
        ) {
            $result = $this->downloadService->download(
                DownloadKind::Audio,
                $context->audioInfoMessageIDs,
                $context->releaseGroupName,
                $context->release->id
            );

            if ($result['success'] && is_string($result['data'])) {
                $this->output->echoAudioDownload();
                $fileLocation = $context->tmpPath.'audio.'.$context->audioInfoExtension;
                File::put($fileLocation, $result['data']);

                $audioResult = $this->mediaService->getAudioInfo(
                    $fileLocation,
                    $context->audioInfoExtension,
                    $context,
                    $context->tmpPath
                );

                if ($audioResult['audioInfo']) {
                    $this->output->echoAudioInfoAdded();
                }
                if ($audioResult['audioSample']) {
                    $this->output->echoAudioSampleCreated();
                }
            } elseif (! $result['success']) {
                $this->output->echoAudioFailure();
            }
        }
    }

    /**
     * Download the release's best posted images whole, one at a time, until one is usable.
     */
    private function processImageDownloads(ReleaseProcessingContext $context): void
    {
        $candidates = $context->workPlan->imageCandidates ?? [];
        $messageIdLists = $candidates !== []
            ? array_map(static fn ($candidate): array => $candidate->messageIds, $candidates)
            : [$context->jpgMessageIDs];

        foreach ($messageIdLists as $messageIds) {
            if ($context->foundJPGSample || $context->groupUnavailable) {
                return;
            }

            $result = $this->downloadService->download(
                DownloadKind::Jpg,
                $messageIds,
                $context->releaseGroupName,
                $context->release->id
            );
            if ($result['groupUnavailable']) {
                $context->groupUnavailable = true;
            }
            if (! $result['success'] || ! is_string($result['data'])) {
                $this->output->echoJpgFailure();

                continue;
            }

            $this->output->echoJpgDownload();
            $fileLocation = $context->tmpPath.'samplepicture.img';
            File::put($fileLocation, $result['data']);

            if ($this->mediaService->isUsableImage($fileLocation)
                && $this->mediaService->getJPGSample($fileLocation, $context->release->guid)
            ) {
                $context->markFound('jpgSample');
                $this->output->echoJpgSaved();
            }

            File::delete($fileLocation);
        }
    }

    /**
     * @param  list<string>  $triedCompressedMids
     */
    private function processNzbCompressedFiles(
        ReleaseProcessingContext $context,
        bool $reverse,
        array &$triedCompressedMids
    ): void {
        if ($context->groupUnavailable) {
            return;
        }

        $archiveCandidates = match (true) {
            $context->workPlan === null => [],
            $reverse => $context->workPlan->orderedArchiveCandidates(true),
            default => $context->workPlan->prioritizedArchiveCandidates(),
        };
        if (! $reverse) {
            $triedCompressedMids = [];
        }

        $failed = $downloaded = 0;
        /** @var array<string, true> $listedSets */
        $listedSets = [];
        /** @var array<string, int> $setFailures */
        $setFailures = [];
        $setKey = '';

        foreach ($archiveCandidates as $archiveCandidate) {
            if ($context->releaseHasPassword) {
                break;
            }

            // A season pack packed per episode is read set by set: the first volume of each set
            // lists its episode, and a set that fails to download only skips that set.
            $walking = ! $reverse && $context->workPlan !== null && $context->defersArchiveNameChecks();
            if (! $walking) {
                if ($downloaded >= $this->config->maximumRarSegments
                    || $failed >= $this->config->maximumRarPasswordChecks
                ) {
                    break;
                }
            } else {
                $setKey = $context->workPlan->setKeyOf($archiveCandidate);
                if (count($listedSets) >= $this->config->seasonPackArchiveSets
                    || $downloaded >= max($this->config->maximumRarSegments, $this->config->seasonPackArchiveSets)
                    || $failed >= $this->config->seasonPackArchiveSets * $this->config->maximumRarPasswordChecks
                    || $context->isTimedOut($this->config->releaseProcessingTimeout)
                ) {
                    break;
                }
                if (isset($listedSets[$setKey]) || ($setFailures[$setKey] ?? 0) >= $this->config->maximumRarPasswordChecks) {
                    continue;
                }
            }

            if ($reverse && array_intersect($archiveCandidate->messageIds, $triedCompressedMids) !== []) {
                continue;
            }

            // Further volumes of a file already found to be plain media hold no file list.
            if (isset($context->mediaVolumeSets[$archiveCandidate->volumeSet()])) {
                continue;
            }

            if (! $reverse) {
                $triedCompressedMids = [...$triedCompressedMids, ...$archiveCandidate->messageIds];
            }

            $result = $this->downloadService->download(
                DownloadKind::Compressed,
                $archiveCandidate->messageIds,
                $context->releaseGroupName,
                $context->release->id,
                $archiveCandidate->title,
            );

            if ($result['groupUnavailable']) {
                $context->groupUnavailable = true;
                $this->output->echoGroupUnavailable();
                break;
            }

            if ($result['success'] && is_string($result['data'])) {
                $this->output->echoCompressedDownload();
                $downloaded++;

                $filesBefore = $context->totalFileInfo;
                $processed = $this->processArchiveData(
                    $context,
                    $result['data'],
                    $archiveCandidate->tailMessageIds,
                    $reverse,
                    $archiveCandidate->title,
                    $archiveCandidate,
                );

                // The listing may have just shown this is a season pack: keep reading the other sets
                if (! $reverse && $context->workPlan !== null && $context->defersArchiveNameChecks()) {
                    if ($context->totalFileInfo > $filesBefore) {
                        $listedSets[$context->workPlan->setKeyOf($archiveCandidate)] = true;
                    }

                    continue;
                }
                // Plain media says nothing about the release's other archives; keep checking them.
                if ($processed && ! isset($context->mediaVolumeSets[$archiveCandidate->volumeSet()])) {
                    break;
                }
            } else {
                $failed++;
                if ($walking) {
                    $setFailures[$setKey] = ($setFailures[$setKey] ?? 0) + 1;
                }
                $this->output->echoCompressedFailure($failed);
            }
        }
    }

    /**
     * @param  list<string>  $tailMessageIds
     */
    private function processArchiveData(
        ReleaseProcessingContext $context,
        string $data,
        array $tailMessageIds,
        bool $reverse,
        string $archiveTitle,
        ?ArchiveCandidate $source = null,
    ): bool {
        // Without a tail, a 7z whose end header is already in $data is still listed by 7-Zip.
        $tail = $this->downloadSevenZipTail($context, $data, $tailMessageIds);
        $listing = str_starts_with($data, SzipInfo::MARKER_SIGNATURE)
            ? $this->archiveService->listEncodedSevenZip($data, $tail, $context, $context->tmpPath)
            : null;
        if ($listing !== null) {
            return $this->handleArchiveResult($listing, $data, $context, $reverse, $archiveTitle, $source);
        }

        return $this->processCompressedData(
            $tail === null ? $data : ($this->archiveService->withSevenZipEndHeader($data, $tail) ?? $data),
            $context,
            $reverse,
            $archiveTitle,
            $source,
        );
    }

    /**
     * @param  list<string>  $tailMessageIds
     */
    private function downloadSevenZipTail(ReleaseProcessingContext $context, string $data, array $tailMessageIds): ?string
    {
        if ($tailMessageIds === [] || ! $this->archiveService->needsSevenZipEndHeader($data)) {
            return null;
        }

        $result = $this->downloadService->download(
            DownloadKind::Compressed,
            $tailMessageIds,
            $context->releaseGroupName,
            $context->release->id,
        );
        if ($result['groupUnavailable']) {
            $context->groupUnavailable = true;
        }

        return $result['success'] && is_string($result['data']) ? $result['data'] : null;
    }

    private function processCompressedData(
        string $compressedData,
        ReleaseProcessingContext $context,
        bool $reverse,
        string $archiveTitle = '',
        ?ArchiveCandidate $source = null,
    ): bool {
        return $this->handleArchiveResult(
            $this->archiveService->processCompressedData($compressedData, $context, $context->tmpPath),
            $compressedData,
            $context,
            $reverse,
            $archiveTitle,
            $source,
        );
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function handleArchiveResult(
        array $result,
        string $compressedData,
        ReleaseProcessingContext $context,
        bool $reverse,
        string $archiveTitle,
        ?ArchiveCandidate $source,
    ): bool {
        if ($result['hasPassword']) {
            $context->releaseHasPassword = true;
            $context->passwordStatus = $result['passwordStatus'];

            return true;
        }

        if (isset($result['standaloneVideoType'])) {
            if ($source !== null) {
                $context->mediaVolumeSets[$source->volumeSet()] = true;
            }
            $this->output->echoInlineVideo();
            $fileLocation = $context->tmpPath.'inline_video_'.uniqid('', true).'.'.$result['standaloneVideoType'];
            File::put($fileLocation, $result['standaloneVideoData']);

            if (! $context->foundMediaInfo && $this->mediaService->getMediaInfo($fileLocation, $context->release->id)) {
                $context->markFound('mediaInfo');
                $this->output->echoMediaInfoAdded();
            }
            if ($this->needsPreview($context) && $this->mediaService->getSample($fileLocation, $context->tmpPath, $context->release->guid)) {
                $context->markFound('sample');
                $this->output->echoSampleCreated();
            }
            if (! $context->foundVideo && $this->mediaService->getVideo($fileLocation, $context->tmpPath, $context->release->guid)) {
                $context->markFound('video');
                $this->output->echoVideoCreated();
            }

            return $context->foundMediaInfo || $context->foundSample || $context->foundVideo;
        }

        if (! $result['success']) {
            return false;
        }

        if (! empty($result['archiveMarker'])) {
            $this->output->echoArchiveMarker($result['archiveMarker']);
        }

        $files = is_array($result['files'] ?? null) ? $result['files'] : [];
        $this->noteArchiveListing($context, $files);
        if (! $reverse && $files !== [] && $context->defersArchiveNameChecks()) {
            $context->firstArchiveListing ??= ['files' => $files, 'dataSummary' => $result['dataSummary'] ?? []];
        }

        if ($reverse && ! empty($result['dataSummary'])) {
            if ($context->defersArchiveNameChecks()) {
                $context->reverseArchiveSummary ??= $result['dataSummary'];
            } else {
                $this->releaseManager->processReleaseNameFromRar($result['dataSummary'], $context);
            }
        }

        foreach ($result['files'] as $file) {
            if ($context->releaseHasPassword) {
                break;
            }

            if ($this->releaseManager->addFileInfo($file, $context, $this->config->supportFileRegex)) {
                $this->output->echoFileInfoAdded();
            }
        }

        if ($this->releaseRenamingService !== null && $files !== [] && ! $reverse
            && ! $context->archivesAreCompanions && ! $context->defersArchiveNameChecks()
        ) {
            $this->releaseRenamingService->fileNameChecks(
                $files,
                $context,
                $result['dataSummary'] ?? []
            );
        }

        if (! empty($result['listingOnly'])) {
            return $context->totalFileInfo > 0;
        }

        if (! $context->releaseHasPassword && is_array($result['files'])) {
            $this->archivedMediaSlicer->register($context, $compressedData, $result['files'], $source);
        }

        if ($context->releaseHasNoNFO
            && is_array($result['files'])
            && $this->containsNfoCandidate($result['files'])
        ) {
            $context->rememberDownloadedArchive($archiveTitle, $compressedData, $result['files']);
        }

        if (! $context->foundJPGSample && $this->config->processJPGSample) {
            $this->archiveFallback->processJpgFromArchiveFileList($compressedData, $result['files'], $context);
        }

        return $context->totalFileInfo > 0;
    }

    /**
     * @param  array<int, array<string, mixed>>  $files
     */
    private function containsNfoCandidate(array $files): bool
    {
        foreach ($files as $file) {
            if ($this->archiveService->isNfoFile((string) ($file['name'] ?? ''))) {
                return true;
            }
        }

        return false;
    }

    private function processExtractedFiles(ReleaseProcessingContext $context): void
    {
        $nestedLevels = 0;

        while ($nestedLevels < $this->config->maxNestedLevels) {
            if ($context->compressedFilesChecked >= AdditionalProcessingOrchestrator::MAX_COMPRESSED_FILES_TO_CHECK) {
                break;
            }

            $foundCompressed = false;
            $pattern = '/.*\.([rz]\d{2,}|rar|zipx?|0{0,2}1)($|[^a-z0-9])/i';

            try {
                $files = $this->tempWorkspace->listFiles($context->tmpPath, $pattern);
            } catch (\Throwable) {
                break;
            }

            foreach ($files as $file) {
                $filePath = is_array($file) ? $file[0] : $file->getPathname();
                if (! File::isFile($filePath)) {
                    continue;
                }

                $rarData = @File::get($filePath);
                if (! empty($rarData)) {
                    $this->processCompressedData($rarData, $context, false, basename($filePath));
                    $foundCompressed = true;
                }
                File::delete($filePath);
            }

            if (! $foundCompressed) {
                break;
            }
            $nestedLevels++;
        }

        try {
            $files = $this->tempWorkspace->listFiles($context->tmpPath);
        } catch (\Throwable) {
            return;
        }

        $images = [];
        foreach ($files as $file) {
            $filePath = is_object($file) ? $file->getPathname() : $file;

            if (preg_match('/[\/\\\\]\.{1,2}$/', $filePath) === 1 || ! File::isFile($filePath)) {
                continue;
            }

            if (! $context->foundPAR2Info && preg_match('/\.par2$/i', $filePath) === 1) {
                $this->releaseManager->processPar2File(
                    $filePath,
                    $context,
                    $this->archiveService->getPar2Info()
                );

                continue;
            }

            if ($context->releaseHasNoNFO) {
                if (preg_match('/(\.(nfo|inf|ofn|diz)|info\.txt)$/i', $filePath) === 1) {
                    if ($this->releaseManager->processNfoFile($filePath, $context, $this->downloadService->getNNTP())) {
                        $this->output->echoNfoFound();
                    }

                    continue;
                }

                if ($this->releaseManager->isNfoFilename($filePath)) {
                    if ($this->releaseManager->processNfoFile($filePath, $context, $this->downloadService->getNNTP())) {
                        $this->output->echoNfoFound();
                    }

                    continue;
                }
            }

            if ((! $context->foundAudioInfo || ! $context->foundAudioSample)
                && preg_match('/(.*)'.$this->config->audioFileRegex.'$/i', $filePath, $fileType) === 1
            ) {
                $audioPath = $context->tmpPath.'audiofile.'.$fileType[2];
                File::move($filePath, $audioPath);
                $audioResult = $this->mediaService->getAudioInfo(
                    $audioPath,
                    $fileType[2],
                    $context,
                    $context->tmpPath
                );
                if ($audioResult['audioInfo']) {
                    $this->output->echoAudioInfoAdded();
                }
                if ($audioResult['audioSample']) {
                    $this->output->echoAudioSampleCreated();
                }
                File::delete($audioPath);

                continue;
            }

            if (! $context->foundJPGSample && preg_match('/\.(jpe?g|png|webp)$/i', $filePath) === 1) {
                $images[] = $filePath;

                continue;
            }

            if (($this->needsPreview($context) || ! $context->foundVideo || ! $context->foundMediaInfo)
                && preg_match('/(.*)'.$this->config->videoFileRegex.'$/i', $filePath) === 1
            ) {
                $this->mediaService->processVideoFile($filePath, $context, $context->tmpPath);

                continue;
            }

            $output = fileInfo($filePath);
            if ($output === '' || $output === null) {
                continue;
            }

            if (! $context->foundJPGSample && preg_match('/^JPE?G|^PNG|^WebP/i', $output) === 1) {
                $images[] = $filePath;
            } elseif ((! $context->foundMediaInfo || $this->needsPreview($context) || ! $context->foundVideo)
                && preg_match('/Matroska data|MPEG v4|MPEG sequence, v2|\WAVI\W/i', $output) === 1
            ) {
                $this->mediaService->processVideoFile($filePath, $context, $context->tmpPath);
            } elseif ((! $context->foundAudioSample || ! $context->foundAudioInfo)
                && preg_match('/^FLAC|layer III|Vorbis audio/i', $output, $audioType) === 1
            ) {
                $extension = match ($audioType[0]) {
                    'FLAC' => 'FLAC',
                    'layer III' => 'MP3',
                    'Vorbis audio' => 'OGG',
                    default => 'audio',
                };
                $audioPath = $context->tmpPath.'audiofile.'.$extension;
                File::move($filePath, $audioPath);
                $audioResult = $this->mediaService->getAudioInfo($audioPath, $extension, $context, $context->tmpPath);
                if ($audioResult['audioInfo']) {
                    $this->output->echoAudioInfoAdded();
                }
                if ($audioResult['audioSample']) {
                    $this->output->echoAudioSampleCreated();
                }
                File::delete($audioPath);
            } elseif (! $context->foundPAR2Info && stripos($output, 'Parity') === 0) {
                $this->releaseManager->processPar2File(
                    $filePath,
                    $context,
                    $this->archiveService->getPar2Info()
                );
            }
        }

        $this->useBestExtractedImage($context, $images);
    }

    /**
     * Save the best usable image among those unpacked from the release's archives.
     *
     * @param  list<string>  $images
     */
    private function useBestExtractedImage(ReleaseProcessingContext $context, array $images): void
    {
        $ranked = ImageCandidateRanker::sort(
            $images,
            static fn (string $path): string => $path,
            static fn (string $path): int => (int) @filesize($path),
        );

        foreach ($ranked as $path) {
            if (! $context->foundJPGSample
                && $this->mediaService->isUsableImage($path)
                && $this->mediaService->getJPGSample($path, $context->release->guid)
            ) {
                $context->markFound('jpgSample');
                $this->output->echoJpgSaved();
            }
            File::delete($path);
        }
    }

    private function processNzbRawMediaFiles(ReleaseProcessingContext $context): void
    {
        if ($context->groupUnavailable || $context->rawMediaFileEntries === []) {
            return;
        }

        if ($this->releaseRenamingService !== null && (int) ($context->release->isrenamed ?? 0) === 0) {
            try {
                $renamed = $this->releaseRenamingService->rawFileNameChecks(
                    $context,
                    fn (string $subject, string $ext): string => $this->extractFilenameFromSubject($subject, $ext)
                );

                if ($renamed) {
                    $this->output->echoRawFileRenamed();
                }
            } catch (\Throwable $e) {
                if ($this->config->debugMode) {
                    Log::error('Raw file rename failed: '.$e->getMessage());
                }
            }
        }

        $processed = 0;
        $mediaAttempts = 0;
        // A season pack lists every episode; media downloads stay bounded either way
        $listLimit = $context->seasonPack
            ? max(AdditionalProcessingOrchestrator::MAX_COMPRESSED_FILES_TO_CHECK, $this->config->seasonPackMaxReleaseFiles)
            : AdditionalProcessingOrchestrator::MAX_COMPRESSED_FILES_TO_CHECK;

        foreach ($context->rawMediaFileEntries as $rawFile) {
            if ($context->groupUnavailable) {
                break;
            }
            if ($processed >= $listLimit) {
                break;
            }

            $title = $rawFile['title'];
            $segments = $rawFile['segments'];
            $fileSize = $rawFile['size'];
            $extension = $rawFile['extension'];

            if ($segments === []) {
                continue;
            }

            $cleanName = $this->extractFilenameFromSubject($title, $extension);
            $fileEntry = [
                'name' => $cleanName,
                'size' => $fileSize,
                'date' => now(),
                'pass' => false,
                'crc32' => '',
            ];

            if ($this->releaseManager->addRawFileInfo($fileEntry, $context)) {
                $this->output->echoRawFileInfoAdded();
            }

            $needsVideoProcessing = ! $context->foundMediaInfo || $this->needsPreview($context) || ! $context->foundVideo;
            if ($needsVideoProcessing && $this->isVideoExtension($extension)
                && $mediaAttempts < AdditionalProcessingOrchestrator::MAX_COMPRESSED_FILES_TO_CHECK
            ) {
                $mediaAttempts++;
                $messageIDs = array_slice($segments, 0, min($this->config->maximumRarSegments, count($segments)));
                $result = $this->downloadService->downloadByMessageIDs(
                    $messageIDs,
                    $context->releaseGroupName,
                    $context->release->id
                );

                if ($result['groupUnavailable']) {
                    $context->groupUnavailable = true;
                    $this->output->echoGroupUnavailable();
                    break;
                }

                if ($result['success'] && is_string($result['data']) && $this->downloadService->meetsMinimumSize($result['data'])) {
                    $this->output->echoRawMediaDownload();
                    $fileLocation = $context->tmpPath.'rawmedia_'.uniqid('', true).'.'.$extension;
                    File::put($fileLocation, $result['data']);

                    if (! $context->foundMediaInfo && $this->mediaService->getMediaInfo($fileLocation, $context->release->id)) {
                        $context->markFound('mediaInfo');
                        $this->output->echoMediaInfoAdded();
                    }
                    if ($this->needsPreview($context) && $this->mediaService->getSample($fileLocation, $context->tmpPath, $context->release->guid)) {
                        $context->markFound('sample');
                        $this->output->echoSampleCreated();
                    }
                    if (! $context->foundVideo && $this->mediaService->getVideo($fileLocation, $context->tmpPath, $context->release->guid)) {
                        $context->markFound('video');
                        $this->output->echoVideoCreated();
                    }

                    File::delete($fileLocation);
                } else {
                    $this->output->echoRawMediaFailure();
                }
            }

            $needsAudioProcessing = ! $context->foundAudioInfo || ! $context->foundAudioSample;
            if ($needsAudioProcessing && $this->isAudioExtension($extension)
                && $mediaAttempts < AdditionalProcessingOrchestrator::MAX_COMPRESSED_FILES_TO_CHECK
            ) {
                $mediaAttempts++;
                $messageIDs = array_slice($segments, 0, min($this->config->maximumRarSegments, count($segments)));
                $result = $this->downloadService->downloadByMessageIDs(
                    $messageIDs,
                    $context->releaseGroupName,
                    $context->release->id
                );

                if ($result['groupUnavailable']) {
                    $context->groupUnavailable = true;
                    $this->output->echoGroupUnavailable();
                    break;
                }

                if ($result['success'] && is_string($result['data']) && $this->downloadService->meetsMinimumSize($result['data'])) {
                    $this->output->echoRawMediaDownload();
                    $fileLocation = $context->tmpPath.'rawaudio_'.uniqid('', true).'.'.$extension;
                    File::put($fileLocation, $result['data']);

                    $audioResult = $this->mediaService->getAudioInfo(
                        $fileLocation,
                        $extension,
                        $context,
                        $context->tmpPath
                    );

                    if ($audioResult['audioInfo']) {
                        $this->output->echoAudioInfoAdded();
                    }
                    if ($audioResult['audioSample']) {
                        $this->output->echoAudioSampleCreated();
                    }

                    File::delete($fileLocation);
                } else {
                    $this->output->echoRawMediaFailure();
                }
            }

            $processed++;
        }

    }

    private function extractFilenameFromSubject(string $subject, string $extension): string
    {
        $quotedPattern = '/"([^"]+\.'.preg_quote($extension, '/').')"/i';
        if (preg_match($quotedPattern, $subject, $match) === 1) {
            return $match[1];
        }

        $barePattern = '/\b([\w.\-\[\](){}+]+\.'.preg_quote($extension, '/').')\b/i';
        if (preg_match($barePattern, $subject, $match) === 1) {
            return $match[1];
        }

        $clean = preg_replace('/\s*\(\d+\/\d+\)\s*$/', '', $subject) ?? $subject;
        $clean = preg_replace('/\s*yEnc\s*$/i', '', $clean) ?? $clean;
        $clean = trim($clean, " \t\n\r\0\x0B\"");

        return $clean !== '' ? $clean : 'unknown.'.$extension;
    }

    private function isVideoExtension(string $extension): bool
    {
        return in_array(strtolower($extension), [
            'avi', 'f4v', 'ifo', 'm1v', 'm2v', 'm4v', 'mkv', 'mov', 'mp4',
            'mpeg', 'mpg', 'mpgv', 'mpv', 'ogv', 'qt', 'rm', 'rmvb', 'ts', 'vob', 'wmv',
        ], true);
    }

    private function isAudioExtension(string $extension): bool
    {
        return in_array(strtolower($extension), [
            'aac', 'aiff', 'ape', 'ac3', 'asf', 'dts', 'flac', 'mka', 'mks',
            'mp2', 'mp3', 'ra', 'ogg', 'ogm', 'w64', 'wav', 'wma',
        ], true);
    }
}
