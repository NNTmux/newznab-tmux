<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ReleaseImageService;
use DirectoryIterator;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('movie:backfill-posters {--dry-run : List local originals without writing files}')]
#[Description('Generate missing or stale movie poster sizes from local covers. Safe to resume.')]
class BackfillMoviePosters extends Command
{
    public function handle(ReleaseImageService $images): int
    {
        $directory = $images->movieImgSavePath;
        if (! is_dir($directory) || ! is_readable($directory)) {
            $this->error("Cannot read {$directory}");

            return self::FAILURE;
        }

        $checked = $failed = 0;
        foreach (new DirectoryIterator($directory) as $file) {
            if (! preg_match('/^(\d+-cover)\.(webp|jpe?g)$/D', $file->getFilename(), $matches)
                || ! $file->isFile() || $images->imagePath($directory, $matches[1]) !== $file->getPathname()) {
                continue;
            }

            $checked++;
            if ($this->option('dry-run')) {
                $this->line($file->getFilename());
            } elseif (! $images->generateMoviePosters($file->getPathname())) {
                $failed++;
                $this->warn('Failed to generate sizes for '.$file->getFilename());
            }
        }

        $this->info("Checked {$checked} covers, {$failed} failures.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
