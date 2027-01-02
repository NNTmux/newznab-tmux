<?php

declare(strict_types=1);

namespace App\Services\Nzb;

use App\Enums\NzbImportStatus;
use App\Facades\Search;
use App\Models\Category;
use App\Models\Predb;
use App\Models\Release;
use App\Models\UsenetGroup;
use App\Services\BlacklistService;
use App\Services\Categorization\CategorizationService;
use App\Services\Categorization\MiscReview;
use App\Services\Configuration\ConfigurationProvider;
use App\Services\ReleaseCleaningService;
use App\Services\Releases\ReleaseDuplicateFinder;
use App\Support\Utf8;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Service for importing NZB files into the database.
 */
class NzbImportService
{
    protected BlacklistService $blacklistService;

    protected ReleaseCleaningService $releaseCleaner;

    protected \stdClass|bool $site;

    protected mixed $crossPostt;

    protected CategorizationService $category;

    protected ReleaseDuplicateFinder $releaseDuplicateFinder;

    /**
     * List of all the group names/ids in the DB.
     *
     * @var array<string, mixed>
     */
    protected array $allGroups;

    /**
     * Was this run from the browser?
     */
    protected bool $browser;

    /**
     * Return value for browser.
     */
    protected string $retVal;

    /**
     * Guid of the current releases.
     */
    protected string $relGuid = '';

    private readonly NzbUploadManifestService $manifests;

    protected ?int $relId = null;

    public mixed $echoCLI;

    public NzbService $nzb;

    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(array $options = [])
    {
        $this->manifests = app(NzbUploadManifestService::class);
        $this->echoCLI = config('nntmux.echocli');
        $this->blacklistService = new BlacklistService;
        $this->category = new CategorizationService;
        $this->nzb = app(NzbService::class);
        $this->releaseCleaner = new ReleaseCleaningService;
        $this->releaseDuplicateFinder = app(ReleaseDuplicateFinder::class);
        $this->crossPostt = app(ConfigurationProvider::class)->ingestion()->crossPostHours !== '' ? app(ConfigurationProvider::class)->ingestion()->crossPostHours : 2;

        // Set properties from options
        $this->browser = isset($options['Browser']) ? (bool) $options['Browser'] : false;
        $this->retVal = '';
    }

    /**
     * Begin importing NZB files.
     *
     * @param  null|callable(array{path:string,status:NzbImportStatus,release_id:int|null,release_guid:string|null}):void  $resultCallback
     */
    public function beginImport(
        mixed $filesToProcess,
        bool $useNzbName = false,
        bool $delete = false,
        bool $deleteFailed = false,
        int $source = 1,
        ?callable $resultCallback = null,
    ): bool|string {
        $start = now()->toImmutable();
        $imported = $skipped = $duplicates = $failed = 0;
        $loadedGroups = false;

        foreach ($filesToProcess as $file) {
            $path = $file instanceof \SplFileInfo ? $file->getPathname() : (string) $file;
            if (! Str::endsWith(strtolower($path), ['.nzb', '.nzb.gz'])) {
                continue;
            }

            if (! $loadedGroups) {
                if (! $this->getAllGroups()) {
                    return $this->browser ? $this->retVal : false;
                }
                $loadedGroups = true;
            }

            $this->relId = null;
            $this->relGuid = '';
            try {
                $manifest = dirname($path).DIRECTORY_SEPARATOR.NzbUploadManifestService::FILENAME;
                $manifest = File::isFile($manifest) ? $manifest : null;
                $status = $this->manifests->withLock(
                    $manifest !== null ? dirname($path) : $path,
                    fn () => $this->importLocked($path, $manifest, $useNzbName, $source, $delete, $deleteFailed, $resultCallback),
                );
            } catch (Throwable $exception) {
                // A bad manifest or failed acknowledgement must never block the rest of the inbox.
                Log::channel('nzb_import')->error('Unable to process NZB upload', ['path' => $path, 'exception' => $exception]);
                $status = NzbImportStatus::Failed;
            }

            match ($status) {
                NzbImportStatus::Inserted => $imported++,
                NzbImportStatus::Duplicate => $duplicates++,
                default => $skipped++,
            };
            if (in_array($status, [NzbImportStatus::Failed, NzbImportStatus::Invalid], true)) {
                $failed++;
            }
        }

        $this->echoOut("Processed {$imported} NZBs in ".now()->diffInSeconds($start, true)
            ." seconds, {$skipped} NZBs were skipped, {$duplicates} were duplicates.");

        return $this->browser ? $this->retVal : $failed === 0;
    }

