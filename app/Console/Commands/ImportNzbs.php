<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Nzb\NzbImportService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Throwable;

class ImportNzbs extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'nntmux:import-nzbs
        {--folder= : Import folder path}
        {--filename : Use filename true or false}
        {--delete : Delete files after import}
        {--delete-failed : Delete files after failed import}
        {--source= : Source of the NZB files}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Import nzb files for indexing';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $folderOption = $this->option('folder');
        if (! is_string($folderOption) || trim($folderOption) === '') {
            $this->error('Folder path must not be empty');

            return self::FAILURE;
        }

        $importFolder = rtrim($folderOption, '/\\');
        if (! File::isDirectory($importFolder)) {
            $this->error('Folder path does not exist: '.$importFolder);

            return self::FAILURE;
        }

        $useNzbName = (bool) $this->option('filename');
        $deleteNZB = (bool) $this->option('delete');
        $deleteFailedNZB = (bool) $this->option('delete-failed');
        $source = $this->option('source') ? (int) $this->option('source') : 1;

        try {
            $this->info('Importing NZB files from '.$importFolder);
            $success = app(NzbImportService::class)->beginImport(
                File::allFiles($importFolder),
                $useNzbName,
                $deleteNZB,
                $deleteFailedNZB,
                $source,
            );

            if (! $success) {
                $this->error('NZB import encountered errors. Check the NZB import log.');

                return self::FAILURE;
            }

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
