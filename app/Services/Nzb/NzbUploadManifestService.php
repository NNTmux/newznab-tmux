<?php

declare(strict_types=1);

namespace App\Services\Nzb;

use App\Enums\NzbImportStatus;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use SplFileInfo;

final class NzbUploadManifestService
{
    public const FILENAME = 'nntmux-upload.json';

    public const STATE_STAGED = 'staged';

    public const STATE_NZB_IMPORTED = 'nzb_imported';

    public const STATE_NZB_DUPLICATE = 'nzb_duplicate';

    public const STATE_NZB_FAILED = 'nzb_failed';

    public const STATE_NZB_REJECTED = 'nzb_rejected';

    public const STATE_NFO_ORPHANED = 'nfo_orphaned';

    public const STATE_NFO_INVALID = 'nfo_invalid';

    public const STATE_NFO_IMPORTED = 'nfo_imported';

    public const STATE_NFO_FAILED = 'nfo_failed';

    public function __construct(private readonly Filesystem $filesystem) {}

    /**
     * @return array<string, mixed>
     */
    public function create(string $directory, string $uploadId, string $nzbFilename, ?string $nfoFilename): array
    {
        $timestamp = now()->toIso8601String();
        $manifest = [
            'version' => 1,
            'upload_id' => $uploadId,
            'state' => self::STATE_STAGED,
            'nzb' => ['filename' => $nzbFilename],
            'nfo' => $nfoFilename === null ? null : ['filename' => $nfoFilename],
            'release_id' => null,
            'release_guid' => null,
            'retry_count' => 0,
            'last_error' => null,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ];

        $this->write($directory.DIRECTORY_SEPARATOR.self::FILENAME, $manifest);

        return $manifest;
    }

    /**
     * @return array<string, mixed>
     */
    public function read(string $manifestPath): array
    {
        if (is_link($manifestPath) || ! $this->filesystem->isFile($manifestPath)) {
            throw new RuntimeException("Upload manifest does not exist: {$manifestPath}");
        }

        $contents = $this->filesystem->get($manifestPath);
        try {
            $manifest = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new RuntimeException("Invalid upload manifest JSON: {$manifestPath}", previous: $exception);
        }

        if (! is_array($manifest)
            || ($manifest['version'] ?? null) !== 1
            || ! is_string($manifest['upload_id'] ?? null)
            || ! in_array($manifest['state'] ?? null, [
                self::STATE_STAGED, self::STATE_NZB_IMPORTED, self::STATE_NZB_FAILED,
                self::STATE_NZB_DUPLICATE, self::STATE_NZB_REJECTED, self::STATE_NFO_IMPORTED,
                self::STATE_NFO_FAILED, self::STATE_NFO_ORPHANED, self::STATE_NFO_INVALID,
            ], true)
            || ! is_array($manifest['nzb'] ?? null)
            || ! is_string($manifest['nzb']['filename'] ?? null)) {
            throw new RuntimeException("Invalid upload manifest structure: {$manifestPath}");
        }

        $this->assertSafeFilename($manifest['nzb']['filename'], 'nzb');
        if (($manifest['nfo'] ?? null) !== null) {
            if (! is_array($manifest['nfo']) || ! is_string($manifest['nfo']['filename'] ?? null)) {
                throw new RuntimeException("Invalid NFO manifest entry: {$manifestPath}");
            }
            $this->assertSafeFilename($manifest['nfo']['filename'], 'nfo');
        }

        // Old manifests used the same state for transient and terminal NZB errors.
        if ($manifest['state'] === self::STATE_NZB_FAILED && in_array($manifest['last_error'] ?? null, [
            'NZB import ended with status blacklisted', 'NZB import ended with status nogroup',
        ], true)) {
            $manifest['state'] = self::STATE_NZB_REJECTED;
        }

        return $manifest;
    }

    /**
     * Lock the directory, since each manifest update replaces the JSON inode.
     * Standalone files are locked individually. A busy upload waits for the next scan.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T|null
     */
    public function withLock(string $path, callable $work): mixed
    {
        $handle = @fopen($path, 'r');
        if ($handle === false) {
            if (! file_exists($path)) {
                return null;
            }
            throw new RuntimeException("Cannot open upload for locking: {$path}");
        }

        try {
            if (! flock($handle, LOCK_EX | LOCK_NB, $busy)) {
                if ($busy) {
                    return null;
                }
                throw new RuntimeException("Cannot lock upload: {$path}");
            }

            return $work();
        } finally {
            fclose($handle);
        }
    }