    private function importLocked(
        string $path,
        ?string $manifest,
        bool $useNzbName,
        int $source,
        bool $delete,
        bool $deleteFailed,
        ?callable $resultCallback,
    ): ?NzbImportStatus {
        if (! File::isFile($path)) {
            return null;
        }

        if ($manifest !== null) {
            if (! $this->manifests->shouldImportNzb($path)) {
                $this->cleanupFinishedUpload($manifest, $path, $delete, $deleteFailed);

                return null;
            }
            $this->manifests->resolvePayloadPath($manifest, basename($path), 'nzb');
        }

        $error = null;
        try {
            $status = $this->importPayload($path, $manifest, $useNzbName, $source);
        } catch (Throwable $exception) {
            $status = NzbImportStatus::Failed;
            $error = $exception->getMessage();
            Log::channel('nzb_import')->error('NZB import failed', ['path' => $path, 'exception' => $exception]);
        }

        $inserted = $status === NzbImportStatus::Inserted;
        $result = [
            'path' => $path,
            'status' => $status,
            'release_id' => $inserted ? $this->relId : null,
            'release_guid' => $inserted ? $this->relGuid : null,
        ];
        if ($manifest !== null) {
            $this->manifests->recordNzbOutcome($path, $status, $result['release_id'], $result['release_guid'], $error);
        }
        if ($resultCallback !== null) {
            $resultCallback($result);
        }

        if ($status === NzbImportStatus::Failed) {
            $this->echoOut('ERROR: Failed to insert NZB!');
        } elseif ($status->shouldDeletePayload($delete, $deleteFailed)) {
            $this->removeProcessedFile($path, $manifest);
        }

        return $status;
    }

    private function cleanupFinishedUpload(string $manifest, string $path, bool $delete, bool $deleteFailed): void
    {
        $state = $this->manifests->read($manifest)['state'];
        $remove = match ($state) {
            NzbUploadManifestService::STATE_NZB_DUPLICATE => $delete || $deleteFailed,
            NzbUploadManifestService::STATE_NZB_REJECTED => $deleteFailed,
            NzbUploadManifestService::STATE_NZB_IMPORTED,
            NzbUploadManifestService::STATE_NFO_IMPORTED,
            NzbUploadManifestService::STATE_NFO_FAILED,
            NzbUploadManifestService::STATE_NFO_ORPHANED,
            NzbUploadManifestService::STATE_NFO_INVALID => $delete,
            default => false,
        };

        if ($remove) {
            $this->removeProcessedFile($path, $manifest);
        }
    }

    private function removeProcessedFile(string $path, ?string $manifest): void
    {
        if (! File::delete($path)) {
            throw new RuntimeException("Unable to remove processed NZB: {$path}");
        }
        if ($manifest !== null) {
            $this->manifests->archiveCompleted($manifest);
        }
    }

