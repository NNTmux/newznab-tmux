<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Forum\Category;
use App\Models\Forum\Thread;
use App\Services\Forum\ForumStatistics;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class SyncForumStatistics extends Command
{
    protected $signature = 'forum:sync {--model= : Category or Thread} {--range= : skip:take}';

    protected $description = 'Recalculate forum counts and first/last discussion links';

    public function handle(ForumStatistics $stats): int
    {
        $model = strtolower((string) $this->option('model'));
        $range = $this->option('range');
        if (! in_array($model, ['', 'category', 'thread'], true) || ($range !== null && ! preg_match('/^\d+:[1-9]\d*$/D', $range))) {
            $this->error('Expected Category or Thread and a range of skip:take.');

            return self::INVALID;
        }

        foreach (['thread' => Thread::class, 'category' => Category::class] as $name => $class) {
            if ($model !== '' && $model !== $name) {
                continue;
            }
            $query = $class::query()->select('id')->orderBy('id');
            if ($range !== null) {
                [$skip,$take] = explode(':', $range);
                $query->offset((int) $skip)->limit((int) $take);
            }
            foreach ($query->lazyById(100) as $item) {
                DB::transaction(function () use ($stats, $item) {
                    $row = $item->newQuery()->lockForUpdate()->find($item->getKey());
                    if ($row instanceof Thread) {
                        $stats->thread($row);
                    } elseif ($row instanceof Category) {
                        $stats->category($row);
                    }
                }, 3);
            }
        }
        $this->info('Forum statistics synchronized.');

        return self::SUCCESS;
    }
}