    public function reserveGuid(string $manifestPath, string $contents): string
    {
        $manifest = $this->read($manifestPath);
        $fingerprint = hash('sha256', $contents);
        if (isset($manifest['pending_guid'])) {
            if (! is_string($manifest['pending_guid']) || ! Str::isUuid($manifest['pending_guid'])
                || ($manifest['pending_hash'] ?? null) !== $fingerprint) {
                throw new RuntimeException('Pending NZB identity or contents changed');
            }

            return $manifest['pending_guid'];
        }

        $manifest['pending_guid'] = Str::uuid()->toString();
        $manifest['pending_hash'] = $fingerprint;
        $this->write($manifestPath, $manifest);

        return $manifest['pending_guid'];
    }

    /**
     * @return list<string>
     */
    public function findManifests(string $folder): array
    {
        if (! $this->filesystem->isDirectory($folder)) {
            return [];
        }

        return array_values(array_map(
            static fn (SplFileInfo $file): string => $file->getPathname(),
            array_filter(
                $this->filesystem->allFiles($folder),
                static fn (SplFileInfo $file): bool => $file->getFilename() === self::FILENAME
            )
        ));
    }

    public function recordNzbOutcome(
        string $nzbPath,
        NzbImportStatus $status,
        ?int $releaseId,
        ?string $releaseGuid,
        ?string $error = null,
    ): void {
        $manifestPath = dirname($nzbPath).DIRECTORY_SEPARATOR.self::FILENAME;
        $manifest = $this->read($manifestPath);
        if (! hash_equals($manifest['nzb']['filename'], basename($nzbPath))) {
            throw new RuntimeException("NZB path does not match its upload manifest: {$nzbPath}");
        }

        if ($status === NzbImportStatus::Inserted) {
            if ($releaseId === null || $releaseId <= 0 || $releaseGuid === null || $releaseGuid === '') {
                throw new RuntimeException("Inserted NZB has no release identity: {$nzbPath}");
            }

            $manifest['state'] = self::STATE_NZB_IMPORTED;
            $manifest['release_id'] = $releaseId;
            $manifest['release_guid'] = $releaseGuid;
            $manifest['last_error'] = null;
        } elseif ($status === NzbImportStatus::Duplicate) {
            $manifest['state'] = self::STATE_NZB_DUPLICATE;
            $manifest['release_id'] = null;
            $manifest['release_guid'] = null;
            $manifest['last_error'] = $error ?? 'NZB import detected an existing duplicate release';
        } else {
            $manifest['state'] = $status === NzbImportStatus::Failed ? self::STATE_NZB_FAILED : self::STATE_NZB_REJECTED;
            $manifest['release_id'] = null;
            $manifest['release_guid'] = null;
            $manifest['last_error'] = $error ?? "NZB import ended with status {$status->value}";
        }

        if ($status !== NzbImportStatus::Failed) {
            unset($manifest['pending_guid'], $manifest['pending_hash']);
        }
        $this->saveOutcome($manifestPath, $manifest);
    }

    public function shouldImportNzb(string $nzbPath): bool
    {
        $manifestPath = dirname($nzbPath).DIRECTORY_SEPARATOR.self::FILENAME;
        if (! $this->filesystem->isFile($manifestPath)) {
            return true;
        }

        $manifest = $this->read($manifestPath);
        if (! hash_equals($manifest['nzb']['filename'], basename($nzbPath))) {
            throw new RuntimeException("NZB path does not match its upload manifest: {$nzbPath}");
        }

        return in_array($manifest['state'], [self::STATE_STAGED, self::STATE_NZB_FAILED], true);
    }

    public function recordNfoOutcome(string $manifestPath, string $state, ?string $error = null): void
    {
        $manifest = $this->read($manifestPath);
        $manifest['state'] = $state;
        $manifest['last_error'] = $error;
        $this->saveOutcome($manifestPath, $manifest);
    }

