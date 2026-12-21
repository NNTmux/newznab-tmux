<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ApiTokenRegeneration;
use App\Services\Admin\ApiTokenRegenerator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

final class RegenerateUserApiTokens extends Command
{
    protected $signature = 'admin:regenerate-api-tokens';

    protected $description = 'Continue the site-wide API token regeneration requested in User Management';

    public function handle(ApiTokenRegenerator $regenerator): int
    {
        $run = ApiTokenRegeneration::query()->where('active', true)->first();
        if (! $run) {
            return self::SUCCESS;
        }

        $deadline = microtime(true) + 45;
        try {
            do {
                $more = $regenerator->processBatch($run->id);
            } while ($more && microtime(true) < $deadline);
        } catch (Throwable $error) {
            // SQL exception messages can contain token bindings.
            ApiTokenRegeneration::query()->whereKey($run->id)->where('active', true)->update(['retrying' => true]);
            Log::channel('admin')->error('API token regeneration interrupted', [
                'run_id' => $run->id, 'exception' => $error::class,
            ]);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
