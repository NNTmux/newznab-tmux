<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UserRole;
use Carbon\CarbonInterface;
use Database\Factories\ContentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * App\Models\Content.
 *
 * @property int $id
 * @property string $title
 * @property string|null $url
 * @property string|null $body
 * @property string $metadescription
 * @property string $metakeywords
 * @property int $contenttype
 * @property int $status
 * @property int|null $ordinal
 * @property int $role
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property int|null $deleted_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property CarbonInterface|null $deleted_at
 * @property-read User|null $createdByUser
 * @property-read User|null $updatedByUser
 * @property-read User|null $deletedByUser
 *
 * @method static \Illuminate\Database\Eloquent\Builder|\App\Models\Content whereBody($value)
 * @method static \Illuminate\Database\Eloquent\Builder|\App\Models\Content whereContenttype($value)
 * @method static \Illuminate\Database\Eloquent\Builder|\App\Models\Content whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder|\App\Models\Content whereMetadescription($value)
 * @method static \Illuminate\Database\Eloquent\Builder|\App\Models\Content whereMetakeywords($value)
 * @method static \Illuminate\Database\Eloquent\Builder|\App\Models\Content whereOrdinal($value)
 * @method static \Illuminate\Database\Eloquent\Builder|\App\Models\Content whereRole($value)
 * @method static \Illuminate\Database\Eloquent\Builder|\App\Models\Content whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder|\App\Models\Content whereTitle($value)
 * @method static \Illuminate\Database\Eloquent\Builder|\App\Models\Content whereUrl($value)
 * @method static \Illuminate\Database\Eloquent\Builder|\App\Models\Content active()
 * @method static \Illuminate\Database\Eloquent\Builder|\App\Models\Content ofType($type)
 * @method static \Illuminate\Database\Eloquent\Builder|\App\Models\Content forRole($role)
 * @method static \Illuminate\Database\Eloquent\Builder|\App\Models\Content frontPage()
 * @method static \Illuminate\Database\Eloquent\Builder|\App\Models\Content ordered()
 *
 * @mixin \Eloquent
 *
 * @method static \Illuminate\Database\Eloquent\Builder|\App\Models\Content newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder|\App\Models\Content newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder|\App\Models\Content query()
 */
class Content extends Model
{
    /** @use HasFactory<ContentFactory> */
    use HasFactory;

    use SoftDeletes;

    // Content type constants
    public const TYPE_USEFUL = 1;

    public const TYPE_INDEX = 3;

    // Status constants
    public const STATUS_ENABLED = 1;

    public const STATUS_DISABLED = 0;

    // Role constants (aligned with User roles)
    public const ROLE_EVERYONE = 0;

    public const ROLE_LOGGED_IN = 1;

    public const ROLE_ADMIN = 2;

    /**
     * Cache key of the sidebar's Useful Links. It holds every enabled link, whoever may
     * see it, so readers must filter the list with isVisibleToRole().
     */
    public const USEFUL_LINKS_CACHE_KEY = 'content_useful_links';

    /**
     * @var string
     */
    protected $table = 'content';

