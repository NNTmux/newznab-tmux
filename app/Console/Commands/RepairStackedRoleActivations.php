<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Models\UserRoleHistory;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Queued role purchases used to be activated with the role's default duration instead of the
 * purchased one. This finds those activations and restores the expiry their purchase promised.
 */
#[AsCommand(name: 'role:repair-stacked-activations')]
class RepairStackedRoleActivations extends Command
{
    /** The expiry is still the one the short activation set. */
    private const string ACTION_FIX = 'fix';

    /** The expiry no longer matches the activation, so an admin has to decide. */
    private const string ACTION_REVIEW = 'review';

    /** The expiry already is the promised one. */
    private const string ACTION_CORRECTED = 'corrected';

    /** An expiry this close to the promised one counts as already corrected. */
    private const int CORRECTED_TOLERANCE_SECONDS = 86400;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'role:repair-stacked-activations
                            {--force : Apply the fixes instead of only listing them}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Restore the expiry of queued role purchases that were activated with less time than was bought';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $force = (bool) $this->option('force');
        $roleNames = Role::query()->pluck('name', 'id');
        $rows = [];
        $counts = [self::ACTION_FIX => 0, self::ACTION_REVIEW => 0, self::ACTION_CORRECTED => 0];

        $activations = UserRoleHistory::query()
            ->where('change_reason', 'stacked_role_activated')
            ->whereNotNull('old_expiry_date')
            ->whereNotNull('new_expiry_date')
            ->orderBy('id')
            ->get();

        foreach ($activations as $activation) {
            $activatedExpiry = Carbon::parse($activation->new_expiry_date);
            $promisedExpiry = $this->promisedExpiryFor($activation);

            if ($promisedExpiry === null || ! $promisedExpiry->gt($activatedExpiry)) {
                continue;
            }

            $user = User::withTrashed()->find($activation->user_id);
            if ($user === null) {
                continue;
            }

            $action = $this->actionFor($user, (int) $activation->new_role_id, $activatedExpiry, $promisedExpiry);
            $counts[$action]++;

            if ($action === self::ACTION_CORRECTED) {
                continue;
            }

            $shortSeconds = (int) $activatedExpiry->diffInSeconds($promisedExpiry);
            $correctExpiry = $action === self::ACTION_FIX
                ? $promisedExpiry
                : $user->rolechangedate?->copy()->addSeconds($shortSeconds);

            if ($action === self::ACTION_FIX && $force) {
                $this->applyFix($user, $activatedExpiry, $promisedExpiry);
            }

            $rows[] = [
                $user->id,
                $user->username,
                $roleNames[$activation->new_role_id] ?? $activation->new_role_id,
                $activatedExpiry->toDateTimeString(),
                $promisedExpiry->toDateTimeString(),
                $user->trashed() ? 'deleted account' : ($user->rolechangedate?->toDateTimeString() ?? 'none'),
                (int) round($shortSeconds / 86400),
                $this->actionLabel($action, $force),
                $correctExpiry?->toDateTimeString() ?? '-',
            ];
        }

        if ($rows === []) {
            $this->info(sprintf('No short activations left to repair (%d already corrected).', $counts[self::ACTION_CORRECTED]));

            return Command::SUCCESS;
        }

        $this->table(
            ['User ID', 'Username', 'Role', 'Activated until', 'Purchased until', 'Expiry before this run', 'Days short', 'Action', 'Correct expiry'],
            $rows
        );

        $this->info(sprintf(
            '%d %s, %d need manual review, %d already corrected.',
            $counts[self::ACTION_FIX],
            $force ? 'fixed' : 'to fix',
            $counts[self::ACTION_REVIEW],
            $counts[self::ACTION_CORRECTED]
        ));

        if (! $force && $counts[self::ACTION_FIX] > 0) {
            $this->warn('Dry run: nothing was changed. Run again with --force to apply the fixes.');
        }

        return Command::SUCCESS;
    }

    /**
     * Expiry promised by the queued purchase that an activation row belongs to.
     */
    private function promisedExpiryFor(UserRoleHistory $activation): ?Carbon
    {
        $purchase = UserRoleHistory::query()
            ->where('user_id', $activation->user_id)
            ->where('new_role_id', $activation->new_role_id)
            ->where('change_reason', 'stacked_role_change')
            ->where('effective_date', $activation->old_expiry_date)
            ->where('id', '<', $activation->id)
            ->orderByDesc('id')
            ->first();

        return $purchase?->new_expiry_date === null ? null : Carbon::parse($purchase->new_expiry_date);
    }

    /**
     * Decide what to do with a short activation from the account's current state.
     */
    private function actionFor(User $user, int $activatedRoleId, Carbon $activatedExpiry, Carbon $promisedExpiry): string
    {
        $currentExpiry = $user->rolechangedate;

        if ($user->trashed() || $currentExpiry === null || $user->roles_id !== $activatedRoleId) {
            return self::ACTION_REVIEW;
        }

        if ($currentExpiry->equalTo($activatedExpiry)) {
            return self::ACTION_FIX;
        }

        return abs($currentExpiry->diffInSeconds($promisedExpiry)) <= self::CORRECTED_TOLERANCE_SECONDS
            ? self::ACTION_CORRECTED
            : self::ACTION_REVIEW;
    }

    /**
     * Set the promised expiry and record the correction in the role history.
     */
    private function applyFix(User $user, Carbon $activatedExpiry, Carbon $promisedExpiry): void
    {
        DB::transaction(function () use ($user, $activatedExpiry, $promisedExpiry): void {
            $user->update(['rolechangedate' => $promisedExpiry]);

            UserRoleHistory::recordRoleChange(
                userId: $user->id,
                oldRoleId: $user->roles_id,
                newRoleId: $user->roles_id,
                oldExpiryDate: $activatedExpiry,
                newExpiryDate: $promisedExpiry,
                effectiveDate: now(),
                isStacked: false,
                changeReason: 'stacked_expiry_repaired',
                changedBy: null
            );
        });
    }

    private function actionLabel(string $action, bool $force): string
    {
        if ($action === self::ACTION_REVIEW) {
            return 'review by hand';
        }

        return $force ? 'fixed' : 'would fix';
    }
}
