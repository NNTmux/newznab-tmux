<?php

declare(strict_types=1);

namespace App\Services\AdditionalProcessing;

use App\Facades\Search;
use App\Models\Category;
use App\Models\Predb;
use App\Models\Release;
use App\Models\ReleaseFile;
use App\Services\AdditionalProcessing\Config\ProcessingConfiguration;
use App\Services\AdditionalProcessing\State\PersistenceMetricsCollector;
use App\Services\AdditionalProcessing\State\ReleaseProcessingContext;
use App\Services\Categorization\CategorizationPipeline;
use App\Services\Categorization\MiscReview;
use App\Services\Categorization\ReleaseContent;
use App\Services\Categorization\ReleaseContext;
use App\Services\Categorization\SecondaryCategories;
use App\Services\Configuration\ConfigurationProvider;
use App\Services\NameFixing\Data\ReleaseIdentity;
use App\Services\NameFixing\FileNameCleaner;
use App\Services\NameFixing\NameFixingService;
use App\Services\NameFixing\Patterns\GamePatterns;
use App\Services\NameFixing\PcGameReview;
use App\Services\NameFixing\ReleaseUpdateService;
use App\Services\NfoService;
use App\Services\NNTP\NNTPService;
use App\Services\Nzb\NzbService;
use App\Services\ReleaseImageService;
use App\Services\Releases\ReleaseBrowseService;
use dariusiii\rarinfo\Par2Info;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * Service for managing release-related database operations.
 * Handles file info, release updates, deletions, and search index updates.
 */
class ReleaseFileManager
{
    private const int DEFAULT_RELEASE_FILE_LIMIT = 11;

    private readonly ReleaseUpdateService $releaseUpdateService;

    private readonly FileNameCleaner $fileNameCleaner;

    private readonly ReleaseSearchSyncCoordinator $searchSyncCoordinator;

    public function __construct(
        private readonly ProcessingConfiguration $config,
        private readonly ReleaseImageService $releaseImage,
        private readonly NfoService $nfo,
        private readonly NzbService $nzb,
        private readonly NameFixingService $nameFixingService,
        ?ReleaseUpdateService $releaseUpdateService = null,
        ?FileNameCleaner $fileNameCleaner = null,
        ?ReleaseSearchSyncCoordinator $searchSyncCoordinator = null,
    ) {
        $this->searchSyncCoordinator = $searchSyncCoordinator
            ?? new ReleaseSearchSyncCoordinator(
                new PersistenceMetricsCollector,
            );
        $this->releaseUpdateService = $releaseUpdateService
            ?? new ReleaseUpdateService(searchSyncCoordinator: $this->searchSyncCoordinator);
        $this->fileNameCleaner = $fileNameCleaner ?? new FileNameCleaner;
    }

    /**
     * Add file information to the database.
     *
     * @param  array<string, mixed>  $file
     *
     * @throws \Exception
     */
    public function addFileInfo(
        array $file,
        ReleaseProcessingContext $context,
        string $supportFileRegex
    ): bool {
        if (isset($file['error'])) {
            if ($this->config->debugMode) {
                Log::debug("Error: {$file['error']} (in: {$file['source']})");
            }

            return false;
        }

        if (! isset($file['name']) || ! empty($file['is_dir'])) {
            return false;
        }

        // Check for password
        if (! empty($file['pass'])) {
            $context->releaseHasPassword = true;
            $context->passwordStatus = ReleaseBrowseService::PASSWD_RAR;

            return false;
        }

        // Check inner file blacklist
        if ($this->config->innerFileBlacklist !== false
            && preg_match($this->config->innerFileBlacklist, $file['name'])
        ) {
            $context->releaseHasPassword = true;
            $context->passwordStatus = ReleaseBrowseService::PASSWD_RAR;

            return false;
        }

        // Skip support files
        if (preg_match(
            '/(?:'.$supportFileRegex.'|part\d+|[rz]\d{1,3}|zipr\d{2,3}|\d{2,3}|zipx?|zip|rar)(\s*\.rar)?$/i',
            $file['name']
        )) {
            return false;
        }

        $size = $this->normalizeFileSize($file['size'] ?? 0);
        if ($size === null) {
            Log::warning('Skipping release file with invalid size metadata.', [
                'release_id' => $context->release->id,
                'name' => $file['name'],
                'size_type' => get_debug_type($file['size'] ?? 0),
            ]);

            return false;
        }

        // Increment total file info count
        $context->totalFileInfo++;

        // Don't add too many files
        if ($context->addedFileInfo >= $this->releaseFileLimit($context)) {
            return false;
        }

        $queued = $this->queueReleaseFile(
            $context,
            $context->release->id,
            $file['name'],
            $size,
            $file['date'] ?? now(),
            $file['pass'] ?? 0,
            '',
            $file['crc32'] ?? ''
        );

        if ($queued) {
            // Check for codec spam
            if (preg_match('#(?:^|[/\\\\])Codec[/\\\\]Setup\.exe$#i', $file['name'])) {
                if ($this->config->debugMode) {
                    Log::debug('Codec spam found, setting release to potentially passworded.');
                }
                $context->releaseHasPassword = true;
                $context->passwordStatus = ReleaseBrowseService::PASSWD_RAR;
            }

            return true;
        }

        return false;
    }

