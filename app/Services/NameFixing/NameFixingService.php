<?php

declare(strict_types=1);

namespace App\Services\NameFixing;

use App\Facades\Search;
use App\Services\Categorization\ReleaseContent;
use App\Services\Crc\CrcCandidateSelector;
use App\Services\Crc\CrcEvidence;
use App\Services\NameFixing\Data\ReleaseIdentity;
use App\Services\NameFixing\Extractors\FileNameExtractor;
use App\Services\NameFixing\Extractors\NfoNameExtractor;
use App\Services\NameFixing\Patterns\GamePatterns;
use App\Services\NNTP\NNTPService;
use App\Services\Nzb\NzbContentsService;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Main service for name fixing operations.
 *
 * Orchestrates the various name fixing sources (NFO, Files, CRC, SRR, etc.)
 * and handles the overall processing flow.
 */
class NameFixingService
{
    // Constants for name fixing status
    public const PROC_NFO_NONE = 0;

    public const PROC_NFO_DONE = 1;

    public const PROC_FILES_NONE = 0;

    public const PROC_FILES_DONE = 1;

    public const PROC_PAR2_NONE = 0;

    public const PROC_PAR2_DONE = 1;

    public const PROC_UID_NONE = 0;

    public const PROC_UID_DONE = 1;

    public const PROC_HASH16K_NONE = 0;

    public const PROC_HASH16K_DONE = 1;

    public const PROC_SRR_NONE = 0;

    public const PROC_SRR_DONE = 1;

    public const PROC_CRC_NONE = 0;

    public const PROC_CRC_DONE = 1;

    // Constants for overall rename status
    public const IS_RENAMED_NONE = 0;

    public const IS_RENAMED_DONE = 1;

    protected ReleaseUpdateService $updateService;

    protected NameCheckerService $checkerService;

    protected NfoNameExtractor $nfoExtractor;

    protected FileNameExtractor $fileExtractor;

    protected FileNameCleaner $fileNameCleaner;

    protected FilePrioritizer $filePrioritizer;

    protected PredbMatchSelector $predbMatchSelector;

    protected NameFixingQueryService $queries;

    protected DonorMatchSelector $donorMatchSelector;

    protected Sdx264XxxNameResolver $sdx264XxxNameResolver;

    protected PredbMatchGuard $predbMatchGuard;

    /**
     * @var array<string, array<int, array<string, mixed>|object>>
     */
    protected array $predbMatchCache = [];

    protected bool $echoOutput;

    public function __construct(
        ?ReleaseUpdateService $updateService = null,
        ?NameCheckerService $checkerService = null,
        ?NfoNameExtractor $nfoExtractor = null,
        ?FileNameExtractor $fileExtractor = null,
        ?FileNameCleaner $fileNameCleaner = null,
        ?FilePrioritizer $filePrioritizer = null,
        ?PredbMatchSelector $predbMatchSelector = null,
        ?NameFixingQueryService $queries = null,
        ?DonorMatchSelector $donorMatchSelector = null,
        ?Sdx264XxxNameResolver $sdx264XxxNameResolver = null,
        ?PredbMatchGuard $predbMatchGuard = null
    ) {
        $this->updateService = $updateService ?? new ReleaseUpdateService;
        $this->checkerService = $checkerService ?? new NameCheckerService;
        $this->nfoExtractor = $nfoExtractor ?? new NfoNameExtractor;
        $this->fileExtractor = $fileExtractor ?? new FileNameExtractor;
        $this->fileNameCleaner = $fileNameCleaner ?? new FileNameCleaner;
        $this->filePrioritizer = $filePrioritizer ?? new FilePrioritizer;
        $this->predbMatchGuard = $predbMatchGuard ?? new PredbMatchGuard;
        $this->predbMatchSelector = $predbMatchSelector ?? new PredbMatchSelector($this->fileNameCleaner, $this->predbMatchGuard);
        $this->queries = $queries ?? new NameFixingQueryService;
        $this->donorMatchSelector = $donorMatchSelector ?? new DonorMatchSelector;
        $this->sdx264XxxNameResolver = $sdx264XxxNameResolver ?? app(Sdx264XxxNameResolver::class);
        $this->echoOutput = config('nntmux.echocli');
    }

    /**
     * Fix names using NFO content.
     */
    public function fixNamesWithNfo(int $time, bool $echo, int $cats, bool $nameStatus, bool $show): void
    {
        $this->echoStartMessage($time, '.nfo files');
        $preIdOnly = $cats === 3;

        foreach ($this->queries->candidateBatches(NameFixingQueryService::SOURCE_NFO, $time, $cats) as $releases) {
            $nfos = $this->queries->groupByReleaseId($this->queries->nfoRows($this->releaseIds($releases)));

            foreach ($releases as $release) {
                $this->updateService->incrementChecked();
                $this->updateService->reset();
                $nfo = $nfos[(int) $release->releases_id][0] ?? null;
                if ($nfo === null) {
                    continue;
                }
                $this->matchNfo($release, $nfo, $echo, $nameStatus, $show, $preIdOnly);

                if (! $this->updateService->matched) {
                    $this->markProcessed($echo, $nameStatus, NameFixSource::Nfo, $release);
                }

                $this->echoRenamed($show);
            }
        }

        $this->echoFoundCount($echo, ' NFO\'s');
    }

