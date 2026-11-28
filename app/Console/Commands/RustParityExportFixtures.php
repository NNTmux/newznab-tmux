<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Binaries\BinaryHandler;
use App\Services\CollectionsCleaningService;
use App\Services\RegexService;
use App\Support\SubjectFileCounter;
use Database\Seeders\CollectionRegexesTableSeeder;
use Database\Seeders\ReleaseNamingRegexesTableSeeder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use JsonException;
use ReflectionMethod;
use RuntimeException;

/**
 * Records what the PHP ingest pipeline does for a fixed set of subjects, so the
 * Rust indexer (`rust/`) can be tested against the same answers.
 *
 * Inputs are `cases.json` plus the example subjects the seeded regexes document;
 * outputs are one JSONL file per stage.
 *
 * The export reseeds both regex tables before it runs, so it only works on a
 * throwaway SQLite database and with the array cache (a shared cache could serve
 * regex lists that were stored for a different database). That keeps the output
 * independent of whatever regexes an installation has edited or added.
 */
#[Signature('rust:export-parity-fixtures {--output= : Directory to read cases.json from and write JSONL fixtures to}')]
#[Description('Export PHP ingest results as golden fixtures for the Rust indexer')]
class RustParityExportFixtures extends Command
{
    private const string CASES_FILE = 'cases.json';

    private const string COLLECTION_NAMES = 'collection_names.jsonl';

    private const string SEEDED_COLLECTION_NAMES = 'seeded_collection_names.jsonl';

    private const string COLLECTION_REGEXES = 'collection_regexes.jsonl';

    private const string SEEDED_RELEASE_NAMES = 'seeded_release_names.jsonl';

    private const string RELEASE_NAMING_REGEXES = 'release_naming_regexes.jsonl';

    private const string BINARY_IDENTITY = 'binary_identity.jsonl';

    private const string FILE_COUNTER = 'file_counter.jsonl';

    /**
     * Seeded `group_regex` values that are not a plain `^alt\.binaries\.name$` literal. Each
     * candidate group is checked against the pattern and the first match is used. Rows with no
     * usable group are skipped and counted in the command output.
     *
     * @var array<string, list<string>>
     */
    private const array GROUP_CANDIDATES = [
        '(audiobooks|abooks)' => ['alt.binaries.audiobooks'],
        '^alt\.binaries\.mp3(\.full_albums)?$' => ['alt.binaries.mp3'],
        '^alt\.binaries\.sounds\.(flac|lossless)$' => ['alt.binaries.sounds.flac'],
        '^alt\.binaries\.(cores|ath)$' => ['alt.binaries.cores', 'alt.binaries.ath'],
        '^alt\.binaries\.(multimedia\.|)(anime|cartoons)\.?(highspeed|repost)?$' => ['alt.binaries.multimedia.anime', 'alt.binaries.anime'],
        '^alt\.binaries\.warez(|\.ibm-pc)\.0-day$' => ['alt.binaries.warez.0-day'],
        '^(korea\.binaries\.tv|alt\.binaries\.multimedia\.korean)$' => ['korea.binaries.tv', 'alt.binaries.multimedia.korean'],
        '^(korea\.binaries\.(tv|movies)|alt\.binaries\.multimedia\.korean)$' => ['korea.binaries.movies', 'korea.binaries.tv', 'alt.binaries.multimedia.korean'],
    ];

    public function handle(CollectionsCleaningService $collectionsCleaner): int
    {
        $directory = (string) ($this->option('output') ?: base_path('tests/Fixtures/rust-parity'));

        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->error('This export reseeds the regex tables, so it only runs on a throwaway SQLite database (DB_CONNECTION=sqlite).');

            return self::FAILURE;
        }

        if (config('cache.default') !== 'array') {
            $this->error('This export needs CACHE_STORE=array so cached regex lists from another database are never reused.');

            return self::FAILURE;
        }

        $this->registerSqliteRegexp();
        $this->seedRegexTables();

        $handwritten = $this->loadCases($directory);

        $binaryHandler = new BinaryHandler;
        $identityHash = new ReflectionMethod($binaryHandler, 'identityHash');

        $collectionLines = [];
        $identityLines = [];
        $counterLines = [];