    private function importPayload(string $path, ?string $manifest, bool $useNzbName, int $source): NzbImportStatus
    {
        $contents = $this->readPayload($path);
        $xml = NzbPayloadValidator::parse($contents);
        if ($xml === false) {
            Log::channel('nzb_import')->warning('Invalid or oversized NZB payload', ['path' => $path]);

            return NzbImportStatus::Invalid;
        }

        if ($manifest !== null) {
            $this->relGuid = $this->manifests->reserveGuid($manifest, $contents);
            $existing = Release::query()->where('guid', $this->relGuid)->first(['id', 'nzbstatus']);
            if ($existing !== null) {
                // A crash after commit but before recording the outcome is not a duplicate.
                $stored = $this->nzb->nzbPath($this->relGuid);
                if ((int) $existing->nzbstatus !== NzbService::NZB_ADDED || $stored === false || $this->readPayload($stored) !== $contents) {
                    throw new RuntimeException('Pending release does not match its published NZB');
                }
                $this->relId = (int) $existing->id;
                Search::updateRelease($this->relId);

                return NzbImportStatus::Inserted;
            }
        }

        $name = $useNzbName ? $this->deriveReleaseNameFromNzbPath($path) : '';
        $groups = $this->allGroups ?? [];
        try {
            // Release::insertRelease schedules indexing after commit. Roll back
            // both the row and callback if the gzip cannot be published.
            return DB::transaction(function () use ($xml, $name, $source, $contents): NzbImportStatus {
                $status = $this->scanNZBFile($xml, $name, $source);
                if ($status === NzbImportStatus::Inserted) {
                    $destination = $this->nzb->getNzbPath($this->relGuid, 0, true);
                    if (! $this->writeCompressedNzb($destination, $contents)) {
                        throw new RuntimeException("Cannot publish compressed NZB: {$destination}");
                    }
                }

                return $status;
            });
        } catch (Throwable $exception) {
            // Group additions may have rolled back with the release.
            $this->allGroups = $groups;
            throw $exception;
        }
    }

    private function readPayload(string $path): string
    {
        $limit = NzbPayloadValidator::maxBytes();
        $stream = fopen(str_ends_with(strtolower($path), '.gz') ? 'compress.zlib://'.$path : $path, 'rb');
        if ($stream === false) {
            throw new RuntimeException("Cannot open NZB: {$path}");
        }
        try {
            $contents = stream_get_contents($stream, $limit + 1);
            if ($contents === false || (! feof($stream) && strlen($contents) <= $limit)) {
                throw new RuntimeException("Cannot read NZB: {$path}");
            }

            return $contents;
        } finally {
            fclose($stream);
        }
    }

    /**
     * Derive a clean release name from an NZB file path by stripping the
     * trailing ".nzb"/".nzb.gz" wrapper and a known trailing media/container
     * extension (e.g. ".mkv", ".mp4"). Example:
     *   "Show - S01E07 [1080p].mkv.nzb.gz" => "Show - S01E07 [1080p]".
     */
    protected function deriveReleaseNameFromNzbPath(string $path): string
    {
        $name = basename($path);

        // Strip trailing .nzb or .nzb.gz (case-insensitive).
        $name = preg_replace('/\.nzb(\.gz)?$/i', '', $name) ?? $name;

        // Strip one trailing known media/container extension from the allow-list.
        $name = preg_replace(
            '/\.(mkv|mp4|avi|mov|wmv|flv|m4v|ts|webm|mpg|mpeg|iso|m2ts|ogm|divx|vob)$/i',
            '',
            $name
        ) ?? $name;

        // Tidy up any trailing dots/whitespace left behind.
        return rtrim($name, ". \t\n\r\0\x0B");
    }

    protected function writeCompressedNzb(string $path, string $contents): bool
    {
        $temporary = $path.'.tmp.'.getmypid().'.'.bin2hex(random_bytes(6));
        $handle = @gzopen($temporary, 'wb5');
        if ($handle === false) {
            return false;
        }

        try {
            $written = gzwrite($handle, $contents);
            $closed = gzclose($handle);
            $handle = null;
            if ($written !== strlen($contents) || ! $closed) {
                return false;
            }

            return File::move($temporary, $path) && is_file($path) && is_readable($path);
        } finally {
            if (is_resource($handle)) {
                gzclose($handle);
            }
            if (File::isFile($temporary)) {
                File::delete($temporary);
            }
        }
    }

