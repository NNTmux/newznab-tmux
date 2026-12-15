<?php

declare(strict_types=1);

namespace App\Models\Forum;

use Aimeos\Nestedset\NodeTrait;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $title
 * @property bool $accepts_threads
 * @property bool $thread_approval_enabled
 * @property bool $post_approval_enabled
 * @property int|null $parent_id
 * @property int $depth
 */
final class Category extends Model
{
    use NodeTrait;

    protected $table = 'forum_categories';

    protected $fillable = ['title', 'description', 'accepts_threads', 'is_private', 'thread_approval_enabled', 'post_approval_enabled', 'color_light_mode', 'color_dark_mode'];

    protected function casts(): array
    {
        return ['accepts_threads' => 'boolean', 'is_private' => 'boolean', 'thread_approval_enabled' => 'boolean', 'post_approval_enabled' => 'boolean'];
    }

    /** @return BelongsTo<Thread, $this> */
    public function latestThread(): BelongsTo
    {
        return $this->belongsTo(Thread::class, 'latest_active_thread_id')->published();
    }

    /**
     * @param  list<int>|null  $ids
     * @return array<int,self>
     */
    public static function lockForChanges(?array $ids = null): array
    {
        $query = self::query()->orderBy('id')->lockForUpdate();
        if ($ids !== null) {
            $query->whereKey($ids);
        }
        $categories = [];
        foreach ($query->getModels() as $category) {
            $categories[$category->id] = $category;
        }

        return $categories;
    }

    public function slug(): string
    {
        return Str::slug($this->title) ?: 'category';
    }

    public function url(string $route = 'category.show'): string
    {
        return route('forum.'.$route, [$this->id, $this->slug()]);
    }
}
