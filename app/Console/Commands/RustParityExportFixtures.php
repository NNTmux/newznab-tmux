<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Binaries\BinaryHandler;
use App\Services\CollectionsCleaningService;
use App\Support\SubjectFileCounter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use JsonException;
use ReflectionMethod;
use RuntimeException;

/**
 * Records what the PHP ingest pipeline does for a fixed set of subjects, so the
 * Rust indexer (`rust/`) can be tested against the same answers.
 *
 * Inputs are `cases.json`; outputs are one JSONL file per stage. The naming step
 * only covers the generic cleaner, so the command refuses to run while
 * `collection_regexes` has rows: regex-based naming is not ported yet and would
 * silently change the output.
 */
#[Signature('rust:export-parity-fixtures {--output= : Directory to read cases.json from and write JSONL fixtures to}')]
#[Description('Export PHP ingest results as golden fixtures for the Rust indexer')]
class RustParityExportFixtures extends Command
{
    private const string CASES_FILE = 'cases.json';

    private const string COLLECTION_NAMES = 'collection_names.jsonl';

    private const string BINARY_IDENTITY = 'binary_identity.jsonl';

    private const string FILE_COUNTER = 'file_counter.jsonl';

    public function handle(CollectionsCleaningService $collectionsCleaner): int
    {
        $directory = (string) ($this->option('output') ?: base_path('tests/Fixtures/rust-parity'));

        $this->registerSqliteRegexp();

        if (DB::table('collection_regexes')->exists()) {
            $this->error('collection_regexes has rows, so this export would not cover the generic naming path. Run it against a database without collection regexes.');

            return self::FAILURE;
        }

        $cases = $this->loadCases($directory);

        $collectionLines = [];
        $identityLines = [];
        $counterLines = [];
        $binaryHandler = new BinaryHandler;
        $identityHash = new ReflectionMethod($binaryHandler, 'identityHash');

        foreach ($cases as $case) {
            $subject = $case['subject'];
            $counter = SubjectFileCounter::parse($subject);
            $fileNumber = $counter['filenumber'] ?? 0;
            $totalFiles = $counter['totalfiles'] ?? 0;

            $named = $collectionsCleaner->collectionsCleaner($subject, $case['group']);
            // Same key as CollectionHandler::getOrCreateCollection(): cleaned name followed by the file count.
            $collectionKey = $named['name'].$totalFiles;

            $collectionLines[] = [
                'subject' => $subject,
                'group' => $case['group'],
                'regex_id' => $named['id'],
                'clean_name' => $named['name'],
                'total_files' => $totalFiles,
                'collection_hash' => bin2hex(sha1($collectionKey, true)),
            ];

            $header = ['matches' => [1 => $subject], 'From' => $case['from']];
            $identityLines[] = [
                'subject' => $subject,
                'from' => $case['from'],
                'file_number' => $fileNumber,
                'binary_hash' => bin2hex($identityHash->invoke($binaryHandler, $header, $fileNumber)),
            ];

            $counterLines[] = [
                'subject' => $subject,
                'file_number' => $fileNumber,
                'total_files' => $totalFiles,
                'stripped' => SubjectFileCounter::strip($subject),
            ];
        }

        File::ensureDirectoryExists($directory);
        $this->writeJsonl($directory, self::COLLECTION_NAMES, $collectionLines);
        $this->writeJsonl($directory, self::BINARY_IDENTITY, $identityLines);
        $this->writeJsonl($directory, self::FILE_COUNTER, $counterLines);

        $this->info(sprintf('Wrote %d cases to %s', count($cases), $directory));

        return self::SUCCESS;
    }

    /**
     * SQLite has no REGEXP operator, so the regex lookup needs a shim. Same
     * behaviour as the one in CollectionNamingTest. Production uses MariaDB and
     * is not affected.
     */
    private function registerSqliteRegexp(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            return;
        }

        // SQLite evaluates `X REGEXP Y` as regexp(Y, X).
        DB::connection()->getPdo()->sqliteCreateFunction(
            'REGEXP',
            static fn (?string $pattern, ?string $subject): int => $subject !== null && $pattern !== null
                && @preg_match('/'.str_replace('/', '\/', $pattern).'/i', $subject) === 1 ? 1 : 0,
            2
        );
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