    /**
     * Scan and process an NZB file.
     *
     * @throws \Exception
     */
    protected function scanNZBFile(mixed &$nzbXML, mixed $nzbFileName = '', mixed $source = ''): NzbImportStatus
    {
        $totalFiles = $totalSize = $groupID = 0;
        $fileNames = [];
        $isBlackListed = $groupName = $firstName = $posterName = $postDate = false;

        // Go through the NZB, get the details, look if it's blacklisted, look if we have the groups.
        foreach ($nzbXML->file as $file) {
            $totalFiles++;
            if (preg_match('/"([^"]+)"\s*(?:yEnc|$)/i', (string) $file->attributes()->subject, $posted)) {
                $fileNames[] = $posted[1];
            }
            $groupID = -1;

            // Get the nzb info.
            if ($firstName === false) {
                $firstName = (string) $file->attributes()->subject;
            }
            if ($posterName === false) {
                $posterName = (string) $file->attributes()->poster;
            }
            if ($postDate === false) {
                $postDate = Carbon::createFromTimestamp((string) $file->attributes()->date, date_default_timezone_get())->format('Y-m-d H:i:s');
            }

            // Make a fake message array to use to check the blacklist.
            $msg = ['Subject' => (string) $file->attributes()->subject, 'From' => (string) $file->attributes()->poster, 'Message-ID' => ''];

            // Get the group names, group_id, check if it's blacklisted.
            $groupArr = [];
            foreach ($file->groups->group as $group) {
                $group = $this->normalizeGroupName($group);

                // If group_id is -1 try to get a group_id.
                if ($groupID === -1) {
                    if (array_key_exists($group, $this->allGroups)) {
                        $groupID = $this->allGroups[$group];
                        if (! $groupName) {
                            $groupName = $group;
                        }
                    } else {
                        $group = UsenetGroup::isValidGroup($group);
                        if ($group !== false) {
                            $groupID = UsenetGroup::addGroup([
                                'name' => $group,
                                'description' => 'Added by NZBimport script.',
                                'backfill_target' => 1,
                                'minfilestoformrelease' => '',
                                'minsizetoformrelease' => '',
                                'first_record' => 0,
                                'last_record' => 0,
                                'active' => 0,
                                'backfill' => 0,
                            ]);
                            $this->allGroups[$group] = $groupID;

                            $this->echoOut("Adding missing group: ($group)");
                        }
                    }
                }
                // Add all the found groups to an array.
                $groupArr[] = $group;

                // Check if this NZB is blacklisted (only if group is valid).
                if ($group !== false && $this->blacklistService->isBlackListed($msg, $group)) {
                    $isBlackListed = true;
                    break;
                }
            }

            // If we found a group and it's not blacklisted.
            if ($groupID !== -1 && ! $isBlackListed) {
                // Get the size of the release.
                if (\count($file->segments->segment) > 0) {
                    foreach ($file->segments->segment as $segment) {
                        $totalSize += (int) $segment->attributes()->bytes;
                    }
                }
            } else {
                if ($isBlackListed) {
                    $errorMessage = 'Subject is blacklisted: '.mb_convert_encoding(trim($firstName), 'UTF-8', mb_list_encodings());
                } else {
                    $errorMessage = 'No group found for '.$firstName.' (one of '.implode(', ', $groupArr).' are missing';
                }
                $this->echoOut($errorMessage);

                // Persist blacklist usage stats if we matched any rule during this NZB processing
                $this->blacklistService->updateBlacklistUsage($this->blacklistService->getAndClearIdsToUpdate());

                return $isBlackListed ? NzbImportStatus::Blacklisted : NzbImportStatus::NoGroup;
            }
        }

        // After scanning all files, persist any matched whitelist/blacklist usage
        $this->blacklistService->updateBlacklistUsage($this->blacklistService->getAndClearIdsToUpdate());

        // Try to insert the NZB details into the DB.
        return $this->insertNZB(
            [
                'subject' => $firstName,
                'useFName' => $nzbFileName !== '' ? $nzbFileName : $firstName,
                'postDate' => empty($postDate) ? now()->format('Y-m-d H:i:s') : $postDate,
                'from' => empty($posterName) ? '' : $posterName,
                'groups_id' => $groupID,
                'groupName' => $groupName,
                'totalFiles' => $totalFiles,
                'fileNames' => $fileNames,
                'totalSize' => $totalSize,
                'nzbCategoryId' => $this->resolveNzbCategoryId($nzbXML),
            ]
        );
    }