    /**
     * Add file information for a raw (non-archive) media file.
     * Unlike addFileInfo(), this does not skip files based on archive support-file patterns,
     * since raw files are not inside archives and their extensions (mkv, mp4, etc.) are the actual content.
     *
     * @param  array<string, mixed>  $file  File info with name, size, date, pass, crc32
     *
     * @throws \Exception
     */
    public function addRawFileInfo(
        array $file,
        ReleaseProcessingContext $context
    ): bool {
        if (! isset($file['name']) || $file['name'] === '') {
            return false;
        }

        // Don't add too many files
        if ($context->addedFileInfo >= $this->releaseFileLimit($context)) {
            return false;
        }

        $context->totalFileInfo++;

        // Queued like archive files: written in one insert when the release is finalized.
        return $this->queueReleaseFile(
            $context,
            $context->release->id,
            $file['name'],
            $this->normalizeFileSize($file['size'] ?? 0) ?? 0,
            $file['date'] ?? now(),
            $file['pass'] ?? 0,
            '',
            (string) ($file['crc32'] ?? ''),
        );
    }

    /**
     * Update search indexes after adding file info.
     */
    public function updateSearchIndex(int $releaseId): void
    {
        $this->searchSyncCoordinator->request($releaseId);
    }

    /**
     * Rename NZBSPLIT-wrapped releases directly from parsed NZB titles.
     *
     * @param  list<array<string, mixed>>  $nzbContents
     */
    public function processReleaseNameFromNzbContents(array $nzbContents, ReleaseProcessingContext $context): bool
    {
        if (! $this->needsNzbSplitRename($context->release)) {
            return false;
        }

        foreach ($nzbContents as $nzbFile) {
            $title = (string) ($nzbFile['title'] ?? '');

            if ($title === '') {
                continue;
            }

            $split = $this->fileNameCleaner->parseNzbSplitName($title);

            if ($split === null || $split->isSample) {
                continue;
            }

            $candidate = $this->fileNameCleaner->normalizeCandidateTitle($split->title);

            $isPlausible = $this->fileNameCleaner->isPlausibleReleaseTitle($candidate);
            if (! $isPlausible) {
                continue;
            }

            $this->releaseUpdateService->updateRelease(
                $context->release,
                $candidate,
                'NZBSPLIT wrapper',
                true,
                'Filenames, ',
                true,
                true
            );

            return $this->releaseUpdateService->lastResult?->written() === true;
        }

        return false;
    }

