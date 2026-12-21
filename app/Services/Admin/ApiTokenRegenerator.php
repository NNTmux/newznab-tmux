<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\ApiTokenRegeneration;
use App\Models\User;
use App\Notifications\ApiTokenRegenerated;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

final class ApiTokenRegenerator
{
    private const int BATCH_SIZE = 100;

    private const array USER_COLUMNS = ['id', 'api_token', 'email', 'username'];

    public function start(int $actor, bool $notify, int $expectedCount): ApiTokenRegeneration
    {
        $targets = User::query()->manageableBy($actor);
        $maxId = (int) (clone $targets)->max('id');
        $total = $targets->where('id', '<=', $maxId)->count();
        if ($total !== $expectedCount || ! $total) {
            throw ValidationException::withMessages(['total' => 'The number of eligible accounts changed. Reopen the confirmation to review it.']);
        }

        try {
            $run = ApiTokenRegeneration::create([
                'admin_user_id' => $actor, 'active' => true, 'notify_users' => $notify,
                'max_user_id' => $maxId, 'total' => $total,
            ]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['confirmation' => 'A site-wide regeneration is already in progress.']);
        }

        Log::channel('admin')->notice('Admin requested site-wide API token regeneration', [
            'admin_user_id' => $actor, 'run_id' => $run->id, 'total' => $total, 'notify_users' => $notify,
        ]);

        return $run->refresh();
    }

    /**
     * @param  list<int>  $ids
     * @return array{regenerated: int, skipped: int, failed: int, notice_failures: int}
     */
    public function selected(int $actor, array $ids, bool $notify): array
    {
        try {
            [$users, $failed] = DB::transaction(function () use ($actor, $ids): array {
                $users = User::query()->manageableBy($actor)->whereKey($ids)
                    ->orderBy('id')->lockForUpdate()->get(self::USER_COLUMNS);

                return $this->rotate($users);
            });
        } catch (QueryException $error) {
            // The database error can include the generated token in its query bindings.
            Log::channel('admin')->error('API token regeneration failed', [
                'admin_user_id' => $actor, 'target_user_ids' => $ids, 'notify_users' => $notify,
                'exception' => $error::class,
            ]);
            throw ValidationException::withMessages(['user_ids' => 'Unable to save the new API tokens. Check the admin log.']);
        }

        $notices = $this->report($actor, $users, $failed, $notify);

        return [
            'regenerated' => $users->count(), 'skipped' => count($ids) - $users->count() - count($failed),
            'failed' => count($failed), 'notice_failures' => $notices,
        ];
    }

    public function processBatch(int $runId): bool
    {
        // The cursor and token changes commit together. Replaying an interrupted command
        // can only pick up users beyond the last committed batch.
        $batch = DB::transaction(function () use ($runId): ?array {
            $run = ApiTokenRegeneration::query()->where('active', true)->lockForUpdate()->find($runId);
            if (! $run) {
                return null;
            }

            $targets = User::query()->manageableBy($run->admin_user_id)
                ->where('id', '>', $run->last_user_id)->where('id', '<=', $run->max_user_id)
                ->orderBy('id')->limit(self::BATCH_SIZE)->lockForUpdate()->get(self::USER_COLUMNS);
            [$users, $failed] = $this->rotate($targets);
            $run->last_user_id = $targets->last()->id ?? $run->max_user_id;
            $run->regenerated += $users->count();
            $run->failed += count($failed);
            $run->retrying = false;
            if ($targets->count() < self::BATCH_SIZE || $run->last_user_id === $run->max_user_id) {
                $run->active = null;
            }
            $run->save();

            return [$run, $users, $failed];
        });

        if (! $batch) {
            return false;
        }
        [$run, $users, $failed] = $batch;
        $noticeFailures = $this->report($run->admin_user_id, $users, $failed, $run->notify_users, $runId);
        if ($noticeFailures) {
            $run->increment('notice_failures', $noticeFailures);
        }
        if (! $run->active) {
            Log::channel('admin')->notice('Finished site-wide API token regeneration', [
                'run_id' => $runId, 'admin_user_id' => $run->admin_user_id, ...$run->progress(),
            ]);
        }

        return (bool) $run->active;
    }

    /**
     * @param  Collection<int, User>  $targets
     * @return array{Collection<int, User>, list<int>}
     */
    private function rotate(Collection $targets): array
    {
        $failed = [];
        $changed = new Collection;
        foreach ($targets as $user) {
            // Admin maintenance must not reset the inactivity clock. Keep model events
            // enabled so UserApiCacheObserver evicts both versions of the API credentials.
            if (User::withoutTimestamps(fn (): bool => $user->regenerateApiToken())) {
                $changed->push($user);
            } else {
                $failed[] = $user->id;
            }
        }

        return [$changed, $failed];
    }

    /**
     * Run only after commit. Failed email dispatches must never replay a token change.
     *
     * @param  Collection<int, User>  $users
     * @param  list<int>  $failed
     */
    private function report(int $actor, Collection $users, array $failed, bool $notify, ?int $runId = null): int
    {
        $noticeFailures = [];
        if ($notify) {
            foreach ($users as $user) {
                try {
                    $user->notify(new ApiTokenRegenerated);
                } catch (Throwable) {
                    $noticeFailures[] = $user->id;
                }
            }
        }

        Log::channel('admin')->notice('Admin regenerated API tokens', [
            'admin_user_id' => $actor, 'run_id' => $runId, 'target_user_ids' => $users->modelKeys(),
            'failed_user_ids' => $failed, 'notify_users' => $notify, 'notice_failure_ids' => $noticeFailures,
        ]);

        return count($noticeFailures);
    }
}
