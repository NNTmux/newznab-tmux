<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Binaries\BinaryHandler;
use App\Services\CollectionsCleaningService;
use App\Support\SubjectFileCounter;
use Database\Seeders\CollectionRegexesTableSeeder;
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
 * Inputs are `cases.json` plus one case per example subject documented in the
 * seeded `collection_regexes`; outputs are one JSONL file per stage.
 *
 * The export reseeds `collection_regexes` before it runs, so it only works on a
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

    private const string BINARY_IDENTITY = 'binary_identity.jsonl';

    private const string FILE_COUNTER = 'file_counter.jsonl';

    /**
     * Seeded rows whose `group_regex` is not a plain `^name$` literal, mapped to a group each one matches.
     *
     * @var array<string, string>
     */
    private const array COMPLEX_GROUP_REGEXES = [
        '^alt\.binaries\.sounds\.(flac|lossless)$' => 'alt.binaries.sounds.flac',
        '^alt\.binaries\.mp3(\.full_albums)?$' => 'alt.binaries.mp3',
        '(audiobooks|abooks)' => 'alt.binaries.audiobooks',
        '^alt\.binaries\.(cores|ath)$' => 'alt.binaries.cores',
    ];

    public function handle(CollectionsCleaningService $collectionsCleaner): int
    {
        $directory = (string) ($this->option('output') ?: base_path('tests/Fixtures/rust-parity'));

        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->error('This export reseeds collection_regexes, so it only runs on a throwaway SQLite database (DB_CONNECTION=sqlite).');

            return self::FAILURE;
        }

        if (config('cache.default') !== 'array') {
            $this->error('This export needs CACHE_STORE=array so cached regex lists from another database are never reused.');

            return self::FAILURE;
        }

        $this->registerSqliteRegexp();
        $this->seedCollectionRegexes();

        $handwritten = $this->loadCases($directory);
        $seeded = $this->seededCases();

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

        $seededLines = [];
        foreach ($seeded as $case) {
            $seededLines[] = $this->collectionLine($collectionsCleaner, $case['subject'], $case['group']) + [
                'source_regex_id' => $case['source_regex_id'],
            ];
        }

        $regexLines = DB::table('collection_regexes')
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

        File::ensureDirectoryExists($directory);
        $this->writeJsonl($directory, self::COLLECTION_NAMES, $collectionLines);
        $this->writeJsonl($directory, self::SEEDED_COLLECTION_NAMES, $seededLines);
        $this->writeJsonl($directory, self::COLLECTION_REGEXES, $regexLines);
        $this->writeJsonl($directory, self::BINARY_IDENTITY, $identityLines);
        $this->writeJsonl($directory, self::FILE_COUNTER, $counterLines);

        $this->info(sprintf(
            'Wrote %d handwritten and %d seeded cases (%d regexes) to %s',
            count($handwritten),
            count($seededLines),
            count($regexLines),
            $directory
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
     * The real migrations are MariaDB-only, so the scratch database gets just the columns the lookup reads.
     */
    private function seedCollectionRegexes(): void
    {
        if (! Schema::hasTable('collection_regexes')) {
            DB::statement('CREATE TABLE collection_regexes (
                id INTEGER PRIMARY KEY, group_regex TEXT, regex TEXT,
                status INTEGER DEFAULT 1, description TEXT, ordinal INTEGER DEFAULT 0
            )');
        }

        (new CollectionRegexesTableSeeder)->run();
    }

    /**
     * One case per example subject the seeded regexes document (`description`, split on " ::: ").
     *
     * @return list<array{subject: string, group: string, source_regex_id: int}>
     */
    private function seededCases(): array
    {
        $cases = [];
        $seen = [];

        foreach (DB::table('collection_regexes')->orderBy('id')->get(['id', 'group_regex', 'description']) as $row) {
            $group = $this->groupFor((string) $row->group_regex);
            if ($group === null) {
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

        return $cases;
    }

    /**
     * A group name that a seeded `group_regex` matches, or null when none can be derived.
     */
    private function groupFor(string $groupRegex): ?string
    {
        $group = self::COMPLEX_GROUP_REGEXES[$groupRegex] ?? str_replace('\.', '.', trim($groupRegex, '^$'));

        if (preg_match('/^[a-z0-9_.\-]+$/i', $group) !== 1 || preg_match('/'.str_replace('/', '\/', $groupRegex).'/i', $group) !== 1) {
            return null;
        }

        return $group;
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
        $encoded = array_map(
            static fn (array $line): string => json_encode($line, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $lines,
        );

        File::put($directory.DIRECTORY_SEPARATOR.$file, implode("\n", $encoded)."\n");
    }
}