    /** @param array<string, mixed> $manifest */
    private function saveOutcome(string $path, array $manifest): void
    {
        $retryable = in_array($manifest['state'], [self::STATE_NZB_FAILED, self::STATE_NFO_FAILED], true);
        $manifest['retry_count'] = (int) ($manifest['retry_count'] ?? 0) + (int) $retryable;
        $manifest['updated_at'] = now()->toIso8601String();
        $this->write($path, $manifest);

        Log::channel('nzb_upload')->log($retryable ? 'warning' : 'info', 'Upload import outcome', [
            'upload_id' => $manifest['upload_id'],
            'outcome' => $manifest['state'],
            'release_id' => $manifest['release_id'] ?? null,
            'release_guid' => $manifest['release_guid'] ?? null,
            'retry_count' => $manifest['retry_count'],
            'reason' => $manifest['last_error'],
        ]);
    }

    /**
     * Move only finished, empty upload directories. Leave loose manifests,
     * retained payloads and unrelated files in place.
     */
    public function archiveCompleted(string $path): void
    {
        $manifest = $this->read($path);
        $directory = dirname($path);
        if (basename($directory) !== $manifest['upload_id'] || ! Str::isUuid($manifest['upload_id'])
            || in_array($manifest['state'], [self::STATE_STAGED, self::STATE_NZB_FAILED, self::STATE_NFO_FAILED], true)
            || ($manifest['state'] === self::STATE_NZB_IMPORTED && isset($manifest['nfo']))
            || scandir($directory) !== ['.', '..', self::FILENAME]) {
            return;
        }

        $archive = dirname($directory).'/.completed';
        $this->filesystem->makeDirectory($archive, 0775, true, true);
        if (is_link($archive) || ! $this->filesystem->isDirectory($archive)) {
            throw new RuntimeException("Invalid upload archive: {$archive}");
        }
        $destination = $archive.'/'.basename($directory);
        if (file_exists($destination) || ! $this->filesystem->move($directory, $destination)) {
            throw new RuntimeException("Could not archive upload: {$path}");
        }
    }

    /**
     * Resolve a payload filename without allowing a manifest to escape its upload directory.
     */
    public function resolvePayloadPath(string $manifestPath, string $filename, string $extension): string
    {
        $this->assertSafeFilename($filename, $extension);

        $directory = realpath(dirname($manifestPath));
        if ($directory === false) {
            throw new RuntimeException("Upload directory does not exist: {$manifestPath}");
        }

        $path = $directory.DIRECTORY_SEPARATOR.$filename;
        $realPath = realpath($path);
        if (is_link($path) || $realPath === false || ! is_file($realPath) || dirname($realPath) !== $directory) {
            throw new RuntimeException("Upload payload is missing or outside its manifest directory: {$filename}");
        }

        return $realPath;
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function write(string $manifestPath, array $manifest): void
    {
        try {
            $json = json_encode(
                $manifest,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            ).PHP_EOL;
        } catch (\JsonException $exception) {
            throw new RuntimeException('Failed to encode upload manifest', previous: $exception);
        }

        $temporaryPath = $manifestPath.'.tmp.'.bin2hex(random_bytes(6));
        try {
            if ($this->filesystem->put($temporaryPath, $json) !== strlen($json)
                || ! $this->filesystem->move($temporaryPath, $manifestPath)) {
                throw new RuntimeException("Failed to write upload manifest: {$manifestPath}");
            }
        } finally {
            if ($this->filesystem->exists($temporaryPath)) {
                $this->filesystem->delete($temporaryPath);
            }
        }
    }

    private function assertSafeFilename(string $filename, string $extension): void
    {
        if ($filename === ''
            || str_starts_with($filename, '.')
            || str_contains($filename, '\\')
            || basename($filename) !== $filename
            || str_contains($filename, "\0")
            || strtolower((string) pathinfo($filename, PATHINFO_EXTENSION)) !== $extension
            || trim((string) pathinfo($filename, PATHINFO_FILENAME)) === '') {
            throw new RuntimeException("Unsafe {$extension} filename in upload manifest");
        }
    }
}
