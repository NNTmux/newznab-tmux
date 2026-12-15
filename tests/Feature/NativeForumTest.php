<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\BlockAbusiveServices;
use App\Http\Middleware\DegradeWhenRedisUnreachable;
use App\Http\Middleware\DenyBlockedIps;
use App\Http\Middleware\EnforceSessionToken;
use App\Http\Middleware\LogoutDisabledUsers;
use App\Http\Middleware\TrustedDevice2FAMiddleware;
use App\Models\Forum\Category;
use App\Models\Forum\Post;
use App\Models\Forum\Thread;
use App\Models\User;
use App\Services\Forum\DiscussionQuery;
use App\View\Composers\GlobalDataComposer;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class NativeForumTest extends TestCase
{
    private User $member;

    private User $admin;

    private Category $category;

    public function createApplication()
    {
        $old = $_SERVER['FORUM_FRONTEND_ENABLED'] ?? null;
        $_SERVER['FORUM_FRONTEND_ENABLED'] = 'true';
        try {
            return parent::createApplication();
        } finally {
            if ($old === null) {
                unset($_SERVER['FORUM_FRONTEND_ENABLED']);
            } else {
                $_SERVER['FORUM_FRONTEND_ENABLED'] = $old;
            }
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->withoutMiddleware([BlockAbusiveServices::class, DegradeWhenRedisUnreachable::class, DenyBlockedIps::class, EnforceSessionToken::class, LogoutDisabledUsers::class, TrustedDevice2FAMiddleware::class]);
        $this->mock(GlobalDataComposer::class)->shouldReceive('compose')->zeroOrMoreTimes();
        view()->share('userTheme', 'light');
        view()->share('loggedin', true);
        view()->share('userColorScheme', 'blue');
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        DB::unprepared(<<<'SQL'
            CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, roles_id INTEGER, deleted_at TEXT);
            CREATE TABLE roles (id INTEGER PRIMARY KEY, name TEXT, guard_name TEXT);
            CREATE TABLE permissions (id INTEGER PRIMARY KEY, name TEXT, guard_name TEXT);
            CREATE TABLE role_has_permissions (permission_id INTEGER, role_id INTEGER);
            CREATE TABLE model_has_permissions (permission_id INTEGER, model_id INTEGER, model_type TEXT);
            CREATE TABLE forum_categories (id INTEGER PRIMARY KEY, title TEXT, description TEXT, accepts_threads INTEGER DEFAULT 1,
                newest_thread_id INTEGER, latest_active_thread_id INTEGER, thread_count INTEGER DEFAULT 0, post_count INTEGER DEFAULT 0,
                is_private INTEGER DEFAULT 0, thread_approval_enabled INTEGER DEFAULT 0, post_approval_enabled INTEGER DEFAULT 0,
                created_at TEXT, updated_at TEXT, _lft INTEGER DEFAULT 0, _rgt INTEGER DEFAULT 0, parent_id INTEGER,
                color_light_mode TEXT, color_dark_mode TEXT, depth INTEGER DEFAULT 0);
            CREATE TABLE forum_threads (id INTEGER PRIMARY KEY, title TEXT, category_id INTEGER, author_id INTEGER,
                first_post_id INTEGER, last_post_id INTEGER, locked INTEGER DEFAULT 0, pinned INTEGER DEFAULT 0, reply_count INTEGER DEFAULT 0,
                approved_at TEXT, created_at TEXT, updated_at TEXT, deleted_at TEXT);
            CREATE TABLE forum_posts (id INTEGER PRIMARY KEY, thread_id INTEGER, author_id INTEGER, post_id INTEGER,
                sequence INTEGER, content TEXT, approved_at TEXT, created_at TEXT, updated_at TEXT, deleted_at TEXT);
            CREATE TABLE forum_threads_read (thread_id INTEGER, user_id INTEGER, created_at TEXT, updated_at TEXT);
        SQL);
        (require database_path('migrations/2026_12_15_120000_add_content_format_to_forum_posts.php'))->up();
        $this->member = $this->member(1);
        $this->admin = $this->member(2, 'Admin');
        $this->category = Category::create(['title' => 'Welcome', 'accepts_threads' => true, 'is_private' => true]);
    }

    private function member(int $id, string $role = 'User'): User
    {
        DB::table('users')->insert(['id' => $id, 'username' => 'Member'.$id, 'roles_id' => $id]);
        DB::table('roles')->insert(['id' => $id, 'name' => $role, 'guard_name' => 'web']);
        $user = User::factory()->make(['id' => $id, 'username' => 'Member'.$id, 'roles_id' => $id]);
        $user->setRelation('roles', new Collection([Role::findOrFail($id)]));

        return $user;
    }

    private function discussion(): Thread
    {
        $this->actingAs($this->member)->post($this->category->url('thread.store'), ['title' => 'Hello forum', 'content' => "Line one\nLine two"])->assertRedirect()->assertSessionHasNoErrors();

        return Thread::latest('id')->firstOrFail();
    }

    public function test_only_verified_members_can_read_and_the_forum_api_is_retired(): void
    {
        $this->get('/forum')->assertRedirect(route('login'));
        $this->assertFalse(app('router')->has('forum.api.category.index'));
        $this->actingAs(User::factory()->unverified()->make())->get('/forum')->assertRedirect(route('verification.notice'));
        $this->actingAs($this->member)->get('/forum')->assertOk()->assertSee('Welcome');
        $this->get('/forum/manage')->assertForbidden();
        $this->get('/forum/api/category')->assertNotFound();
    }

    public function test_discussion_pages_reply_links_and_read_markers(): void
    {
        $this->actingAs($this->member)->get($this->category->url('thread.create'))->assertOk();
        $thread = $this->discussion();
        $this->get('/forum')->assertOk()->assertSee('Hello forum')->assertSee('data-unread-category', false);
        $this->get($this->category->url())->assertOk()->assertSee('Hello forum');
        $this->get('/forum/unread')->assertOk()->assertSee('Hello forum');
        $this->get($thread->url())->assertOk()->assertSee('Line one<br>', false);
        $this->get('/forum/unread')->assertDontSee('Hello forum');
        $this->get('/forum')->assertDontSee('data-unread-category', false);
        $this->get($thread->url('post.create', $thread->first_post_id))->assertOk()->assertSee('Line one');
        $this->post($thread->url('post.store'), ['post' => $thread->first_post_id, 'content' => '<p><strong>Hello</strong><script>bad()</script><a href="javascript:bad()">link</a></p>', 'format' => 'html'])->assertSessionHasNoErrors();
        $reply = Post::latest('id')->firstOrFail();
        $this->assertSame(2, $reply->sequence);
        $this->assertStringNotContainsString('bad()', $reply->content);
        $this->assertSame(2, $this->category->fresh()->post_count);
        $this->assertSame(1, $thread->fresh()->reply_count);
        $this->get('/forum/unread')->assertSee('Hello forum');
        $this->patch('/forum/unread/mark-as-read')->assertRedirect();
        $this->get('/forum/unread')->assertDontSee('Hello forum');
        $this->get('/forum')->assertDontSee('data-unread-category', false);
        $this->get($thread->url())->assertOk()->assertSee('<strong>Hello</strong>', false);
        $this->get($reply->url())->assertRedirect($thread->url().'?page=1#post-2');
        $this->get($reply->url('post.edit'))->assertOk();
        $this->patch($reply->url('post.update'), ['content' => 'Edited reply'])->assertRedirect();
        $this->assertSame('Edited reply', $reply->fresh()->content);
        $this->post($thread->url('thread.rename'), ['title' => 'New title'])->assertRedirect();
        $this->get($thread->url().'?page=1')->assertRedirect($thread->fresh()->url().'?page=1');
        $this->assertSame(1, $thread->reads()->count());
    }

    public function test_moderation_and_quotes_respect_visibility_and_thread_ownership(): void
    {
        $this->category->update(['thread_approval_enabled' => true, 'post_approval_enabled' => true]);
        $thread = $this->discussion();
        $other = $this->member(3);
        $this->assertSame(0, $this->category->fresh()->post_count);
        $this->actingAs($other)->get($thread->url())->assertForbidden();
        $this->get('/forum/recent')->assertDontSee('Hello forum');
        $this->post('/forum/bulk/thread', ['action' => 'approve', 'ids' => [$thread->id]])->assertForbidden();
        $this->actingAs($this->admin)->get('/forum/pending-approval/threads')->assertOk()->assertSee('Hello forum');
        $this->post('/forum/bulk/thread', ['action' => 'approve', 'ids' => [$thread->id]])->assertRedirect();
        $this->actingAs($this->member)->post($thread->url('post.store'), ['content' => 'Pending reply'])->assertRedirect();
        $reply = Post::latest('id')->firstOrFail();
        $this->actingAs($other)->get($thread->url())->assertOk()->assertDontSee('Pending reply');
        $this->post($thread->url('post.store'), ['content' => 'Attempt to quote', 'post' => $reply->id])->assertForbidden();
        $this->actingAs($this->admin)->get('/forum/pending-approval/posts')->assertOk()->assertSee('Pending reply');
        $this->post('/forum/bulk/post', ['action' => 'approve', 'ids' => [$reply->id]])->assertRedirect();
        $this->actingAs($other)->get($thread->url())->assertSee('Pending reply');
        $this->delete($reply->url('post.delete'))->assertForbidden();
        $this->actingAs($this->admin)->post('/forum/bulk/thread', ['action' => 'lock', 'ids' => [$thread->id]])->assertRedirect();
        $this->actingAs($this->member)->post($thread->url('post.store'), ['content' => 'Denied'])->assertForbidden();
        $this->actingAs($this->admin)->post($thread->url('post.store'), ['content' => 'Admin reply', 'post' => $reply->id])->assertRedirect();
        $this->post('/forum/bulk/post', ['action' => 'unapprove', 'ids' => [$reply->id]])->assertRedirect();
        $this->actingAs($other)->get($thread->url())->assertSee('Admin reply')->assertDontSee('Pending reply');
    }

    public function test_category_management_and_bulk_actions(): void
    {
        $thread = $this->discussion();
        $this->actingAs($this->admin)->get('/forum/manage')->assertOk();
        $data = ['title' => 'Other <test>', 'accepts_threads' => 1, 'is_private' => 0, 'post_approval_enabled' => 0, 'thread_approval_enabled' => 0];
        $this->post('/forum/c/create', $data)->assertSessionHasNoErrors();
        $destination = Category::where('title', $data['title'])->firstOrFail();
        $this->get('/forum/manage?edit='.$destination->id)->assertOk()->assertSee('Other &lt;test&gt;', false);
        $this->post('/forum/bulk/category/reorder', ['id' => $destination->id, 'direction' => 'up'])->assertRedirect();
        $this->assertSame(1, $destination->fresh()->_lft);
        $this->patch($destination->url('category.update'), $data + ['parent_id' => $this->category->id])->assertSessionHasNoErrors();
        $this->assertSame(1, $destination->fresh()->depth);
        $this->patch($this->category->url('category.update'), $data + ['parent_id' => $destination->id])->assertSessionHasErrors('parent_id');
        $this->post('/forum/bulk/thread', ['action' => 'move', 'ids' => [$thread->id], 'destination' => $destination->id])->assertRedirect();
        $this->assertSame(0, $this->category->fresh()->thread_count);
        $this->assertSame(1, $destination->fresh()->thread_count);
        $this->get($thread->url())->assertOk();
        $this->delete($this->category->url('category.delete'))->assertSessionHasErrors('confirm');
        $this->delete($this->category->url('category.delete'), ['confirm' => 1])->assertRedirect();
        $this->assertSame(0, Post::withTrashed()->count());
        $this->assertSame(0, Category::count());
    }

    public function test_deletion_restore_purge_and_statistics_repair(): void
    {
        $thread = $this->discussion();
        $this->post($thread->url('post.store'), ['content' => 'Second message']);
        $reply = Post::latest('id')->firstOrFail();
        $this->get($reply->url('post.confirm-delete'))->assertOk();
        $this->delete($reply->url('post.delete'))->assertRedirect();
        $this->get($thread->url())->assertSee('This reply has been deleted.')->assertDontSee('Second message');
        $this->post($thread->url('post.store'), ['content' => 'Third message']);
        $this->assertSame(3, Post::max('sequence'));
        $this->post($reply->url('post.restore'))->assertRedirect();
        $thread->forceFill(['reply_count' => 99])->save();
        $this->artisan('forum:sync')->assertSuccessful();
        $this->assertSame(2, $thread->fresh()->reply_count);
        $this->delete($thread->url())->assertRedirect();
        $this->get('/forum/trash')->assertOk()->assertSee('Hello forum');
        $this->post($thread->url('thread.restore'))->assertRedirect();
        $this->delete($thread->url())->assertRedirect();
        $payload = ['action' => 'purge', 'ids' => [$thread->id]];
        $this->actingAs($this->admin)->post('/forum/bulk/thread', $payload)->assertSessionHasErrors('confirm');
        $this->post('/forum/bulk/thread', $payload + ['confirm' => 1])->assertRedirect();
        $this->assertSame(0, Thread::withTrashed()->count());
        $this->assertSame(0, Post::withTrashed()->count());
    }

    public function test_legacy_text_and_approval_settings_survive_upgrades(): void
    {
        $migration = require database_path('migrations/2026_12_15_120000_add_content_format_to_forum_posts.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('forum_posts', 'content_format'));
        $thread = Thread::create(['author_id' => 1, 'title' => 'Legacy', 'category_id' => $this->category->id]);
        $post = $thread->posts()->create(['author_id' => 1, 'sequence' => 1, 'content' => '<strong>Keep literal</strong>']);
        $migration->up();
        $this->assertSame('plain', $post->fresh()->content_format);
        $this->actingAs($this->admin)->get($thread->url())->assertSee('&lt;strong&gt;Keep literal&lt;/strong&gt;', false);
        $this->patch($this->category->url('category.update'), [
            'title' => 'Welcome', 'is_private' => 1, 'accepts_threads' => 1,
            'thread_approval_enabled' => 1, 'post_approval_enabled' => 1,
        ])->assertSessionHasNoErrors();
        $this->assertNotNull($thread->fresh()->approved_at);
        $this->actingAs($this->member(3))->get($thread->url())->assertOk();
    }

    public function test_posts_cannot_be_quoted_across_threads_and_links_follow_visible_pages(): void
    {
        config(['forum.per_page' => 1]);
        $thread = $this->discussion();
        $other = $this->discussion();
        $this->post($thread->url('post.store'), ['content' => 'Wrong thread', 'post' => $other->first_post_id])->assertNotFound();
        $this->get($thread->url('post.show', $other->first_post_id))->assertNotFound();
        $this->post($thread->url('post.store'), ['format' => 'html', 'content' => '<p>&nbsp;</p><script>bad()</script>'])->assertSessionHasErrors('content');
        $this->post($thread->url('post.store'), ['content' => 'Second page']);
        $reply = Post::latest('id')->firstOrFail();
        $this->get($reply->url())->assertRedirect($thread->url().'?page=2#post-2');
        $this->get($thread->url().'?page=2')->assertSee('Second page')->assertSee('id="post-2"', false);
        $this->get('/forum/c/'.$this->category->id.'-old')->assertRedirect($this->category->url());
    }

    public function test_bulk_operations_are_atomic_and_non_posting_categories_reject_threads(): void
    {
        $first = $this->discussion();
        $second = $this->discussion();
        $this->category->update(['accepts_threads' => false]);
        $this->post($this->category->url('thread.store'), ['title' => 'Denied', 'content' => 'No threads'])->assertForbidden();
        $this->actingAs($this->admin)->post('/forum/bulk/thread', ['ids' => [$first->id, 9999], 'action' => 'pin'])->assertNotFound();
        $this->assertFalse($first->fresh()->pinned);
        $this->post('/forum/bulk/thread', ['ids' => [$first->id, $second->id], 'action' => 'pin'])->assertRedirect();
        $this->assertSame(2, Thread::where('pinned', true)->count());
        $this->post('/forum/bulk/thread', ['ids' => [$first->id, $second->id], 'action' => 'unpin'])->assertRedirect();
        $this->assertSame(0, Thread::where('pinned', true)->count());
    }

    public function test_read_tracking_respects_age_and_an_intervening_reply(): void
    {
        $thread = $this->discussion();
        $reader = $this->member(3);
        $this->post($thread->url('post.store'), ['content' => 'Arrived after opening']);
        app(DiscussionQuery::class)->markRead($thread, $reader);
        $this->actingAs($reader)->get('/forum/unread')->assertSee('Hello forum');
        $this->travel(8)->days();
        $this->get('/forum/unread')->assertDontSee('Hello forum');
        $this->get('/forum')->assertDontSee('data-unread-category', false);
        $this->get('/forum/recent')->assertDontSee('Hello forum');
        $this->get($this->category->url())->assertSee('Hello forum');
        $this->travelBack();
    }
}
