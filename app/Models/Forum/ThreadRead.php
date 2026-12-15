<?php

declare(strict_types=1);

namespace App\Models\Forum;

use Illuminate\Database\Eloquent\Model;

final class ThreadRead extends Model
{
    protected $table = 'forum_threads_read';

    public $incrementing = false;

    protected $fillable = ['thread_id', 'user_id'];
}