    protected function resolveNzbCategoryId(mixed $nzbXML): ?int
    {
        if (! $nzbXML instanceof \SimpleXMLElement) {
            return null;
        }

        $categoryMetadata = [];
        foreach ($nzbXML->head->meta ?? [] as $meta) {
            if (mb_strtolower(trim((string) $meta['type'])) !== 'category') {
                continue;
            }

            $value = trim((string) $meta);
            if ($value !== '') {
                $categoryMetadata[] = $value;
            }
        }

        if ($categoryMetadata === []) {
            return null;
        }

        $activeCategories = Category::query()
            ->where('status', Category::STATUS_ACTIVE)
            ->get(['id', 'title']);
        $resolvedCategoryIds = [];

        foreach ($categoryMetadata as $value) {
            if (ctype_digit($value)) {
                $matchingCategories = $activeCategories->filter(
                    static fn (Category $category): bool => $category->id === (int) $value
                );
            } else {
                $normalizedValue = mb_strtolower($value);
                $matchingCategories = $activeCategories->filter(
                    // An unqualified "AI" label can refer to any subject. Only trust the numeric XXX ID.
                    static fn (Category $category): bool => $category->id !== Category::XXX_AI && mb_strtolower($category->title) === $normalizedValue
                );
            }

            if ($matchingCategories->count() !== 1) {
                return null;
            }

            $resolvedCategoryIds[] = (int) $matchingCategories->first()->id;
        }

        $resolvedCategoryIds = array_values(array_unique($resolvedCategoryIds));

        return count($resolvedCategoryIds) === 1 ? $resolvedCategoryIds[0] : null;
    }