    /**
     * Finalize release processing with status updates.
     */
    public function finalizeRelease(ReleaseProcessingContext $context, bool $processPasswords): void
    {
        if ($context->pendingReleaseFiles !== [] && ! $context->releaseHasPassword && ! $context->protectsReleaseNameFromFileNames()) {
            $this->matchFileNamesToPreDb(array_values($context->pendingReleaseFiles), $context);
        }

        // A season can gain a category without allowing any one episode to rename it.
        $reviewFiles = ! $context->releaseHasPassword && ! $context->archiveListingIncomplete
            && in_array((int) $context->release->categories_id, MiscReview::CATEGORIES, true)
            && ! $context->archivesAreCompanions
            && (! $context->protectsReleaseNameFromFileNames()
                || (new ReleaseContext((string) $context->release->searchname, $context->release->groups_id))->hasStandaloneSeasonToken());
        $updateRows = ['haspreview' => 0];

        // Check for existing samples
        if ($this->releaseImage->imageExists($this->releaseImage->imgSavePath, $context->release->guid.'_thumb')) {
            $updateRows = ['haspreview' => 1];
        }

        if (File::isFile($this->releaseImage->vidSavePath.$context->release->guid.'.ogv')) {
            $updateRows['videostatus'] = 1;
        }

        if ($this->releaseImage->imageExists($this->releaseImage->jpgSavePath, $context->release->guid.'_thumb')) {
            $updateRows['jpgstatus'] = 1;
        }

        $passwordStatus = $context->passwordStatus;

        // Set to no password if processing is off
        if (! $processPasswords) {
            $context->releaseHasPassword = false;
        }

        $updateRows = array_merge($updateRows, AdditionalCandidateQuery::claimResetValues());

        $pendingReleaseFiles = array_values($context->pendingReleaseFiles);
        $pendingParHashes = array_values($context->pendingParHashes);

        $insertedReleaseFiles = DB::transaction(function () use (
            $context,
            $pendingReleaseFiles,
            $pendingParHashes,
            $updateRows,
            $processPasswords,
            $passwordStatus,
            $reviewFiles,
        ): int {
            $inserted = $pendingReleaseFiles === []
                ? 0
                : DB::table('release_files')->insertOrIgnore($pendingReleaseFiles);

            if ($pendingParHashes !== []) {
                DB::table('par_hashes')->insertOrIgnore($pendingParHashes);
            }

            $releaseFilesCount = DB::table('release_files')->where('releases_id', $context->release->id)->count();

            if (! $context->releaseHasPassword && $context->nzbHasCompressedFile && ! $context->archivesAreCompanions
                && ! $context->compressedFilesAreMedia() && $releaseFilesCount === 0
            ) {
                // No file list could be read: the password status stays unknown.
                DB::table('releases')->where('id', $context->release->id)->update($updateRows);
            } elseif ($context->nzbHasRawMediaFile && ! $context->nzbHasCompressedFile) {
                // Raw media files (no archives) have no password.
                $updateRows['passwordstatus'] = ReleaseBrowseService::PASSWD_NONE;
                $updateRows['rarinnerfilecount'] = $releaseFilesCount;
                DB::table('releases')->where('id', $context->release->id)->update($updateRows);
            } else {
                // A cut-off listing can't rule out an encrypted entry past the cut: keep the status unknown
                if (! $processPasswords) {
                    $updateRows['passwordstatus'] = ReleaseBrowseService::PASSWD_NONE;
                } elseif ($context->releaseHasPassword || ! $context->archiveListingIncomplete) {
                    $updateRows['passwordstatus'] = $passwordStatus;
                }
                $updateRows['rarinnerfilecount'] = $releaseFilesCount;
                DB::table('releases')->where('id', $context->release->id)->update($updateRows);
            }

            if ($reviewFiles && $releaseFilesCount > 0) {
                $this->reviewMiscFiles($context);
            }

            return $inserted;
        }, 3);

        $context->pendingReleaseFiles = [];
        $context->pendingParHashes = [];
        $context->releaseFilesChanged = $context->releaseFilesChanged || $insertedReleaseFiles > 0;

        try {
            $this->searchSyncCoordinator->request((int) $context->release->id);
        } catch (\Throwable) {
            Log::warning('Additional processing search synchronization failed', ['release_id' => $context->release->id]);
        }
    }

    /** The release row is already locked by the finalization update. */
    private function reviewMiscFiles(ReleaseProcessingContext $context): void
    {
        $release = $context->release;
        $id = (int) $release->id;
        $files = DB::table('release_files')->where('releases_id', $id)->pluck('name')->all();
        $review = MiscReview::inspect(app(CategorizationPipeline::class), (string) $release->searchname,
            $release->groups_id, $context->releaseGroupName, [...$files, ...$context->archiveFileNames],
            (string) $release->name, (string) $release->fromname);
        if ($review->category === null) {
            return;
        }

        $changed = DB::table('releases')->where('id', $id)->where('guid', $release->guid)
            ->where('categories_id', $release->categories_id)->where('searchname', $release->searchname)
            ->where('groups_id', $release->groups_id)->where('passwordstatus', '<=', 0)
            ->update(['categories_id' => $review->category, 'iscategorized' => 1]);
        if ($changed) {
            SecondaryCategories::syncChanges($release, ['categories_id' => $review->category]);
            DB::afterCommit(static function () use ($release, $review): void {
                $release->categories_id = $review->category;
                $release->iscategorized = 1;
                ReleaseBrowseService::bumpCacheVersion(60);
            });
        }
    }