    /**
     * @var array<string>
     */
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'contenttype' => 'integer',
            'status' => 'integer',
            'ordinal' => 'integer',
            'role' => 'integer',
            'created_by' => 'integer',
            'updated_by' => 'integer',
            'deleted_by' => 'integer',
        ];
    }

    /**
     * The admin who created the row. Null for rows that predate author stamps.
     *
     * @return BelongsTo<User, $this>
     */
    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    /**
     * The admin who last edited the row or switched it on or off.
     *
     * @return BelongsTo<User, $this>
     */
    public function updatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by')->withTrashed();
    }

    /**
     * The admin who moved the row to the trash.
     *
     * @return BelongsTo<User, $this>
     */
    public function deletedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by')->withTrashed();
    }

    /**
     * Scope: Get only active content.
     *
     * @param  Builder<Content>  $query
     * @return Builder<Content>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ENABLED);
    }

    /**
     * Scope: Get content of a specific type.
     *
     * @param  Builder<Content>  $query
     * @return Builder<Content>
     */
    public function scopeOfType(Builder $query, int $type): Builder
    {
        return $query->where('contenttype', $type);
    }

    /**
     * Scope: Get content accessible by a specific role.
     *
     * @param  Builder<Content>  $query
     * @return Builder<Content>
     */
    public function scopeForRole(Builder $query, int $role): Builder
    {
        // Admins and moderators can see everything
        if (\in_array($role, [UserRole::ADMIN->value, UserRole::MODERATOR->value], true)) {
            return $query;
        }

        // Others can only see content for their role or everyone
        return $query->where(function ($q) use ($role) {
            $q->where('role', self::ROLE_EVERYONE)
                ->orWhere('role', $role);
        });
    }

    /**
     * The role to pass to forRole() and isVisibleToRole() for a viewer: a UserRole value for
     * admins and moderators, who see everything, otherwise one of the ROLE_* audiences.
     */
    public static function viewerRole(?User $user): int
    {
        if ($user === null) {
            return self::ROLE_EVERYONE;
        }

        if ($user->hasRole('Admin')) {
            return UserRole::ADMIN->value;
        }

        if ($user->hasRole('Moderator')) {
            return UserRole::MODERATOR->value;
        }

        return self::ROLE_LOGGED_IN;
    }

    /**
     * Whether a viewer with the given viewerRole() may see this content. The in-memory
     * twin of scopeForRole(), for lists that were loaded once and cached for everyone.
     */
    public function isVisibleToRole(int $role): bool
    {
        if (\in_array($role, [UserRole::ADMIN->value, UserRole::MODERATOR->value], true)) {
            return true;
        }

        return $this->role === self::ROLE_EVERYONE || $this->role === $role;
    }

    /**
     * The body as it is printed on the site: entity-decoded, and without the literal
     * quotes the original seeder stored around its text.
     */
    public function renderedBody(): string
    {
        return html_entity_decode(self::withoutSeederQuotes($this->body));
    }

    /**
     * The meta description without the literal quotes the original seeder stored.
     */
    public function metaDescriptionText(): string
    {
        return self::withoutSeederQuotes($this->metadescription);
    }

    private static function withoutSeederQuotes(?string $value): string
    {
        return trim((string) $value, '\'"');
    }

    /**
     * A short plain-text preview of the body for lists: no markup, scripts or styles.
     */
    public function excerpt(int $limit = 140): string
    {
        $html = (string) preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $this->renderedBody());
        // A space before each tag keeps the words of adjacent blocks apart once tags are gone.
        $text = html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES | ENT_HTML5);
        $text = trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $text));

        return Str::limit($text, $limit);
    }

    /**
     * Scope: narrow the admin list. Empty values do not filter.
     *
     * @param  Builder<Content>  $query
     * @param  array{search?: string, status?: string, role?: string}  $filters
     * @return Builder<Content>
     */
    public function scopeFilter(Builder $query, array $filters): Builder
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $status = (string) ($filters['status'] ?? '');
        $role = (string) ($filters['role'] ?? '');

        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(function (Builder $match) use ($like): void {
                $match->where('title', 'like', $like)->orWhere('body', 'like', $like);
            });
        }

        if ($status !== '') {
            $query->where('status', (int) $status);
        }

        if ($role !== '') {
            $query->where('role', (int) $role);
        }

        return $query;
    }

    /**
     * Scope: Order content by type and ordinal within each type.
     *
     * @param  Builder<Content>  $query
     * @return Builder<Content>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query
            ->orderBy('contenttype')
            ->orderByRaw('COALESCE(ordinal, 1000000) ASC, id ASC');
    }

    /**
     * Scope: Get front page content.
     *
     * @param  Builder<Content>  $query
     * @return Builder<Content>
     */
    public function scopeFrontPage(Builder $query): Builder
    {
        return $query->active()
            ->ofType(self::TYPE_INDEX)
            ->ordered();
    }

    /**
     * Get content type label.
     */
    public function getContentTypeLabel(): string
    {
        return match ($this->contenttype) {
            self::TYPE_USEFUL => 'Useful Link',
            self::TYPE_INDEX => 'Homepage',
            default => 'Unknown',
        };
    }

    /**
     * Get role label.
     */
    public function getRoleLabel(): string
    {
        return match ($this->role) {
            self::ROLE_EVERYONE => 'Everyone',
            self::ROLE_LOGGED_IN => 'Logged in Users',
            self::ROLE_ADMIN => 'Admins',
            default => 'Unknown',
        };
    }

    /**
     * Name of the admin who last edited the row, or who created it when it was never
     * edited. "System" when no author was recorded (seeded rows, rows older than the stamps).
     */
    public function lastEditorName(): string
    {
        return $this->updatedByUser->username ?? $this->createdByUser->username ?? 'System';
    }

    /**
     * Check if content is active.
     */
    public function isActive(): bool
    {
        return $this->status === self::STATUS_ENABLED;
    }

    /**
     * Check if content is a homepage type.
     */
    public function isHomepage(): bool
    {
        return $this->contenttype === self::TYPE_INDEX;
    }

    /**
     * Resolve the content URL: external URLs are used as-is (domains without
     * protocol get https://), internal paths are prefixed with the site URL.
     *
     * @return Attribute<string|null, never>
     */
    protected function resolvedUrl(): Attribute
    {
        return Attribute::make(
            get: function (): ?string {
                $url = $this->url;

                if (empty($url)) {
                    return null;
                }

                if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
                    return $url;
                }

                // Domain pattern without protocol (e.g. google.com, chatgpt.ai)
                if (! str_starts_with($url, '/') && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9-]*\.[a-zA-Z]{2,}/', $url)) {
                    return 'https://'.$url;
                }

                return url($url);
            }
        );
    }

    /**
     * Whether the content URL points to an external site.
     *
     * @return Attribute<bool, never>
     */
    protected function isExternalUrl(): Attribute
    {
        return Attribute::make(
            get: function (): bool {
                $url = $this->url;

                if (empty($url)) {
                    return false;
                }

                return str_starts_with($url, 'http://')
                    || str_starts_with($url, 'https://')
                    || (! str_starts_with($url, '/') && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9-]*\.[a-zA-Z]{2,}/', $url));
            }
        );
    }
}