    /**
     * Insert the NZB details into the database.
     *
     * @throws \Exception
     */
    protected function insertNZB(mixed $nzbDetails): NzbImportStatus
    {
        if ($this->relGuid === '') {
            $this->relGuid = Str::uuid()->toString();
        }

        // Remove part count from subject.
        $partLess = preg_replace('/(\(\d+\/\d+\))*$/', 'yEnc', $nzbDetails['subject']);
        // Remove added yEnc from above and anything after.
        $subject = mb_convert_encoding(trim(preg_replace('/yEnc.*$/i', 'yEnc', $partLess)), 'UTF-8', mb_list_encodings());

        $renamed = 0;
        $cleanedMeta = null;
        if ($nzbDetails['useFName'] !== '') {
            $cleanName = $nzbDetails['useFName'];
            $renamed = 1;
        } else {
            $cleanedMeta = $this->releaseCleaner->releaseCleaner($subject, $nzbDetails['from'], $nzbDetails['groupName']);
            if (\is_array($cleanedMeta)) {
                $cleanName = $cleanedMeta['cleansubject'] ?? $subject;
                $renamed = (isset($cleanedMeta['properlynamed']) && $cleanedMeta['properlynamed'] === true) ? 1 : 0;
            } else {
                $cleanName = \is_string($cleanedMeta) ? $cleanedMeta : $subject;
            }
        }

        if (! \is_string($cleanName)) {
            $cleanName = $subject;
        }

        $preIdFromCleaner = 0;
        if (\is_array($cleanedMeta) && isset($cleanedMeta['predb']) && (int) $cleanedMeta['predb'] > 0) {
            $preIdFromCleaner = (int) $cleanedMeta['predb'];
        }

        $predbIdInt = $preIdFromCleaner;
        if ($predbIdInt === 0 && $cleanName !== '') {
            $preMatch = Predb::matchPre($cleanName, $subject);
            if ($preMatch !== false) {
                $cleanName = $preMatch['title'];
                $predbIdInt = (int) $preMatch['predb_id'];
                $renamed = 1;
            }
        }

        $escapedSubject = $subject;
        $escapedFromName = $nzbDetails['from'];
        $escapedSearchName = Utf8::clean($cleanName);
        if ($escapedSearchName === '') {
            $escapedSearchName = $escapedSubject;
        }

        [$dupeCheck, $dupeReason] = $this->releaseDuplicateFinder->findDuplicate(
            $escapedSubject,
            $escapedSearchName,
            $predbIdInt,
            (int) $nzbDetails['totalSize']
        );

        if ($dupeCheck !== null) {
            Log::info('NZB import skipped as duplicate', [
                'reason' => $dupeReason,
                'matched_release_id' => $dupeCheck->id,
                'new_searchname' => $escapedSearchName,
                'existing_searchname' => $dupeCheck->searchname,
                'new_size' => (int) $nzbDetails['totalSize'],
                'existing_size' => (int) $dupeCheck->size,
                'new_fromname' => $escapedFromName,
                'existing_fromname' => $dupeCheck->fromname,
                'new_name' => $escapedSubject,
                'existing_name' => $dupeCheck->name,
            ]);
            $this->echoOut('This release is already in our DB so skipping: '.$subject);

            return NzbImportStatus::Duplicate;
        }

        $categoryId = $this->category->determineImportedCategory(
            $nzbDetails['nzbCategoryId'],
            $nzbDetails['groups_id'],
            $escapedSearchName,
            $escapedFromName,
            (string) $subject,
        );
        if (in_array($categoryId, MiscReview::CATEGORIES, true) && ! empty($nzbDetails['fileNames'])) {
            $categoryId = MiscReview::inspect($this->category->getPipeline(), $escapedSearchName,
                $nzbDetails['groups_id'], null, $nzbDetails['fileNames'], (string) $subject, (string) $escapedFromName)->category ?? $categoryId;
        }

        $relID = Release::insertRelease(
            [
                'name' => $escapedSubject,
                'searchname' => $escapedSearchName,
                'totalpart' => $nzbDetails['totalFiles'],
                'groups_id' => $nzbDetails['groups_id'],
                'guid' => $this->relGuid,
                'postdate' => $nzbDetails['postDate'],
                'fromname' => $escapedFromName,
                'size' => $nzbDetails['totalSize'],
                'categories_id' => $categoryId,
                'isrenamed' => $renamed,
                'iscategorized' => 1,
                'predb_id' => $predbIdInt,
                'nzbstatus' => NzbService::NZB_ADDED,
            ]
        );

        if (! is_int($relID) || $relID <= 0) {
            $this->echoOut('ERROR: Problem inserting: '.$subject);

            return NzbImportStatus::Failed;
        }

        $this->relId = (int) $relID;

        return NzbImportStatus::Inserted;
    }

    protected function normalizeGroupName(\SimpleXMLElement|string $group): string
    {
        return trim((string) $group);
    }

    /**
     * Get all groups in the DB.
     */
    protected function getAllGroups(): bool
    {
        $this->allGroups = [];
        $groups = UsenetGroup::query()->get(['id', 'name']);

        if ($groups instanceof \Traversable) {
            foreach ($groups as $group) {
                $this->allGroups[$group['name']] = $group['id'];
            }
        }

        if (\count($this->allGroups) === 0) {
            $this->echoOut('You have no groups in your database!');

            return false;
        }

        return true;
    }

    /**
     * Echo message to browser or CLI.
     */
    protected function echoOut(string $message): void
    {
        if ($this->browser) {
            $this->retVal .= $message.'<br />';
        } elseif ($this->echoCLI) {
            cli()->notice($message);
        }
    }
}