    /**
     * Handle a release that has timed out during post-processing.
     *
     * Increments the timeout counter on the release. If the counter reaches
     * the configured maximum, the release is deleted entirely. Otherwise,
     * the release is marked as processed (haspreview=0, passwordstatus=0)
     * to remove it from the re-selection query.
     *
     * @return bool True if the release was deleted, false if it was skipped
     */
    public function handleReleaseTimeout(Release $release, int $maxTimeoutCount): bool
    {
        $currentCount = (int) ($release->pp_timeout_count ?? 0);
        $newCount = $currentCount + 1;

        if ($newCount >= $maxTimeoutCount) {
            Log::warning('Release '.$release->id.' deleted after '.$newCount.' post-processing timeout(s)');
            $this->deleteRelease($release);

            return true;
        }

        // Increment the timeout counter and mark as processed to skip re-selection
        DB::table('releases')->where('id', $release->id)->update(array_merge([
            'pp_timeout_count' => $newCount,
            'haspreview' => 0,
            'passwordstatus' => ReleaseBrowseService::PASSWD_NONE,
        ], AdditionalCandidateQuery::claimResetValues()));

        $this->searchSyncCoordinator->request((int) $release->id);

        Log::warning('Release '.$release->id.' skipped after post-processing timeout ('.$newCount.'/'.$maxTimeoutCount.')');

        return false;
    }

    /**
     * Delete a broken release completely.
     */
    public function deleteRelease(Release $release): void
    {
        try {
            if (empty($release->id)) {
                return;
            }

            $id = (int) $release->id;
            $guid = $release->guid ?? '';
            $this->searchSyncCoordinator->discard($id);

            // Delete NZB file
            try {
                $nzbPath = $this->nzb->nzbPath($guid);
                if ($nzbPath && File::exists($nzbPath)) {
                    File::delete($nzbPath);
                }
            } catch (\Throwable) {
                // Ignore
            }

            // Delete preview assets
            try {
                $files = [$this->releaseImage->vidSavePath.$guid.'.ogv'];
                foreach (['webp', 'jpg', 'jpeg'] as $extension) {
                    $files[] = $this->releaseImage->imgSavePath.$guid.'_thumb.'.$extension;
                    $files[] = $this->releaseImage->jpgSavePath.$guid.'_thumb.'.$extension;
                }
                foreach ($files as $file) {
                    if (File::exists($file)) {
                        File::delete($file);
                    }
                }
            } catch (\Throwable) {
                // Ignore
            }

            // Delete related database rows
            try {
                DB::table('release_files')->where('releases_id', $id)->delete();
            } catch (\Throwable) {
            }

            try {
                DB::table('media_infos')->where('releases_id', $id)->delete();
            } catch (\Throwable) {
            }

            // Delete from search index
            try {
                Search::deleteRelease($id);
            } catch (\Throwable) {
                // Ignore
            }

            // Delete release row
            try {
                DB::table('releases')->where('id', $id)->delete();
            } catch (\Throwable) {
            }
        } catch (\Throwable) {
            // Last resort: swallow any exception
        }
    }

    /**
     * Process PAR2 file for file info and release name matching.
     */
    public function processPar2File(
        string $fileLocation,
        ReleaseProcessingContext $context,
        Par2Info $par2Info
    ): bool {
        $par2Info->open($fileLocation);

        if ($par2Info->error) {
            return false;
        }

        $releaseInfo = DB::table('releases')
            ->where('id', $context->release->id)
            ->first(['postdate', 'proc_pp']);

        if ($releaseInfo === null) {
            return false;
        }

        if (empty($releaseInfo->postdate)) {
            return false;
        }

        try {
            $postDate = Carbon::parse($releaseInfo->postdate)->getTimestamp();
        } catch (\Exception) {
            return false;
        }

        // Only get new name if category is OTHER
        $foundName = true;
        if ((int) $releaseInfo->proc_pp === 0 && $this->config->renamePar2
            && in_array((int) $context->release->categories_id, Category::OTHERS_GROUP, false)
        ) {
            $foundName = false;
        }

        $filesAdded = 0;
        $fileLimit = $this->releaseFileLimit($context);

        foreach ($par2Info->getFileList() as $file) {
            if (! isset($file['name'])) {
                continue;
            }

            if ($foundName && $filesAdded >= $fileLimit) {
                break;
            }

            // Add to release files
            if ($this->config->addPAR2Files) {
                if ($filesAdded < $fileLimit) {
                    if ($this->queueReleaseFile(
                        $context,
                        $context->release->id,
                        $file['name'],
                        $file['size'] ?? 0,
                        $postDate,
                        0,
                        $file['hash_16K'] ?? ''
                    )) {
                        $filesAdded++;
                    }
                }
            } else {
                $filesAdded++;
            }

            // Try to get a new name
            if (! $foundName) {
                $context->release->textstring = $file['name'];
                $context->release->releases_id = $context->release->id;
                if ($this->nameFixingService->checkName($context->release, $this->config->echoCLI, 'PAR2, ', true, true)) {
                    $foundName = true;
                }
            }
        }

        $context->foundPAR2Info = true;

        return true;
    }

