<?php

declare(strict_types=1);

namespace App\Models\Forum;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $author_id
 * @property int $thread_id
 * @property int|null $post_id
 * @property int $sequence
 * @property string $content
 * @property string $content_format
 * @property Carbon|null $approved_at
 * @property-read Thread $thread
 * @property-read Post|null $parent
 */
final class Post extends Model
{
    use SoftDeletes;

    protected $table = 'forum_posts';

    protected $fillable = ['author_id', 'post_id', 'sequence', 'content', 'content_format', 'approved_at'];

    protected function casts(): array
    {
        return ['approved_at' => 'datetime'];
    }

    /** @return BelongsTo<Thread, $this> */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class);
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<self, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'post_id');
    }

    /** @param Builder<self> $query */
    public function scopePublished(Builder $query): void
    {
        // The opening message is governed by thread approval.
        $query->where(fn ($q) => $q->where('sequence', 1)->orWhere('approved_at', '<=', now())
            ->orWhereHas('thread.category', fn ($category) => $category->where('post_approval_enabled', false)));
    }

    public function pending(): bool
    {
        return $this->sequence !== 1 && $this->thread->category->post_approval_enabled && ($this->approved_at === null || $this->approved_at->isFuture());
    }

    public function url(string $route = 'post.show'): string
    {
        return $this->thread->url($route, $this->id);
    }
}