        foreach ($handwritten as $case) {
            $collectionLines[] = $this->collectionLine($collectionsCleaner, $case['subject'], $case['group']);

            $counter = SubjectFileCounter::parse($case['subject']);
            $fileNumber = $counter['filenumber'] ?? 0;
            $header = ['matches' => [1 => $case['subject']], 'From' => $case['from']];
            $identityLines[] = [
                'subject' => $case['subject'],
                'from' => $case['from'],
                'file_number' => $fileNumber,
                // Already lowercase hex (md5()), the form BinaryHandler stores via UNHEX().
                'binary_hash' => $identityHash->invoke($binaryHandler, $header, $fileNumber),
            ];

            $counterLines[] = [
                'subject' => $case['subject'],
                'file_number' => $fileNumber,
                'total_files' => $counter['totalfiles'] ?? 0,
                'stripped' => SubjectFileCounter::strip($case['subject']),
            ];
        }

        $seededCollections = $this->seededCases('collection_regexes');
        $seededCollectionLines = [];
        foreach ($seededCollections['cases'] as $case) {
            $seededCollectionLines[] = $this->collectionLine($collectionsCleaner, $case['subject'], $case['group']) + [
                'source_regex_id' => $case['source_regex_id'],
            ];
        }

        $releaseRegexes = new RegexService('release_naming_regexes');
        $seededReleases = $this->seededCases('release_naming_regexes');
        $seededReleaseLines = [];
        foreach ($seededReleases['cases'] as $case) {
            $seededReleaseLines[] = $this->releaseLine($releaseRegexes, $case['subject'], $case['group']) + [
                'source_regex_id' => $case['source_regex_id'],
            ];
        }

        File::ensureDirectoryExists($directory);
        $this->writeJsonl($directory, self::COLLECTION_NAMES, $collectionLines);
        $this->writeJsonl($directory, self::SEEDED_COLLECTION_NAMES, $seededCollectionLines);
        $this->writeJsonl($directory, self::COLLECTION_REGEXES, $this->snapshot('collection_regexes'));
        $this->writeJsonl($directory, self::SEEDED_RELEASE_NAMES, $seededReleaseLines);
        $this->writeJsonl($directory, self::RELEASE_NAMING_REGEXES, $this->snapshot('release_naming_regexes'));
        $this->writeJsonl($directory, self::BINARY_IDENTITY, $identityLines);
        $this->writeJsonl($directory, self::FILE_COUNTER, $counterLines);

        $this->info(sprintf(
            'Wrote %d handwritten, %d seeded collection, %d seeded release cases to %s',
            count($handwritten),
            count($seededCollectionLines),
            count($seededReleaseLines),
            $directory
        ));
        $this->line(sprintf(
            'Skipped %d collection and %d release regex rows whose group could not be derived.',
            $seededCollections['unmapped_rows'],
            $seededReleases['unmapped_rows'],
        ));