    /**
     * Process NFO file with enhanced detection capabilities.
     *
     * Supports multiple NFO naming conventions:
     * - Standard: .nfo, .diz, .info
     * - Alternative: file_id.diz, readme.txt, info.txt
     * - Scene-style: 00-groupname.nfo, groupname-releasename.nfo
     */
    public function processNfoFile(
        string $fileLocation,
        ReleaseProcessingContext $context,
        NNTPService $nntp
    ): bool {
        try {
            $data = File::get($fileLocation);

            // Try to detect and convert encoding
            $data = $this->normalizeNfoEncoding($data);

            if ($this->nfo->isNFO($data, $context->release->guid)
                && $this->nfo->addAlternateNfo($data, $context->release, $nntp)
            ) {
                $context->releaseHasNoNFO = false;

                return true;
            }
        } catch (FileNotFoundException $e) {
            Log::warning("Could not read potential NFO file: {$fileLocation} - {$e->getMessage()}");
        }

        return false;
    }

    /**
     * Check if a filename looks like an NFO file.
     *
     * @param  string  $filename  The filename to check.
     * @return bool True if the filename matches NFO patterns.
     */
    public function isNfoFilename(string $filename): bool
    {
        // Standard NFO extensions
        if (preg_match('/\.(?:nfo|diz|info?)$/i', $filename)) {
            return true;
        }

        // Alternative NFO filenames
        $nfoPatterns = [
            '/^(?:file[_-]?id|readme|release|info(?:rmation)?|about|notes?)\.(?:txt|diz)$/i',
            '/^00-[a-z0-9_-]+\.nfo$/i',           // Scene: 00-group.nfo
            '/^0+-[a-z0-9_-]+\.nfo$/i',           // Scene variations
            '/^[a-z0-9_-]+-[a-z0-9_.-]+\.nfo$/i', // Scene: group-release.nfo
            '/info\.txt$/i',                      // info.txt (common alternative)
        ];

        $basename = basename($filename);
        foreach ($nfoPatterns as $pattern) {
            if (preg_match($pattern, $basename)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Normalize NFO encoding to UTF-8.
     *
     * NFO files often use CP437 (DOS) encoding for ASCII art.
     * This method attempts to detect and convert various encodings.
     *
     * @param  string  $data  Raw NFO data.
     * @return string UTF-8 encoded NFO data.
     */
    protected function normalizeNfoEncoding(string $data): string
    {
        // Check for UTF-8 BOM and remove it
        if (str_starts_with($data, "\xEF\xBB\xBF")) {
            $data = substr($data, 3);
        }

        // Check for UTF-16 BOM
        if (str_starts_with($data, "\xFF\xFE")) {
            // UTF-16 LE
            $data = mb_convert_encoding(substr($data, 2), 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($data, "\xFE\xFF")) {
            // UTF-16 BE
            $data = mb_convert_encoding(substr($data, 2), 'UTF-8', 'UTF-16BE');
        }

        // If already valid UTF-8, return as-is
        if (mb_check_encoding($data, 'UTF-8')) {
            return $data;
        }

        // Try CP437 (DOS encoding - common for scene NFOs with ASCII art)
        // Use the cp437toUTF helper function
        if (function_exists('cp437toUTF')) {
            return cp437toUTF($data);
        }

        // Fallback: try ISO-8859-1 (Latin-1)
        $converted = @mb_convert_encoding($data, 'UTF-8', 'ISO-8859-1');
        if ($converted !== false) {
            return $converted;
        }

        // Last resort: force UTF-8 with error handling
        return mb_convert_encoding($data, 'UTF-8', 'UTF-8');
    }

    /** @param array<int, array<string, mixed>> $files */
    public function matchFileNamesToPreDb(array $files, ReleaseProcessingContext $context): void
    {
        $release = $context->release;
        if ($context->protectsReleaseNameFromFileNames() || (int) $release->predb_id > 0) {
            return;
        }

        $names = [];
        foreach (array_slice($files, 0, self::DEFAULT_RELEASE_FILE_LIMIT) as $file) {
            $name = (string) ($file['name'] ?? '');
            if ($name !== '' && ! str_starts_with($name, '.') && ! preg_match('/'.$this->config->supportFileRegex.'$/i', $name)) {
                $names[] = $name;
            }
        }
        if ($names === []) {
            return;
        }

        // Include the wider archive listing even if only a few entries were persisted.
        $listing = array_values(array_unique([...$context->archiveFileNames, ...$names]));
        if (preg_grep(ReleaseContent::INSTALLER, $listing)) {
            $names = array_filter($names, static fn (string $file): bool => ! ReleaseContent::isMediaOrDocument($file));
        } elseif (! $context->archiveListingIncomplete && $this->recoverPayloadTitle($release, $listing)) {
            return;
        }

        if (GamePatterns::isPcGame((string) $release->searchname) && preg_match(GamePatterns::PC_SUFFIX, (string) $release->searchname)) {
            // An established scene title can gain its exact link, but not a different game's name.
            $names = [(string) $release->searchname];
        }
        if ($names !== []) {
            $release['filename'] = implode('||', $names);
            $release['releases_id'] = $release->id;
            if ($this->nameFixingService->matchPreDbFiles($release, true, true, true) === 0
                && (int) $release->isrenamed === 0 && ! $context->archiveListingIncomplete) {
                $this->recoverSceneTitle($release, $names);
            }
        }
    }

    /** @param array<int, string> $names */
    private function recoverSceneTitle(Release $release, array $names): void
    {
        $titles = [];
        foreach (preg_grep(ReleaseContent::INSTALLER, $names) ?: [] as $file) {
            $title = pathinfo(str_replace('\\', '/', $file), PATHINFO_FILENAME);
            if (preg_match(GamePatterns::PC_SCENE_GROUP, $title) && GamePatterns::isPcGame($title)) {
                $titles[$title] = $title;
            }
        }
        if (count($titles) === 1 && ! ReleaseContent::hasMediaMarkers((string) $release->name)
            && ReleaseContent::publication((string) $release->name) === null) {
            $this->releaseUpdateService->updateRelease($release, reset($titles), 'PC game installer', true, 'Filenames, ', true, false);
        }
    }

    /** @param list<string> $listing */
    private function recoverPayloadTitle(Release $release, array $listing): bool
    {
        $subject = (string) $release->name;
        $pcGame = (int) $release->categories_id === Category::PC_GAMES;
        $misc = in_array((int) $release->categories_id, [Category::OTHER_MISC, Category::OTHER_HASHED], true);
        $movieSubject = ($misc || in_array((int) $release->categories_id, [Category::PC_GAMES, Category::TV_OTHER, Category::MOVIE_OTHER], true))
            && preg_match('/\((?:19|20)\d{2}\)[^"]*"[^"]+\.par2"/i', $subject)
            && preg_grep(ReleaseContent::VIDEO, $listing);
        $albumSubject = $misc && preg_match('/\b(?:FLAC|MP3)\b/i', $subject) && preg_grep(ReleaseContent::AUDIO, $listing);
        if (! $pcGame && ! $movieSubject && ! $albumSubject && ! preg_grep('/\.(?:cbz|cbr|epub|pdf)$/i', $listing)
            && ReleaseContent::publication($subject) === null) {
            return false;
        }

        $video = $movieSubject ? DB::table('video_data')->where('releases_id', $release->id)->first(['videoheight']) : null;
        $review = PcGameReview::inspect($release, $listing, app(ConfigurationProvider::class)->ingestion()->categorizeForeign, $video);
        if ($review->title === null || $review->category === null) {
            return false;
        }

        $this->releaseUpdateService->applyRename(ReleaseIdentity::fromRelease($release), $review->title, [
            'categories_id' => $review->category, 'iscategorized' => 1, 'isrenamed' => 1, 'gamesinfo_id' => 0,
        ], release: $release);

        return true;
    }

    /**
     * Handle release name extraction from RAR file content.
     *
     * @param  array<string, mixed>  $dataSummary
     */
    public function processReleaseNameFromRar(
        array $dataSummary,
        ReleaseProcessingContext $context
    ): void {
        // One inner file names one episode (or an extra), not the whole season pack
        if ($context->protectsReleaseNameFromFileNames()) {
            return;
        }

        $fileData = $dataSummary['file_list'] ?? [];
        if (empty($fileData)) {
            return;
        }

        $rarFileName = ReleaseContent::identityFiles(array_column($fileData, 'name'));
        if (empty($rarFileName[0])) {
            return;
        }

        $extractedName = $this->extractReleaseNameFromFile($rarFileName[0]);

        if ($extractedName !== null) {
            $preCheck = Predb::findByTitle($extractedName);
            $context->release->preid = $preCheck?->id ?? 0;
            $candidate = $preCheck?->title ?? $extractedName;
            $candidate = $this->normalizeCandidateTitle($candidate);

            if ($this->isPlausibleReleaseTitle($candidate)) {
                $this->releaseUpdateService->updateRelease(
                    $context->release,
                    $candidate,
                    'RarInfo FileName Match',
                    true,
                    'Filenames, ',
                    true,
                    true,
                    $context->release->preid
                );
            } elseif ($this->config->debugMode) {
                Log::debug('RarInfo: Ignored low-quality candidate "'.$candidate.'" from inner file name.');
            }
        } elseif (! empty($dataSummary['archives'][$rarFileName[0]]['file_list'])) {
            // Try nested archive
            $archiveData = $dataSummary['archives'][$rarFileName[0]]['file_list'];
            $archiveFileName = ReleaseContent::identityFiles(array_column($archiveData, 'name'));
            $extractedName = $this->extractReleaseNameFromFile($archiveFileName[0] ?? '');

            if ($extractedName !== null) {
                $preCheck = Predb::findByTitle($extractedName);
                $context->release->preid = $preCheck?->id ?? 0;
                $candidate = $preCheck?->title ?? $extractedName;
                $candidate = $this->normalizeCandidateTitle($candidate);

                if ($this->isPlausibleReleaseTitle($candidate)) {
                    $this->releaseUpdateService->updateRelease(
                        $context->release,
                        $candidate,
                        'RarInfo FileName Match',
                        true,
                        'Filenames, ',
                        true,
                        true,
                        $context->release->preid
                    );
                }
            }
        }
    }

    /**
     * Extract the release name from a filename.
     */
    private function extractReleaseNameFromFile(string $filename): ?string
    {
        $basename = basename(str_replace('\\', '/', $filename));
        $stem = pathinfo($basename, PATHINFO_FILENAME);
        if (GamePatterns::isPcGame($stem)) {
            return ReleaseContent::isMediaOrDocument($filename) ? null : $stem;
        }

        $unwrapped = $this->fileNameCleaner->extractNzbSplitName($basename);
        if ($unwrapped !== null) {
            return $unwrapped;
        }

        $cleaned = preg_replace(
            '/\.(mkv|avi|mp4|m4v|mpg|mpeg|wmv|flv|mov|ts|vob|iso|divx|par2?|nfo|sfv|nzb|rar|zip|r\d{2,3}|pkg|exe|msi|jpe?g|png|gif|bmp|webp)$/i',
            '',
            $basename
        );

        if (preg_match('/^(.+[-.][A-Za-z0-9_]{2,})$/i', $cleaned, $match)) {
            // Remove any remaining file extension from the match before returning
            $result = preg_replace('/\.(mkv|avi|mp4|m4v|mpg|mpeg|wmv|flv|mov|ts|vob|iso|divx|par2?|nfo|sfv|nzb|rar|zip|r\d{2,3}|pkg|exe|msi|jpe?g|png|gif|bmp|webp)$/i', '', $match[1]);

            return ucwords($result, '.-_ ');
        }

        if (preg_match(ReleaseUpdateService::PREDB_REGEX, $cleaned, $hit)) {
            // Remove any remaining file extension from the match before returning
            $result = preg_replace('/\.(mkv|avi|mp4|m4v|mpg|mpeg|wmv|flv|mov|ts|vob|iso|divx|par2?|nfo|sfv|nzb|rar|zip|r\d{2,3}|pkg|exe|msi|jpe?g|png|gif|bmp|webp)$/i', '', $hit[0]);

            return ucwords($result, '.');
        }

        return null;
    }

    /**
     * Normalize a candidate title.
     */
    private function normalizeCandidateTitle(string $title): string
    {
        return GamePatterns::isPcGame($title) ? $title : $this->fileNameCleaner->normalizeCandidateTitle($title);
    }

    private function queueReleaseFile(
        ReleaseProcessingContext $context,
        int|string $releaseId,
        string $name,
        int|string $size,
        mixed $createdTime,
        mixed $hasPassword,
        string $hash = '',
        string $crc = ''
    ): bool {
        if (! ReleaseFile::isStorableName($name)) {
            return false;
        }

        $this->loadExistingReleaseFileNames($context);
        if (isset($context->existingReleaseFileNames[$name]) || isset($context->pendingReleaseFiles[$name])) {
            return false;
        }

        $context->pendingReleaseFiles[$name] = [
            'releases_id' => (int) $releaseId,
            'name' => $name,
            'size' => (int) $size,
            'created_at' => $this->normalizeCreatedTime($createdTime),
            'updated_at' => now()->timestamp,
            'passworded' => (int) $hasPassword,
            'crc32' => $crc,
        ];
        $context->existingReleaseFileNames[$name] = true;
        $context->addedFileInfo++;

        if (\strlen($hash) === 32) {
            $context->pendingParHashes[$hash] = [
                'releases_id' => (int) $releaseId,
                'hash' => $hash,
            ];
        }

        return true;
    }

    private function loadExistingReleaseFileNames(ReleaseProcessingContext $context): void
    {
        if ($context->existingReleaseFileNames !== null) {
            return;
        }

        $existingNames = DB::table('release_files')
            ->where('releases_id', $context->release->id)
            ->pluck('name')
            ->all();

        $context->existingReleaseFileNames = [];
        foreach ($existingNames as $name) {
            $context->existingReleaseFileNames[(string) $name] = true;
        }
    }

    private function normalizeCreatedTime(mixed $createdTime): mixed
    {
        if (! is_int($createdTime)) {
            return $createdTime;
        }

        if ($createdTime === 0) {
            return now()->format('Y-m-d H:i:s');
        }

        return Carbon::createFromTimestamp($createdTime, date_default_timezone_get())->format('Y-m-d H:i:s');
    }

    private function normalizeFileSize(mixed $size): ?int
    {
        if (is_int($size)) {
            return $size >= 0 ? $size : null;
        }

        if (is_float($size)) {
            return is_finite($size) && $size >= 0 && $size < PHP_INT_MAX
                ? (int) $size
                : null;
        }

        if (! is_string($size) || preg_match('/^\d+$/D', $size) !== 1) {
            return null;
        }

        $normalizedSize = ltrim($size, '0');
        if ($normalizedSize === '') {
            return 0;
        }

        $maximumSize = (string) PHP_INT_MAX;
        if (strlen($normalizedSize) > strlen($maximumSize)
            || (strlen($normalizedSize) === strlen($maximumSize) && strcmp($normalizedSize, $maximumSize) > 0)
        ) {
            return null;
        }

        return (int) $normalizedSize;
    }

    /**
     * An NZBSPLIT release needs the NZB-title rename only until it has a clean name.
     *
     * Release creation already stores the unwrapped title and sets isrenamed, so re-running
     * on every post-process pass would only churn; a PreDB-linked name is never replaced.
     */
    private function needsNzbSplitRename(Release $release): bool
    {
        $name = (string) ($release->name ?? '');
        $searchName = (string) ($release->searchname ?? '');
        $searchNameWrapped = str_contains(strtoupper($searchName), '__NZBSPLIT__');

        if (! $searchNameWrapped && ! str_contains(strtoupper($name), '__NZBSPLIT__')) {
            return false;
        }

        if ((int) ($release->predb_id ?? $release->preid ?? 0) > 0) {
            return false;
        }

        return $searchNameWrapped || (int) ($release->isrenamed ?? 0) === 0;
    }

    /**
     * Check if a title is plausible for release naming.
     */
    /**
     * Inner files stored per release; a season pack lists more so every episode shows.
     */
    private function releaseFileLimit(ReleaseProcessingContext $context): int
    {
        return $context->seasonPack ? $this->config->seasonPackMaxReleaseFiles : self::DEFAULT_RELEASE_FILE_LIMIT;
    }

    private function isPlausibleReleaseTitle(string $title): bool
    {
        return $this->fileNameCleaner->isPlausibleReleaseTitle($title);
    }
}
