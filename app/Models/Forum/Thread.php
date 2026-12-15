<?php

declare(strict_types=1);

namespace App\Models\Forum;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $title
 * @property int $category_id
 * @property int $author_id
 * @property int|null $first_post_id
 * @property int|null $last_post_id
 * @property bool $locked
 * @property bool $pinned
 * @property Carbon|null $approved_at
 * @property-read Category $category
 */
final class Thread extends Model
{
    use SoftDeletes;

    protected $table = 'forum_threads';

    protected $fillable = ['title', 'author_id', 'category_id', 'locked', 'pinned', 'approved_at'];

    protected function casts(): array
    {
        return ['approved_at' => 'datetime', 'locked' => 'boolean', 'pinned' => 'boolean'];
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<Post, $this> */
    public function posts(): HasMany
    {
        return $this->hasMany(Post::class);
    }

    /** @return BelongsTo<Post, $this> */
    public function firstPost(): BelongsTo
    {
        return $this->belongsTo(Post::class, 'first_post_id');
    }

    /** @return HasMany<ThreadRead, $this> */
    public function reads(): HasMany
    {
        return $this->hasMany(ThreadRead::class);
    }

    /** @param Builder<self> $query */
    public function scopePublished(Builder $query): void
    {
        $query->where(fn ($q) => $q->where('approved_at', '<=', now())
            ->orWhereHas('category', fn ($category) => $category->where('thread_approval_enabled', false)));
    }

    public function pending(): bool
    {
        return $this->category->thread_approval_enabled && ($this->approved_at === null || $this->approved_at->isFuture());
    }

    public function slug(): string
    {
        return Str::slug($this->title) ?: 'thread';
    }

    public function url(string $route = 'thread.show', ?int $post = null): string
    {
        $parameters = [$this->id, $this->slug()];
        if ($post !== null) {
            $parameters['post_id'] = $post;
        }

        return route('forum.'.$route, $parameters);
    }
}