    private function matchNfo(object $release, object $nfo, bool $persist, bool $nameStatus, bool $show, bool $preIdOnly): void
    {
        $type = 'NFO, ';
        $release->textstring = (string) ($nfo->textstring ?? '');
        if (preg_match('/^=newz\[NZB\]=\w+/', $release->textstring)) {
            return;
        }

        $nfoResult = $this->nfoExtractor->extractFromNfo($release->textstring);
        if ($nfoResult !== null) {
            $this->updateService->updateRelease(
                $release,
                $nfoResult->newName,
                'nfoCheck: '.$nfoResult->method,
                $persist,
                $type,
                $nameStatus,
                $show
            );
        }

        if (! $this->updateService->matched) {
            $this->checkWithPatternMatchers($release, $persist, $type, $nameStatus, $show, $preIdOnly);
        }

    }

    /**
     * Fix names using file names.
     */
    public function fixNamesWithFiles(int $time, bool $echo, int $cats, bool $nameStatus, bool $show): void
    {
        $this->echoStartMessage($time, 'file names');

        foreach ($this->queries->candidateBatches(NameFixingQueryService::SOURCE_FILES, $time, $cats) as $releases) {
            $files = $this->queries->groupByReleaseId($this->queries->fileRows($this->releaseIds($releases)));

            foreach ($releases as $release) {
                $this->updateService->incrementChecked();
                $this->updateService->reset();
                $this->processFileCandidates($release, $files[(int) $release->releases_id] ?? [], $echo, $nameStatus, $show);
                if (! $this->updateService->matched) {
                    $this->markProcessed($echo, $nameStatus, NameFixSource::Files, $release);
                }
                $this->echoRenamed($show);
            }
        }

        $this->echoFoundCount($echo, ' files');
    }

    /**
     * Fix names using SRR files.
     */
    public function fixNamesWithSrr(int $time, bool $echo, int $cats, bool $nameStatus, bool $show): void
    {
        $this->echoStartMessage($time, 'SRR file names');

        foreach ($this->queries->candidateBatches(NameFixingQueryService::SOURCE_SRR, $time, $cats) as $releases) {
            $files = $this->queries->groupByReleaseId(
                $this->queries->fileRows($this->releaseIds($releases), NameFixingQueryService::SOURCE_SRR)
            );

            foreach ($releases as $release) {
                $this->updateService->reset();
                $this->updateService->incrementChecked();

                $this->matchSrr($release, $files[(int) $release->releases_id] ?? [], $echo, $nameStatus, $show);

                if (! $this->updateService->matched) {
                    $this->markProcessed($echo, $nameStatus, NameFixSource::Srr, $release);
                }

                $this->echoRenamed($show);
            }
        }

        $this->echoFoundCount($echo, ' files');
    }

    /**
     * Fix names using CRC32 hashes.
     */
    public function fixNamesWithCrc(int $time, bool $echo, int $cats, bool $nameStatus, bool $show): void
    {
        $this->echoStartMessage($time, 'CRC32');
        foreach ($this->queries->candidateBatches(NameFixingQueryService::SOURCE_CRC, $time, $cats) as $releases) {
            $files = $this->queries->groupByReleaseId(
                $this->queries->fileRows($this->releaseIds($releases), NameFixingQueryService::SOURCE_CRC)
            );
            $crcs = $this->distinctValues($files, 'crc32');
            $donors = $this->queries->crcDonors($crcs);

            foreach ($releases as $release) {
                $this->updateService->reset();
                $this->updateService->incrementChecked();
                if (! $this->applyCrcFiles(
                    $release,
                    $files[(int) $release->releases_id] ?? [],
                    $donors,
                    $echo,
                    $show
                )) {
                    $this->markProcessed($echo, $nameStatus, NameFixSource::Crc, $release);
                }

                $this->echoRenamed($show);
            }
        }

        $this->echoFoundCount($echo, ' crc32\'s');
    }

    /**
     * Fix names using Media info unique IDs.
     */
    public function fixNamesWithMedia(int $time, bool $echo, int $cats, bool $nameStatus, bool $show): void
    {
        $this->echoStartMessage($time, 'mediainfo Unique_IDs');

        foreach ($this->queries->candidateBatches(NameFixingQueryService::SOURCE_UID, $time, $cats) as $releases) {
            $media = $this->queries->groupByReleaseId($this->queries->mediaRows($this->releaseIds($releases)));
            $uids = $this->distinctValues($media, 'uid');
            $donors = $this->queries->uidDonors($uids);

            foreach ($releases as $release) {
                $this->updateService->reset();
                $this->updateService->incrementChecked();

                $this->matchDonors($release, $media[(int) $release->releases_id] ?? [], $donors, NameFixSource::Uid, $echo, $nameStatus, $show);

                if (! $this->updateService->matched) {
                    $this->markProcessed($echo, $nameStatus, NameFixSource::Uid, $release);
                }

                $this->echoRenamed($show);
            }
        }

        $this->echoFoundCount($echo, ' UID\'s');
    }