        return self::SUCCESS;
    }

    /**
     * @return array{subject: string, group: string, regex_id: mixed, clean_name: mixed, total_files: int, collection_hash: string}
     */
    private function collectionLine(CollectionsCleaningService $collectionsCleaner, string $subject, string $group): array
    {
        $totalFiles = SubjectFileCounter::parse($subject)['totalfiles'] ?? 0;
        $named = $collectionsCleaner->collectionsCleaner($subject, $group);
        // Same key as CollectionHandler::getOrCreateCollection(): cleaned name followed by the file count.
        $collectionKey = $named['name'].$totalFiles;

        return [
            'subject' => $subject,
            'group' => $group,
            'regex_id' => $named['id'],
            'clean_name' => $named['name'],
            'total_files' => $totalFiles,
            'collection_hash' => bin2hex(sha1($collectionKey, true)),
        ];
    }

    /**
     * The regex stage of ReleaseCleaningService::releaseCleaner(), before its predb and request-id lookups.
     * PHP treats `""` and `"0"` as no match, so the result is only recorded when the name is truthy.
     *
     * @return array{subject: string, group: string, regex_id: int, clean_name: string}
     */
    private function releaseLine(RegexService $releaseRegexes, string $subject, string $group): array
    {
        $cleanName = $releaseRegexes->tryRegex($subject, $group);
        $matched = (bool) $cleanName;

        return [
            'subject' => $subject,
            'group' => $group,
            'regex_id' => $matched ? (int) $releaseRegexes->matchedRegex : 0,
            'clean_name' => $matched ? $cleanName : '',
        ];
    }

    /**
     * SQLite has no REGEXP operator, so the regex lookup needs a shim. Same
     * behaviour as the one in CollectionNamingTest. Production uses MariaDB and
     * is not affected.
     */
    private function registerSqliteRegexp(): void
    {
        // SQLite evaluates `X REGEXP Y` as regexp(Y, X).
        DB::connection()->getPdo()->sqliteCreateFunction(
            'REGEXP',
            static fn (?string $pattern, ?string $subject): int => $subject !== null && $pattern !== null
                && @preg_match('/'.str_replace('/', '\/', $pattern).'/i', $subject) === 1 ? 1 : 0,
            2
        );
    }

    /**
     * The real migrations are MariaDB-only, so the scratch database gets just the columns the lookups read.
     */
    private function seedRegexTables(): void
    {
        foreach (['collection_regexes', 'release_naming_regexes'] as $table) {
            if (! Schema::hasTable($table)) {
                DB::statement("CREATE TABLE {$table} (
                    id INTEGER PRIMARY KEY, group_regex TEXT, regex TEXT,
                    status INTEGER DEFAULT 1, description TEXT, ordinal INTEGER DEFAULT 0
                )");
            }
        }

        (new CollectionRegexesTableSeeder)->run();
        (new ReleaseNamingRegexesTableSeeder)->run();
    }

    /**
     * Every seeded row, in id order, as stored.
     *
     * @return list<array<string, mixed>>
     */
    private function snapshot(string $table): array
    {
        return DB::table($table)
            ->orderBy('id')
            ->get(['id', 'group_regex', 'regex', 'status', 'ordinal'])
            ->map(static fn (object $row): array => [
                'id' => (int) $row->id,
                'group_regex' => $row->group_regex,
                'regex' => $row->regex,
                'status' => (int) $row->status,
                'ordinal' => (int) $row->ordinal,
            ])
            ->all();
    }

    /**
     * One case per example subject a seeded regex documents (`description`, split on " ::: ").
     *
     * @return array{cases: list<array{subject: string, group: string, source_regex_id: int}>, unmapped_rows: int}
     */
    private function seededCases(string $table): array
    {
        $cases = [];
        $seen = [];
        $unmappedRows = 0;

        foreach (DB::table($table)->orderBy('id')->get(['id', 'group_regex', 'description']) as $row) {
            $group = $this->groupFor((string) $row->group_regex);
            if ($group === null) {
                $unmappedRows++;

                continue;
            }

            foreach (explode(' ::: ', (string) $row->description) as $example) {
                $subject = trim($example);
                $key = $group."\0".$subject;
                if ($subject === '' || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $cases[] = ['subject' => $subject, 'group' => $group, 'source_regex_id' => (int) $row->id];
            }
        }

        return ['cases' => $cases, 'unmapped_rows' => $unmappedRows];
    }

    /**
     * A group name that a seeded `group_regex` matches, or null when none can be derived.
     */
    private function groupFor(string $groupRegex): ?string
    {
        $candidates = self::GROUP_CANDIDATES[$groupRegex] ?? array_filter([$this->literalGroup($groupRegex)]);

        foreach ($candidates as $candidate) {
            if (preg_match('/'.str_replace('/', '\/', $groupRegex).'/i', $candidate) === 1) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * `^alt\.binaries\.name$` becomes `alt.binaries.name`; anything else is not a literal.
     */
    private function literalGroup(string $groupRegex): ?string
    {
        if (! str_starts_with($groupRegex, '^') || ! str_ends_with($groupRegex, '$')) {
            return null;
        }

        $literal = str_replace('\.', '.', substr($groupRegex, 1, -1));

        return preg_match('/^[a-z0-9_.\-]+$/i', $literal) === 1 ? $literal : null;
    }

    /**
     * @return list<array{subject: string, group: string, from: string}>
     */
    private function loadCases(string $directory): array
    {
        $path = $directory.DIRECTORY_SEPARATOR.self::CASES_FILE;
        if (! File::exists($path)) {
            throw new RuntimeException("Missing parity cases file: {$path}");
        }

        try {
            $decoded = json_decode(File::get($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException("Invalid JSON in {$path}: {$exception->getMessage()}", 0, $exception);
        }

        $cases = [];
        foreach ($decoded['cases'] ?? [] as $case) {
            $cases[] = [
                'subject' => (string) $case['subject'],
                'group' => (string) ($case['group'] ?? 'alt.binaries.test'),
                'from' => (string) ($case['from'] ?? 'poster@example.com'),
            ];
        }

        return $cases;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function writeJsonl(string $directory, string $file, array $lines): void
    {
        // Line by line: the encoded copy of every line would not fit the default memory limit.
        $handle = fopen($directory.DIRECTORY_SEPARATOR.$file, 'wb');
        if ($handle === false) {
            throw new RuntimeException("Cannot write {$directory}/{$file}");
        }

        foreach ($lines as $line) {
            fwrite($handle, json_encode($line, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
        }

        fclose($handle);
    }
}
