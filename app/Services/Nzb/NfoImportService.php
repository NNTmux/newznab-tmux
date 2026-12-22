<?php

declare(strict_types=1);

namespace App\Services\Nzb;

use App\Models\Release;
use App\Services\NfoService;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

final class NfoImportService
{
    public function __construct(
        private readonly Filesystem $filesystem,
        private readonly NzbUploadManifestService $manifests,
        private readonly NfoService $nfoService,
    ) {}

    /**
     * @return array{status:'imported'|'skipped'|'failed',message:string}
     */
    public function importManifest(string $manifestPath, bool $delete = false, bool $deleteFailed = false): array
    {
        try {
            return $this->manifests->withLock(dirname($manifestPath), function () use ($manifestPath, $delete, $deleteFailed): array {
                $manifest = $this->manifests->read($manifestPath);
                $state = $manifest['state'];
                $status = 'skipped';
                $error = null;
                if (isset($manifest['nfo']) && in_array($state, [
                    NzbUploadManifestService::STATE_NZB_IMPORTED, NzbUploadManifestService::STATE_NFO_FAILED,
                ], true)) {
                    try {
                        $state = $this->storePairedNfo($manifestPath, $manifest);
                    } catch (Throwable $exception) {
                        $this->manifests->recordNfoOutcome($manifestPath, NzbUploadManifestService::STATE_NFO_FAILED, $exception->getMessage());
                        throw $exception;
                    }

                    $error = match ($state) {
                        NzbUploadManifestService::STATE_NFO_ORPHANED => 'The release recorded by the upload manifest no longer exists',
                        NzbUploadManifestService::STATE_NFO_INVALID => 'NFO must not be empty or exceed 65535 bytes',
                        default => null,
                    };
                    $this->manifests->recordNfoOutcome($manifestPath, $state, $error);
                    $status = $error === null ? 'imported' : 'failed';
                }

                // Cleanup is independent of import. A failed unlink must never reopen an
                // imported NFO or turn a terminal NZB rejection into a retryable NFO.
                $terminalFailure = in_array($state, [
                    NzbUploadManifestService::STATE_NZB_DUPLICATE, NzbUploadManifestService::STATE_NZB_REJECTED,
                    NzbUploadManifestService::STATE_NFO_ORPHANED, NzbUploadManifestService::STATE_NFO_INVALID,
                ], true);
                if (isset($manifest['nfo']) && (($terminalFailure && $deleteFailed)
                    || ($delete && $state === NzbUploadManifestService::STATE_NFO_IMPORTED))) {
                    $filename = $manifest['nfo']['filename'];
                    if ($this->filesystem->exists(dirname($manifestPath).DIRECTORY_SEPARATOR.$filename)) {
                        $path = $this->manifests->resolvePayloadPath($manifestPath, $filename, 'nfo');
                        if (! $this->filesystem->delete($path)) {
                            throw new RuntimeException("Cannot remove processed NFO: {$filename}");
                        }
                    }
                }
                $this->manifests->archiveCompleted($manifestPath);

                return ['status' => $status, 'message' => $error ?? $state];
            }) ?? ['status' => 'skipped', 'message' => 'Upload is busy or already archived'];
        } catch (Throwable $exception) {
            Log::channel('nzb_upload')->warning('Paired NFO import failed', [
                'manifest' => $manifestPath,
                'error' => $exception->getMessage(),
            ]);

            return ['status' => 'failed', 'message' => $exception->getMessage()];
        }
    }

    /** @param array<string, mixed> $manifest */
    private function storePairedNfo(string $manifestPath, array $manifest): string
    {
        $releaseId = $manifest['release_id'] ?? null;
        $releaseGuid = $manifest['release_guid'] ?? null;
        if (! is_int($releaseId) || $releaseId <= 0 || ! is_string($releaseGuid) || $releaseGuid === '') {
            throw new RuntimeException('Upload manifest has no valid release identity');
        }

        return DB::transaction(function () use ($releaseId, $releaseGuid, $manifestPath, $manifest): string {
            $release = Release::query()->whereKey($releaseId)->where('guid', $releaseGuid)
                ->lockForUpdate()->first(['id']);
            if ($release === null) {
                return NzbUploadManifestService::STATE_NFO_ORPHANED;
            }

            $path = $this->manifests->resolvePayloadPath($manifestPath, $manifest['nfo']['filename'], 'nfo');
            $size = $this->filesystem->size($path);
            if ($size === 0 || $size > NzbPayloadValidator::MAX_NFO_BYTES) {
                return NzbUploadManifestService::STATE_NFO_INVALID;
            }
            $content = $this->filesystem->get($path);
            if (strlen($content) !== $size) {
                throw new RuntimeException('Incomplete paired NFO read');
            }

            if (! $this->nfoService->storeNfoContent($releaseId, $content)) {
                throw new RuntimeException('Failed to store NFO content for the release');
            }

            return NzbUploadManifestService::STATE_NFO_IMPORTED;
        });
    }
}