    /**
     * Fix names using PAR2 hash_16K.
     */
    public function fixNamesWithParHash(int $time, bool $echo, int $cats, bool $nameStatus, bool $show): void
    {
        $this->echoStartMessage($time, 'PAR2 hash_16K');

        foreach ($this->queries->candidateBatches(NameFixingQueryService::SOURCE_HASH, $time, $cats) as $releases) {
            $hashes = $this->queries->groupByReleaseId($this->queries->hashRows($this->releaseIds($releases)));
            $hashValues = $this->distinctValues($hashes, 'hash');
            $donors = $this->queries->hashDonors($hashValues);

            foreach ($releases as $release) {
                $this->updateService->reset();
                $this->updateService->incrementChecked();

                $this->matchDonors($release, $hashes[(int) $release->releases_id] ?? [], $donors, NameFixSource::Hash, $echo, $nameStatus, $show);

                if (! $this->updateService->matched) {
                    $this->markProcessed($echo, $nameStatus, NameFixSource::Hash, $release);
                }

                $this->echoRenamed($show);
            }
        }

        $this->echoFoundCount($echo, ' hashes');
    }

    /**
     * Check with pattern matchers (TV, Movie, Game, App).
     */
    protected function checkWithPatternMatchers(object $release, bool $persist, string $type, bool $nameStatus, bool $show, bool $preId): void
    {
        // Check for PreDB match first
        $preDbMatch = $this->updateService->checkPreDbMatch($release, $release->textstring);
        if ($preDbMatch !== null) {
            $this->updateService->updateRelease(
                $release,
                $preDbMatch['title'],
                'preDB: Match',
                $persist,
                $type,
                $nameStatus,
                $show,
                $preDbMatch['id'],
                canonicalTitle: (string) $preDbMatch['title'],
            );

            return;
        }

        if ($preId) {
            return;
        }

        // Try pattern checkers
        $result = $this->checkerService->check($release, $release->textstring);
        if ($result !== null) {
            $this->updateService->updateRelease(
                $release,
                $result->newName,
                $result->getFormattedMethod(),
                $persist,
                $type,
                $nameStatus,
                $show
            );
        }
    }

    /**
     * Check SRR file for release name.
     */
    protected function srrNameCheck(object $release, bool $persist, string $type, bool $nameStatus, bool $show): bool
    {
        $extractedName = null;

        if (preg_match('/^(.+)\.srr$/i', $release->textstring, $hit)) {
            $extractedName = $hit[1];
        } elseif (preg_match('/^(.+)\.srs$/i', $release->textstring, $hit)) {
            $extractedName = $hit[1];
        }

        if ($extractedName !== null) {
            if (preg_match('/[\\\\\/]([^\\\\\/]+)$/', $extractedName, $pathMatch)) {
                $extractedName = $pathMatch[1];
            }

            if (preg_match(ReleaseUpdateService::PREDB_REGEX, $extractedName)) {
                $this->updateService->updateRelease(
                    $release,
                    $extractedName,
                    'fileCheck: SRR extension',
                    $persist,
                    $type,
                    $nameStatus,
                    $show
                );

                return $this->updateService->matched;
            }
        }

        return false;
    }

