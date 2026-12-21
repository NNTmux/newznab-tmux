<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property bool|null $active
 * @property int $admin_user_id
 * @property bool $notify_users
 * @property int $max_user_id
 * @property int $last_user_id
 * @property int $total
 * @property int $regenerated
 * @property int $failed
 * @property int $notice_failures
 * @property bool $retrying
 */
final class ApiTokenRegeneration extends Model
{
    protected $fillable = ['active', 'admin_user_id', 'notify_users', 'max_user_id', 'total'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'notify_users' => 'boolean', 'retrying' => 'boolean'];
    }

    /** @return array<string, bool|int|string> */
    public function progress(): array
    {
        $processed = $this->regenerated + $this->failed;

        return [
            'active' => (bool) $this->active,
            'status' => match (true) {
                ! $this->active => 'Completed',
                $this->retrying => 'Interrupted, retrying on the next scheduler run',
                $this->last_user_id === 0 => 'Waiting for the scheduler',
                default => 'In progress',
            },
            'total' => max($processed, $this->total),
            'regenerated' => $this->regenerated,
            'failed' => $this->failed,
            'skipped' => $this->active ? 0 : max(0, $this->total - $processed),
            'notice_failures' => $this->notice_failures,
            'started' => $this->created_at->format('d M Y H:i'),
        ];
    }
}
