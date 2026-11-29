<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Trending\TrendingRollupService;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'nntmux:trending-rollup')]
class RollUpTrendingStats extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'nntmux:trending-rollup';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Store per-title daily download totals for the trending pages (also runs hourly before the download log is pruned)';

    public function __construct(private readonly TrendingRollupService $rollup)
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $written = $this->rollup->rollUp();

        $this->info("Wrote {$written} daily trending totals.");

        return Command::SUCCESS;
    }
}