    /**
     * Check PreDB for filename matches.
     */
    protected function preDbFileCheck(object $release, bool $persist, string $type, bool $nameStatus, bool $show): bool
    {
        $fileName = $this->fileNameCleaner->cleanForMatching($release->textstring);

        if (empty($fileName)) {
            return false;
        }

        $bestMatch = $this->findBestPredbMatch($fileName, $release->textstring, $release);
        if ($bestMatch !== null) {
            if (strcasecmp((string) ($bestMatch['title'] ?? ''), (string) $release->searchname) === 0) {
                if (! $persist) {
                    $this->updateService->matched = true;

                    return true;
                }

                $this->updateService->attachPredbId(
                    (int) $release->releases_id,
                    (int) ($bestMatch['id'] ?? 0),
                    ReleaseIdentity::fromRelease($release),
                    isset($bestMatch['title']) ? (string) $bestMatch['title'] : null,
                );

                return $this->updateService->matched;
            }

            $this->updateService->updateRelease(
                $release,
                $bestMatch['title'] ?? '',
                'PreDb: Filename match',
                $persist,
                $type,
                $nameStatus,
                $show,
                $bestMatch['id'] ?? null,
                canonicalTitle: isset($bestMatch['title']) ? (string) $bestMatch['title'] : null,
            );

            return $this->updateService->matched;
        }

        return false;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function findBestPredbMatch(string $fileName, string $original, object $release): ?array
    {
        // Only cache backend hits. The same stem can name both a movie and a game.
        if (count($this->predbMatchCache) >= 500) {
            $this->predbMatchCache = [];
        }

        $hits = $this->predbMatchCache[$fileName] ??= array_slice(Search::searchPredb($fileName), 0, 50);

        $current = (string) $release->searchname;
        $preserveScene = GamePatterns::isPcGame($current) && preg_match(GamePatterns::PC_SUFFIX, $current);

        return $this->predbMatchSelector->selectBestMatch(
            $fileName, $hits, $original, (string) ($release->name ?? ''),
            fn (array $hit): bool => (int) ($hit['id'] ?? 0) > 0
                && (! $preserveScene || strcasecmp((string) $hit['title'], $current) === 0)
                && ! $this->exceedsPredbFanout($hit),
        );
    }

    /**
     * A fuzzy match is refused once its PreDB row already names too many releases;
     * that is a generic filename pulling unrelated releases onto one title.
     *
     * @param  array<string, mixed>|null  $match
     */
    protected function exceedsPredbFanout(?array $match): bool
    {
        if ($match === null || ! $this->predbMatchGuard->exceedsReleaseFanout((int) ($match['id'] ?? 0))) {
            return false;
        }

        Log::debug('PreDB match refused: row already linked to too many releases', [
            'predb_id' => (int) ($match['id'] ?? 0),
            'source' => (string) ($match['source'] ?? ''),
            'max_releases' => $this->predbMatchGuard->maxReleasesPerPre(),
        ]);

        return true;
    }

    /**
     * @param  list<object>  $releases
     * @return list<int>
     */
    protected function releaseIds(array $releases): array
    {
        return array_values(array_map(
            static fn (object $release): int => (int) $release->releases_id,
            $releases
        ));
    }

    /**
     * @param  array<int, list<object>>  $groupedRows
     * @return list<string>
     */
    protected function distinctValues(array $groupedRows, string $column): array
    {
        $values = [];

        foreach ($groupedRows as $rows) {
            foreach ($rows as $row) {
                $value = (string) ($row->{$column} ?? '');
                if ($value !== '') {
                    $values[$value] = $value;
                }
            }
        }

        return array_values($values);
    }

    /**
     * @param  list<object>  $rows
     * @param  array<string, list<object>>  $donors
     */
    private function matchDonors(object $release, array $rows, array $donors, NameFixSource $source, bool $persist, bool $nameStatus, bool $show): void
    {
        $uid = $source === NameFixSource::Uid;
        foreach ($rows as $row) {
            $key = (string) ($uid ? $row->uid : $row->hash);
            if ($key !== '' && $this->applyDonorMatch(
                $release, $donors[$key] ?? [], $uid ? 10 : 5,
                $uid ? 'uidCheck: Unique_ID' : 'hashCheck: PAR2 hash_16K',
                $uid ? 'UID, ' : 'PAR2 hash, ', $persist, $nameStatus, $show
            )) {
                break;
            }
        }
    }

    /** @param list<object> $files */
    private function matchSrr(object $release, array $files, bool $persist, bool $nameStatus, bool $show): void
    {
        foreach ($files as $file) {
            $candidate = clone $release;
            $candidate->textstring = (string) $file->textstring;
            if ($this->srrNameCheck($candidate, $persist, 'SRR, ', $nameStatus, $show)) {
                break;
            }
        }
    }

    /**
     * @param  list<object>  $donors
     */
    protected function applyDonorMatch(
        object $release,
        array $donors,
        int $tolerancePercent,
        string $method,
        string $type,
        bool $persist,
        bool $nameStatus,
        bool $show
    ): bool {
        $donor = $this->donorMatchSelector->select($donors, (int) $release->relsize, $tolerancePercent);
        if ($donor === null) {
            return false;
        }

        if (strcasecmp((string) $donor->searchname, (string) $release->searchname) === 0) {
            if (! $persist) {
                $this->updateService->matched = (int) $donor->predb_id > 0;

                return $this->updateService->matched;
            }

            $this->updateService->attachPredbId(
                (int) $release->releases_id,
                (int) $donor->predb_id,
                ReleaseIdentity::fromRelease($release),
            );

            return $this->updateService->matched;
        }

        $this->updateService->updateRelease(
            $release,
            (string) $donor->searchname,
            $method,
            $persist,
            $type,
            $nameStatus,
            $show,
            (int) $donor->predb_id
        );

        return $this->updateService->matched;
    }

    /**
     * Resolve all file evidence before allowing a single mutation.
     *
     * @param  list<object>  $files
     * @param  array<string, list<object>>  $donors
     */
    protected function applyCrcFiles(
        object $release,
        array $files,
        array $donors,
        bool $persist,
        bool $show
    ): bool {
        $selector = new CrcCandidateSelector;
        $resolved = null;
        foreach ($files as $file) {
            $evidence = CrcEvidence::fromArray([
                'crc32' => $file->crc32 ?? null,
                'size' => $file->filesize ?? null,
                'name' => $file->textstring ?? '',
                'checksum_scope' => 'whole_file',
            ]);
            if ($evidence === null) {
                continue;
            }
            $rows = array_values(array_filter(
                $donors[$evidence->crcHash] ?? [],
                static fn (object $row): bool => ! isset($row->releases_id)
                    || (int) $row->releases_id !== (int) $release->releases_id
            ));
            if ($rows === []) {
                continue;
            }
            $selected = $selector->select($rows, $evidence, (int) ($release->relsize ?? 0));
            if ($selected === null) {
                return false;
            }
            if ($resolved !== null && (
                (int) $resolved->predb_id !== (int) $selected->predb_id
                || strcasecmp((string) ($resolved->title ?? $resolved->searchname), (string) ($selected->title ?? $selected->searchname)) !== 0
            )) {
                return false;
            }
            $resolved = $selected;
        }

        if ($resolved === null) {
            return false;
        }

        return $this->updateService->applyCrcMatch(
            $release,
            (string) ($resolved->title ?? $resolved->searchname),
            (int) $resolved->predb_id,
            $persist,
            $show
        );
    }

    /**
     * @param  list<object>  $files
     */
    protected function processFileCandidates(
        object $release,
        array $files,
        bool $persist,
        bool $nameStatus,
        bool $show
    ): void {
        $filenames = array_values(array_unique(array_map(
            static fn (object $file): string => (string) $file->textstring,
            $files
        )));
        $prioritized = $this->filePrioritizer->prioritizeForMatching(ReleaseContent::identityFiles($filenames));

        foreach ($prioritized as $filename) {
            $candidate = clone $release;
            $candidate->textstring = $filename;
            $fileResult = $this->fileExtractor->extractFromFile($filename);

            if ($fileResult !== null) {
                $this->updateService->updateRelease(
                    $candidate,
                    $fileResult->newName,
                    'fileCheck: '.$fileResult->method,
                    $persist,
                    'Filenames, ',
                    $nameStatus,
                    $show
                );
            }

            if (! $this->updateService->matched) {
                $this->preDbFileCheck($candidate, $persist, 'Filenames, ', $nameStatus, $show);
            }

            if ($this->updateService->matched) {
                break;
            }
        }

    }

    protected function markProcessed(bool $persist, bool $nameStatus, NameFixSource $source, object $release): void
    {
        if ($persist && $nameStatus) {
            $this->updateService->markSourcesProcessed(ReleaseIdentity::fromRelease($release), [$source]);
        }
    }

    /**
     * Echo start message.
     */
    protected function echoStartMessage(int $time, string $type): void
    {
        cli()->info(
            sprintf(
                'Fixing search names %s using %s.',
                ($time === 1 ? 'in the past 6 hours' : 'since the beginning'),
                $type
            )
        );
    }

    /**
     * Echo found count.
     */
    protected function echoFoundCount(bool $echo, string $type): void
    {
        $stats = $this->updateService->getStats();
        if ($echo === true) {
            cli()->info(
                PHP_EOL.
                number_format($stats['fixed']).
                ' releases have had their names changed out of: '.
                number_format($stats['checked']).
                $type.'.'
            );
        } else {
            cli()->info(
                PHP_EOL.
                number_format($stats['fixed']).
                ' releases could have their names changed. '.
                number_format($stats['checked']).
                $type.' were checked.'
            );
        }
    }

    /**
     * Echo renamed progress.
     */
    protected function echoRenamed(bool $show): void
    {
        $stats = $this->updateService->getStats();

        // Show milestone message every 500 releases
        if ($stats['checked'] % 500 === 0 && $stats['checked'] > 0) {
            cli()->alternate(PHP_EOL.number_format($stats['checked']).' files processed.'.PHP_EOL);
        }

        // Show progress at meaningful intervals to reduce tmux pane clutter
        if ($show && $stats['checked'] % 100 === 0) {
            cli()->info('Renamed: '.number_format($stats['fixed']).' | Processed: '.number_format($stats['checked']));
        }
    }

    /**
     * Process one GUID-partitioned release batch using all standard name sources.
     *
     * @param  null|callable(object): ?bool  $par2Processor
     * @return array{checked: int, fixed: int}
     */
    public function processStandardBatch(
        string $leftGuid,
        int $limit,
        bool $show,
        ?callable $par2Processor = null
    ): array {
        $releases = $this->queries->standardCandidateBatch($leftGuid, $limit);
        if ($releases === []) {
            return ['checked' => 0, 'fixed' => 0];
        }

        $pending = [];
        $sources = [
            NameFixSource::Uid, NameFixSource::Crc, NameFixSource::Srr,
            NameFixSource::Hash, NameFixSource::Nfo, NameFixSource::Files,
        ];
        foreach ($releases as $release) {
            $id = (int) $release->releases_id;
            foreach ($sources as $source) {
                if ($source->pending($release)) {
                    $pending[$source->value][$id] = $id;
                }
            }
        }

        $ids = static fn (NameFixSource $source): array => array_values($pending[$source->value] ?? []);
        $fileIds = array_values(array_unique([...$ids(NameFixSource::Files), ...$ids(NameFixSource::Srr), ...$ids(NameFixSource::Crc)]));
        $nfos = $this->queries->groupByReleaseId($this->queries->nfoRows($ids(NameFixSource::Nfo)));
        $files = $this->queries->groupByReleaseId($this->queries->fileRows($fileIds));
        $media = $this->queries->groupByReleaseId($this->queries->mediaRows($ids(NameFixSource::Uid)));
        $hashes = $this->queries->groupByReleaseId($this->queries->hashRows($ids(NameFixSource::Hash)));
        $uidDonors = $this->queries->uidDonors($this->distinctValues($media, 'uid'));
        $crcFiles = array_intersect_key($files, $pending[NameFixSource::Crc->value] ?? []);
        $crcDonors = $this->queries->crcDonors($this->distinctValues($crcFiles, 'crc32'));
        $hashDonors = $this->queries->hashDonors($this->distinctValues($hashes, 'hash'));
        $fixedBefore = $this->updateService->fixed;

        foreach ($releases as $release) {
            $this->updateService->incrementChecked();
            $this->updateService->reset();
            $id = (int) $release->releases_id;
            $identity = ReleaseIdentity::fromRelease($release);
            $misses = [];

            foreach ($sources as $source) {
                if (! isset($pending[$source->value][$id])) {
                    continue;
                }

                switch ($source) {
                    case NameFixSource::Uid:
                        $this->matchDonors($release, $media[$id] ?? [], $uidDonors, $source, true, true, $show);
                        if (! $this->updateService->matched) {
                            $this->matchMovieNames($release, $media[$id] ?? [], true, true, $show);
                        }
                        break;
                    case NameFixSource::Crc:
                        $this->applyCrcFiles($release, $crcFiles[$id] ?? [], $crcDonors, true, $show);
                        break;
                    case NameFixSource::Srr:
                        $this->matchSrr($release, $files[$id] ?? [], true, true, $show);
                        break;
                    case NameFixSource::Hash:
                        $this->matchDonors($release, $hashes[$id] ?? [], $hashDonors, $source, true, true, $show);
                        break;
                    case NameFixSource::Nfo:
                        if (! isset($nfos[$id][0])) {
                            continue 2;
                        }
                        $this->matchNfo($release, $nfos[$id][0], true, true, $show, false);
                        break;
                    case NameFixSource::Files:
                        $this->processFileCandidates($release, $files[$id] ?? [], true, true, $show);
                        break;
                }
                if ($this->updateService->matched) {
                    continue 2;
                }
                $misses[] = $source;
            }

            // PAR2 is last because it needs NNTP. Null leaves only this source pending.
            if (NameFixSource::Par2->pending($release) && $par2Processor !== null) {
                $result = $par2Processor($release);
                if ($result === true) {
                    $this->updateService->fixed++;

                    continue;
                }
                if ($result === false) {
                    $misses[] = NameFixSource::Par2;
                }
            }

            if ($misses !== []) {
                $this->updateService->markSourcesProcessed($identity, $misses);
            }
        }

        return [
            'checked' => count($releases),
            'fixed' => $this->updateService->fixed - $fixedBefore,
        ];
    }

    /**
     * Match one PreDB title against indexed release candidates.
     */
    public function matchPredbFulltext(object $pre, bool $show = false): int
    {
        $title = (string) ($pre->title ?? '');
        if (strlen($title) < 15 || ! preg_match('/([\w()]+[\s._-]){2,}[\w()]+-\w+/u', $title)) {
            return 0;
        }

        if (! Search::isAvailable()) {
            throw new RuntimeException('The configured search backend is unavailable for PreDB matching.');
        }

        $searchResults = Search::searchReleases(['name' => $title, 'searchname' => $title], 21);
        $candidateIds = [];
        foreach ($searchResults as $key => $value) {
            $candidateId = is_numeric($value) ? (int) $value : (is_numeric($key) ? (int) $key : 0);
            if ($candidateId > 0) {
                $candidateIds[$candidateId] = $candidateId;
            }
        }

        $matches = $this->queries->confirmPredbCandidates(array_values($candidateIds), $title);
        if (count($matches) >= 16) {
            return -1;
        }

        $matching = 0;
        foreach ($matches as $release) {
            $this->updateService->reset();
            if (strcasecmp($title, (string) $release->searchname) === 0) {
                $this->updateService->attachPredbId((int) $release->releases_id, (int) $pre->predb_id, ReleaseIdentity::fromRelease($release), $title);
            } else {
                $this->updateService->updateRelease(
                    $release,
                    $title,
                    'Title Match source: '.(string) ($pre->source ?? ''),
                    true,
                    'PreDB FT Exact, ',
                    true,
                    $show,
                    (int) $pre->predb_id,
                    canonicalTitle: $title,
                );
            }

            if ($this->updateService->matched) {
                $matching++;
            }
        }

        return $matching;
    }

    /**
     * Get the update service.
     */
    public function getUpdateService(): ReleaseUpdateService
    {
        return $this->updateService;
    }

    /**
     * Get the checker service.
     */
    public function getCheckerService(): NameCheckerService
    {
        return $this->checkerService;
    }

    /**
     * Fix names using PAR2 files (requires NNTP connection).
     */
    public function fixNamesWithPar2(int $time, bool $echo, int $cats, bool $nameStatus, bool $show, NNTPService $nntp): void
    {
        $this->echoStartMessage($time, 'par2 files');

        $nzbContentsService = app(NzbContentsService::class);
        $nzbContentsService->setNntp($nntp);
        foreach ($this->queries->candidateBatches(NameFixingQueryService::SOURCE_PAR2, $time, $cats) as $releases) {
            foreach ($releases as $release) {
                if ($echo && $nameStatus) {
                    $matched = $nzbContentsService->lookupPar2($release->guid, $release->releases_id, $release->groups_id, (int) $show);
                    if ($matched === true) {
                        $this->updateService->fixed++;
                    } elseif ($matched === false) {
                        $this->markProcessed($echo, $nameStatus, NameFixSource::Par2, $release);
                    }
                }

                $this->updateService->incrementChecked();
                $this->echoRenamed($show);
            }
        }

        $this->echoFoundCount($echo, ' files');
    }

    /**
     * Fix supported XXX release names using search and file names.
     */
    public function fixXXXNamesWithFiles(int $time, bool $echo, int $cats, bool $nameStatus, bool $show): void
    {
        $this->echoStartMessage($time, 'file names');
        $type = 'Filenames, ';

        foreach ($this->queries->candidateBatches(NameFixingQueryService::SOURCE_XXX, $time, $cats) as $releases) {
            $files = $this->queries->groupByReleaseId(
                $this->queries->fileRows($this->releaseIds($releases), NameFixingQueryService::SOURCE_XXX)
            );

            foreach ($releases as $release) {
                $this->updateService->reset();
                $this->updateService->incrementChecked();

                $candidateNames = [(string) $release->searchname];
                foreach ($files[(int) $release->releases_id] ?? [] as $file) {
                    $candidateNames[] = (string) $file->textstring;
                }

                foreach (array_unique(array_filter($candidateNames)) as $candidateName) {
                    $candidate = clone $release;
                    $candidate->textstring = $candidateName;
                    if ($this->xxxNameCheck($candidate, $echo, $type, $nameStatus, $show)) {
                        break;
                    }
                }

                if (! $this->updateService->matched) {
                    $this->markProcessed($echo, $nameStatus, NameFixSource::Xxx, $release);
                }

                $this->echoRenamed($show);
            }
        }

        $this->echoFoundCount($echo, ' files');
    }

    /**
     * Fix release names using mediainfo movie_name.
     */
    public function fixNamesWithMediaMovieName(int $time, bool $echo, int $cats, bool $nameStatus, bool $show): void
    {
        $this->echoStartMessage($time, 'Mediainfo movie_name');

        foreach ($this->queries->candidateBatches(NameFixingQueryService::SOURCE_MEDIA_MOVIE, $time, $cats) as $releases) {
            $media = $this->queries->groupByReleaseId($this->queries->mediaRows($this->releaseIds($releases)));

            foreach ($releases as $release) {
                $this->updateService->incrementChecked();
                $this->updateService->reset();

                $this->matchMovieNames($release, $media[(int) $release->releases_id] ?? [], $echo, $nameStatus, $show);

                if (! $this->updateService->matched) {
                    $this->markProcessed($echo, $nameStatus, NameFixSource::MediaMovie, $release);
                }

                $this->echoRenamed($show);
            }
        }

        $this->echoFoundCount($echo, ' MediaInfo\'s');
    }

    /** @param list<object> $media */
    private function matchMovieNames(object $release, array $media, bool $persist, bool $nameStatus, bool $show): void
    {
        $type = 'Mediainfo, ';
        foreach ($media as $row) {
            if (empty($row->movie_name)) {
                continue;
            }

            $candidate = clone $release;
            $candidate->movie_name = $row->movie_name;
            $candidate->file_name = $row->file_name;
            if ($this->mediaMovieNameCheck($candidate, $persist, $type, $nameStatus, $show)) {
                break;
            }
        }

    }

    /**
     * Check for XXX release name.
     */
    protected function xxxNameCheck(object $release, bool $persist, string $type, bool $nameStatus, bool $show): bool
    {
        $sdx264Result = $this->sdx264XxxNameResolver->resolve((string) $release->textstring);
        if ($sdx264Result !== null) {
            $this->updateService->updateRelease(
                $release,
                $sdx264Result->newName,
                $sdx264Result->getFormattedMethod(),
                $persist,
                $type,
                $nameStatus,
                $show,
                $sdx264Result->preDbId
            );

            return $this->updateService->matched;
        }

        if (preg_match('/^.+?SDPORN/i', $release->textstring, $hit)) {
            $this->updateService->updateRelease($release, $hit[0], 'fileCheck: XXX SDPORN', $persist, $type, $nameStatus, $show);

            return $this->updateService->matched;
        }

        return false;
    }

    /**
     * Check mediainfo movie_name for release name.
     */
    protected function mediaMovieNameCheck(object $release, bool $persist, string $type, bool $nameStatus, bool $show): bool
    {
        $newName = '';

        if (! empty($release->movie_name)) {
            if (preg_match(ReleaseUpdateService::PREDB_REGEX, $release->movie_name, $hit)) {
                $newName = $hit[1];
            } elseif (preg_match('/(.+),(\sRMZ\.cr)?$/i', $release->movie_name, $hit)) {
                $newName = $hit[1];
            } else {
                $newName = $release->movie_name;
            }
        }

        if ($newName !== '') {
            $this->updateService->updateRelease($release, $newName, 'MediaInfo: Movie Name', $persist, $type, $nameStatus, $show, $release->predb_id ?? 0);

            return $this->updateService->matched;
        }

        return false;
    }

    /**
     * Check the array using regex for a clean name.
     *
     * @throws \Exception
     */
    public function checkName(object $release, bool $echo, string $type, bool $nameStatus, bool $show, bool $preId = false, bool $markMiss = true): bool
    {
        $this->updateService->reset();
        // Check PreDB first
        $preDbMatch = $this->updateService->checkPreDbMatch($release, $release->textstring);
        if ($preDbMatch !== null) {
            if (strcasecmp((string) $preDbMatch['title'], (string) $release->searchname) === 0) {
                if ($echo) {
                    $this->updateService->attachPredbId((int) $release->releases_id, (int) $preDbMatch['id'], ReleaseIdentity::fromRelease($release), (string) $preDbMatch['title']);
                } else {
                    $this->updateService->matched = true;
                }
            } else {
                $this->updateService->updateRelease($release, $preDbMatch['title'], 'preDB: Match', $echo, $type, $nameStatus, $show, $preDbMatch['id'], canonicalTitle: (string) $preDbMatch['title']);
            }

            return $this->updateService->matched;
        }

        if ($preId) {
            return $this->updateService->matched;
        }

        // Route to appropriate checker based on type
        switch ($type) {
            case 'PAR2, ':
                $result = $this->fileExtractor->extractFromFile($release->textstring);
                if ($result !== null) {
                    $this->updateService->updateRelease($release, $result->newName, 'fileCheck: '.$result->method, $echo, $type, $nameStatus, $show);
                }
                break;

            case 'NFO, ':
                $result = $this->nfoExtractor->extractFromNfo($release->textstring);
                if ($result !== null) {
                    $this->updateService->updateRelease($release, $result->newName, 'nfoCheck: '.$result->method, $echo, $type, $nameStatus, $show);
                }
                break;

            case 'Filenames, ':
                // Try direct file name extraction first (handles NZBSPLIT wrappers)
                if (! $this->updateService->matched) {
                    $result = $this->fileExtractor->extractFromFile($release->textstring);
                    if ($result !== null) {
                        $this->updateService->updateRelease($release, $result->newName, 'fileCheck: '.$result->method, $echo, $type, $nameStatus, $show);
                    }
                }
                // Try PreDB file check
                if (! $this->updateService->matched) {
                    $this->preDbFileCheck($release, $echo, $type, $nameStatus, $show);
                }
                break;

            default:
                // Use pattern checker service
                $result = $this->checkerService->check($release, $release->textstring);
                if ($result !== null) {
                    $this->updateService->updateRelease($release, $result->newName, $result->getFormattedMethod(), $echo, $type, $nameStatus, $show);
                }
        }

        $source = NameFixSource::forType($type);
        if ($markMiss && $source !== null && ! $this->updateService->matched) {
            $this->markProcessed($echo, $nameStatus, $source, $release);
        }

        return $this->updateService->matched;
    }

    /**
     * Match a release filename to a PreDB filename or title.
     *
     * @throws \Exception
     */
    public function matchPreDbFiles(object $release, bool $echo, bool $nameStatus, bool $show): int
    {
        return $this->matchPrioritizedFiles($release, explode('||', $release->filename ?? ''), $echo, $nameStatus, $show);
    }

    /** @param list<string> $files */
    private function matchPrioritizedFiles(object $release, array $files, bool $persist, bool $nameStatus, bool $show): int
    {
        $this->updateService->reset();
        $prioritizedFiles = $this->filePrioritizer->prioritizeForPreDb(ReleaseContent::identityFiles($files));

        foreach ($prioritizedFiles as $fileName) {
            $cleanedFileName = $this->fileNameCleaner->cleanForMatching($fileName);

            if (empty($cleanedFileName) || strlen($cleanedFileName) < 8) {
                continue;
            }

            $bestMatch = $this->findBestPredbMatch($cleanedFileName, $fileName, $release);

            if ($bestMatch !== null) {
                if (strcasecmp((string) $bestMatch['title'], (string) $release->searchname) !== 0) {
                    $this->updateService->updateRelease($release, $bestMatch['title'], 'file matched source: '.($bestMatch['source'] ?? ''), $persist, 'PreDB file match, ', $nameStatus, $show, (int) $bestMatch['id'], canonicalTitle: (string) $bestMatch['title']);
                } elseif ($persist) {
                    $this->updateService->attachPredbId((int) $release->releases_id, (int) $bestMatch['id'], ReleaseIdentity::fromRelease($release), (string) $bestMatch['title']);
                }

                if ($this->updateService->matched || (! $persist && strcasecmp((string) $bestMatch['title'], (string) $release->searchname) === 0)) {
                    return 1;
                }
            }
        }

        return 0;
    }

    /**
     * Check if a release name looks like a season pack (a standalone S01, Season.1 or
     * Complete.Series token and no episode marker).
     */
    public function isSeasonPack(string $name): bool
    {
        return SeasonPackDetector::isSeasonPack($name);
    }

    /**
     * Reset the update service state.
     */
    public function reset(): void
    {
        $this->updateService->reset();
    }

    /**
     * Retrieves releases and their file names to attempt PreDB matches.
     *
     * @param  list<mixed>  $args
     *
     * @throws \Exception
     */
    public function getPreFileNames(array $args = []): void
    {
        $show = isset($args[2]) && $args[2] === 'show';
        $limited = isset($args[1]) && is_numeric($args[1]);
        $requestedLimit = $limited ? max(1, (int) $args[1]) : PHP_INT_MAX;

        cli()->info(PHP_EOL.'Match PreFiles '.($args[1] ?? 'all').' Started at '.now());
        cli()->info('Matching predb filename to cleaned release_files.name.');

        $counter = $counted = 0;
        $timeStart = now();
        $lastId = $limited ? PHP_INT_MAX : $this->queries->highestReleaseId();
        $cursor = $limited ? PHP_INT_MAX : 0;

        while ($counter < $requestedLimit && ($limited || $cursor < $lastId)) {
            $batchLimit = min(NameFixingQueryService::BATCH_SIZE, $requestedLimit - $counter);
            $batch = $this->queries->prefileCandidateBatch($cursor, $batchLimit, $limited, $lastId);
            if ($batch === []) {
                break;
            }

            $files = $this->queries->groupByReleaseId($this->queries->fileRows($this->releaseIds($batch)));
            foreach ($batch as $row) {
                $releaseFiles = $files[(int) $row->releases_id] ?? [];
                usort($releaseFiles, static fn (object $left, object $right): int => strlen((string) $right->textstring) <=> strlen((string) $left->textstring));
                $filenames = array_map(
                    static fn (object $file): string => (string) $file->textstring,
                    $releaseFiles
                );

                if ($this->matchPrioritizedFiles($row, $filenames, true, true, $show) === 1) {
                    $counted++;
                }
                $counter++;
            }

            if (! $show) {
                cli()->info('Processed '.number_format($counter).' releases, matched '.number_format($counted).'.');
            }
            if (count($batch) < $batchLimit) {
                break;
            }
            $cursor = (int) $batch[array_key_last($batch)]->releases_id;
        }

        cli()->info(PHP_EOL.'Matched '.number_format($counted).' releases in '.now()->diffInSeconds($timeStart, true).' seconds.');
    }
}
