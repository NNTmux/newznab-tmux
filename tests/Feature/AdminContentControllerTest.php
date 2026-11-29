<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\Google2FAMiddleware;
use App\Models\Content;
use App\Models\User;
use App\View\Composers\GlobalDataComposer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\CreatesContentTable;
use Tests\TestCase;

class AdminContentControllerTest extends TestCase
{
    use CreatesContentTable;

    private string $databasePath;

    /**
     * @var array<string, string|false>
     */
    private array $originalEnvironment = [];

    public function createApplication()
    {
        $this->databasePath = sys_get_temp_dir().'/nntmux-admin-content-test.sqlite';

        $this->originalEnvironment = [
            'APP_ENV' => getenv('APP_ENV'),
            'DB_CONNECTION' => getenv('DB_CONNECTION'),
            'DB_DATABASE' => getenv('DB_DATABASE'),
        ];

        if (file_exists($this->databasePath)) {
            unlink($this->databasePath);
        }

        $pdo = new PDO('sqlite:'.$this->databasePath);

        $this->setEnvironmentValue('APP_ENV', 'testing');
        $this->setEnvironmentValue('DB_CONNECTION', 'sqlite');
        $this->setEnvironmentValue('DB_DATABASE', $this->databasePath);

        $app = require __DIR__.'/../../bootstrap/app.php';

        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $this->databasePath,
            'mail.from.address' => 'noreply@example.test',
            'mail.from.name' => 'NNTmux Tests',
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
        ]);

        DB::purge();
        DB::reconnect();
        Cache::flush();

        $this->createSchema();
        $this->seedCategories();
        $this->resetGlobalComposerState();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->withoutMiddleware(Google2FAMiddleware::class);
    }

    protected function tearDown(): void
    {
        if ($this->databasePath !== '' && file_exists($this->databasePath)) {
            unlink($this->databasePath);
        }

        parent::tearDown();

        foreach ($this->originalEnvironment as $key => $value) {
            $this->setEnvironmentValue($key, $value === false ? null : $value);
        }
    }

    private function setEnvironmentValue(string $key, ?string $value): void
    {
        if ($value === null) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);

            return;
        }

        putenv($key.'='.$value);
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    public function test_admin_can_create_content_without_a_title(): void
    {
        $admin = $this->createUserWithRole('Admin');
        /** @var Authenticatable $authenticatedAdmin */
        $authenticatedAdmin = $admin;

        $response = $this->actingAs($authenticatedAdmin)->post(route('admin.content.store'), [
            'title' => '',
            'url' => 'about',
            'body' => '<p>Welcome to the new content page.</p>',
            'metadescription' => 'About page',
            'metakeywords' => 'about,nntmux',
            'contenttype' => Content::TYPE_USEFUL,
            'status' => Content::STATUS_ENABLED,
            'ordinal' => 0,
            'role' => Content::ROLE_EVERYONE,
        ]);

        $content = Content::query()->firstOrFail();

        $response->assertRedirect(route('admin.content.edit', $content));
        $response->assertSessionHas('success', 'Content created successfully');
        $this->assertSame('', $content->title);
        $this->assertSame('/about/', $content->url);
    }

    public function test_content_page_accepts_string_content_id_from_query(): void
    {
        $user = $this->createUserWithRole('User');
        /** @var Authenticatable $authenticatedUser */
        $authenticatedUser = $user;

        $content = $this->createContent([
            'title' => 'Useful Content',
            'body' => '<p>Visible body.</p>',
            'contenttype' => Content::TYPE_USEFUL,
            'status' => Content::STATUS_ENABLED,
            'role' => Content::ROLE_LOGGED_IN,
        ]);

        $response = $this->actingAs($authenticatedUser)->get(route('content', [
            'id' => (string) $content->id,
            'page' => 'content',
        ]));

        $response->assertOk();
        $response->assertSee('Useful Content');
    }

    public function test_homepage_hero_displays_the_authenticated_username_instead_of_the_site_name(): void
    {
        $user = $this->createUserWithRole('User');

        $this->createContent([
            'title' => 'Homepage Content',
            'body' => '<p>Homepage body.</p>',
            'contenttype' => Content::TYPE_INDEX,
            'status' => Content::STATUS_ENABLED,
            'role' => Content::ROLE_LOGGED_IN,
        ]);

        $response = $this->actingAs($user)->get(route('home'));

        $response->assertOk();
        $this->assertMatchesRegularExpression(
            '/<h1[^>]*>'.preg_quote($user->username, '/').'<\/h1>/',
            $response->getContent(),
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<h1[^>]*>NNTmux Test<\/h1>/',
            $response->getContent(),
        );
    }

    public function test_create_form_marks_title_as_optional(): void
    {
        $admin = $this->createUserWithRole('Admin');
        /** @var Authenticatable $authenticatedAdmin */
        $authenticatedAdmin = $admin;

        $response = $this->actingAs($authenticatedAdmin)->get(route('admin.content.create'));

        $response->assertOk();
        $response->assertSee('Leave blank to save content without a page title.');
        $response->assertDontSee('name="title" required', false);
    }

    public function test_edit_form_marks_title_as_optional(): void
    {
        $admin = $this->createUserWithRole('Admin');
        /** @var Authenticatable $authenticatedAdmin */
        $authenticatedAdmin = $admin;

        $content = Content::query()->create([
            'title' => 'Existing Content Title',
            'url' => '/existing/',
            'body' => '<p>Existing body</p>',
            'metadescription' => 'Existing description',
            'metakeywords' => 'existing',
            'contenttype' => Content::TYPE_USEFUL,
            'status' => Content::STATUS_ENABLED,
            'ordinal' => 1,
            'role' => Content::ROLE_EVERYONE,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs($authenticatedAdmin)->get(route('admin.content.edit', $content));

        $response->assertOk();
        $response->assertSee('Leave blank to save content without a page title.');
        $response->assertDontSee('name="title" required', false);
    }

    public function test_admin_can_update_existing_content_without_a_title(): void
    {
        $admin = $this->createUserWithRole('Admin');
        /** @var Authenticatable $authenticatedAdmin */
        $authenticatedAdmin = $admin;

        $content = Content::query()->create([
            'title' => 'Existing Content Title',
            'url' => '/existing/',
            'body' => '<p>Existing body</p>',
            'metadescription' => 'Existing description',
            'metakeywords' => 'existing',
            'contenttype' => Content::TYPE_USEFUL,
            'status' => Content::STATUS_ENABLED,
            'ordinal' => 1,
            'role' => Content::ROLE_EVERYONE,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->from(route('admin.content.edit', $content))
            ->actingAs($authenticatedAdmin)
            ->put(route('admin.content.update', $content), [
                'title' => '',
                'url' => 'existing',
                'body' => '<p>Updated body</p>',
                'metadescription' => 'Updated description',
                'metakeywords' => 'updated',
                'contenttype' => Content::TYPE_USEFUL,
                'status' => Content::STATUS_ENABLED,
                'ordinal' => 1,
                'role' => Content::ROLE_EVERYONE,
            ]);

        $response->assertRedirect(route('admin.content.edit', $content));
        $response->assertSessionHas('success', 'Content updated successfully');
        $response->assertSessionDoesntHaveErrors();
        $this->assertSame('', $content->fresh()->title);
        $this->assertSame('/existing/', $content->fresh()->url);
    }

    public function test_admin_content_list_uses_untitled_fallback_for_blank_titles(): void
    {
        $admin = $this->createUserWithRole('Admin');
        /** @var Authenticatable $authenticatedAdmin */
        $authenticatedAdmin = $admin;

        $content = Content::query()->create([
            'title' => '',
            'url' => '/untitled/',
            'body' => '<p>Untitled body</p>',
            'metadescription' => 'Untitled description',
            'metakeywords' => 'untitled',
            'contenttype' => Content::TYPE_USEFUL,
            'status' => Content::STATUS_ENABLED,
            'ordinal' => 2,
            'role' => Content::ROLE_EVERYONE,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs($authenticatedAdmin)->get(route('admin.content.index'));

        $response->assertOk();
        $response->assertSee('Untitled');
        $response->assertSee('x-data="contentToggle"', false);
        $response->assertSee('action="'.route('admin.content.destroy', $content).'"', false);
    }

    public function test_deleting_content_moves_it_to_the_trash_and_records_who_did_it(): void
    {
        $admin = $this->createUserWithRole('Admin');
        /** @var Authenticatable $authenticatedAdmin */
        $authenticatedAdmin = $admin;

        $content = Content::query()->create([
            'title' => 'Delete Me',
            'url' => '/delete-me/',
            'body' => '<p>Delete me</p>',
            'metadescription' => 'Delete me description',
            'metakeywords' => 'delete',
            'contenttype' => Content::TYPE_USEFUL,
            'status' => Content::STATUS_ENABLED,
            'ordinal' => 3,
            'role' => Content::ROLE_EVERYONE,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs($authenticatedAdmin)
            ->from(route('admin.content.index'))
            ->delete(route('admin.content.destroy', $content));

        $response->assertRedirect(route('admin.content.index'));
        $response->assertSessionHas('success', 'Content moved to trash');
        $this->assertSoftDeleted('content', ['id' => $content->id, 'deleted_by' => $admin->id]);
    }

    public function test_admin_content_list_orders_by_lowest_ordinal_first_within_each_group(): void
    {
        $admin = $this->createUserWithRole('Admin');
        /** @var Authenticatable $authenticatedAdmin */
        $authenticatedAdmin = $admin;

        $this->createContent([
            'title' => 'Lower Ordinal',
            'ordinal' => 2,
        ]);

        $this->createContent([
            'title' => 'Higher Ordinal',
            'ordinal' => 9,
        ]);

        $this->createContent([
            'title' => 'Homepage First',
            'contenttype' => Content::TYPE_INDEX,
            'ordinal' => 1,
        ]);

        $this->createContent([
            'title' => 'Homepage Second',
            'contenttype' => Content::TYPE_INDEX,
            'ordinal' => 3,
        ]);

        $response = $this->actingAs($authenticatedAdmin)->get(route('admin.content.index'));

        $response->assertOk();
        $response->assertSeeInOrder(['Lower Ordinal', 'Higher Ordinal']);
        $response->assertSeeInOrder(['Homepage First', 'Homepage Second']);
    }

    public function test_admin_can_reorder_content_within_a_group_only(): void
    {
        $admin = $this->createUserWithRole('Admin');
        /** @var Authenticatable $authenticatedAdmin */
        $authenticatedAdmin = $admin;

        $first = $this->createContent([
            'title' => 'First',
            'ordinal' => 30,
        ]);

        $second = $this->createContent([
            'title' => 'Second',
            'ordinal' => 20,
        ]);

        $third = $this->createContent([
            'title' => 'Third',
            'ordinal' => 10,
        ]);

        $homepage = $this->createContent([
            'title' => 'Homepage Item',
            'contenttype' => Content::TYPE_INDEX,
            'ordinal' => 7,
        ]);

        $response = $this->actingAs($authenticatedAdmin)
            ->postJson(route('admin.content.reorder'), [
                'contenttype' => Content::TYPE_USEFUL,
                'ordered_ids' => [$third->id, $first->id, $second->id],
            ]);

        $response->assertOk();
        $response->assertJson([
            'success' => true,
            'message' => 'Content order updated successfully',
        ]);

        $this->assertSame(
            [$third->id, $first->id, $second->id],
            Content::query()->where('contenttype', Content::TYPE_USEFUL)->ordered()->pluck('id')->all()
        );
        $this->assertSame(1, $third->fresh()->ordinal);
        $this->assertSame(2, $first->fresh()->ordinal);
        $this->assertSame(3, $second->fresh()->ordinal);
        $this->assertSame(7, $homepage->fresh()->ordinal);
    }

    public function test_new_content_defaults_to_bottom_ordinal_within_its_group(): void
    {
        $admin = $this->createUserWithRole('Admin');
        /** @var Authenticatable $authenticatedAdmin */
        $authenticatedAdmin = $admin;

        $this->createContent([
            'title' => 'Top Content',
            'ordinal' => 8,
        ]);

        $this->createContent([
            'title' => 'Bottom Content',
            'ordinal' => 4,
        ]);

        $this->createContent([
            'title' => 'Homepage Content',
            'contenttype' => Content::TYPE_INDEX,
            'ordinal' => 99,
        ]);

        $response = $this->actingAs($authenticatedAdmin)->post(route('admin.content.store'), [
            'title' => 'Appended Content',
            'url' => 'appended',
            'body' => '<p>Appended body</p>',
            'metadescription' => 'Appended description',
            'metakeywords' => 'appended',
            'contenttype' => Content::TYPE_USEFUL,
            'status' => Content::STATUS_ENABLED,
            'role' => Content::ROLE_EVERYONE,
        ]);

        $content = Content::query()->where('title', 'Appended Content')->firstOrFail();

        $response->assertRedirect(route('admin.content.edit', $content));
        $this->assertSame(9, $content->ordinal);
    }

    public function test_deleting_content_does_not_reassign_remaining_ordinals(): void
    {
        $admin = $this->createUserWithRole('Admin');
        /** @var Authenticatable $authenticatedAdmin */
        $authenticatedAdmin = $admin;

        $remainingContent = $this->createContent([
            'title' => 'Keep Me',
            'ordinal' => 12,
        ]);

        $deletedContent = $this->createContent([
            'title' => 'Remove Me',
            'ordinal' => 5,
        ]);

        $this->actingAs($authenticatedAdmin)->delete(route('admin.content.destroy', $deletedContent));

        $this->assertSame(12, $remainingContent->fresh()->ordinal);
        $this->assertSoftDeleted('content', ['id' => $deletedContent->id]);
    }

    public function test_single_content_page_shows_its_body(): void
    {
        $user = $this->createUserWithRole('User');
        $content = Content::factory()->create(['title' => 'House Rules', 'body' => '<p>Be civil to each other.</p>']);

        $response = $this->actingAs($user)->get(route('content', ['id' => $content->id, 'page' => 'content']));

        $response->assertOk();
        $response->assertSee('<p>Be civil to each other.</p>', false);
        $response->assertDontSee('Read More');
    }

    public function test_content_page_that_the_viewer_may_not_see_is_not_found(): void
    {
        $user = $this->createUserWithRole('User');
        $content = Content::factory()->visibleTo(Content::ROLE_ADMIN)->create();

        $response = $this->actingAs($user)->get(route('content', ['id' => $content->id, 'page' => 'content']));

        $response->assertNotFound();
        $this->assertStringContainsString('text/html', (string) $response->headers->get('Content-Type'));
    }

    public function test_homepage_hides_admin_only_blocks_and_their_title_from_users(): void
    {
        $user = $this->createUserWithRole('User');
        Content::factory()->homepage()->visibleTo(Content::ROLE_ADMIN)->create([
            'title' => 'Staff Notice',
            'body' => '<p>Rotate the keys on Friday.</p>',
            'ordinal' => 1,
        ]);
        Content::factory()->homepage()->create(['title' => 'Welcome Everyone', 'ordinal' => 2]);

        $response = $this->actingAs($user)->get(route('home'));

        $response->assertOk();
        $response->assertSee('Welcome Everyone');
        $response->assertDontSee('Staff Notice');
        $response->assertDontSee('Rotate the keys on Friday.');
    }

    public function test_homepage_shows_admin_only_blocks_to_admins(): void
    {
        $admin = $this->createUserWithRole('Admin');
        Content::factory()->homepage()->visibleTo(Content::ROLE_ADMIN)->create(['body' => '<p>Rotate the keys on Friday.</p>']);

        $response = $this->actingAs($admin)->get(route('home'));

        $response->assertOk();
        $response->assertSee('Rotate the keys on Friday.');
    }

    public function test_homepage_without_visible_blocks_shows_the_empty_state(): void
    {
        $user = $this->createUserWithRole('User');
        Content::factory()->homepage()->visibleTo(Content::ROLE_ADMIN)->create();

        $response = $this->actingAs($user)->get(route('home'));

        $response->assertOk();
        $response->assertSee('No Content Available');
    }

    public function test_sidebar_hides_admin_only_links_from_users_even_after_an_admin_warmed_the_cache(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $user = $this->createUserWithRole('User');
        Content::factory()->homepage()->create();
        Content::factory()->visibleTo(Content::ROLE_ADMIN)->create(['title' => 'Staff Wiki']);
        Content::factory()->create(['title' => 'Public FAQ']);

        $this->actingAs($admin)->get(route('home'))->assertSee('Staff Wiki');
        $this->resetGlobalComposerState();
        $this->flushSession();
        $response = $this->actingAs($user)->get(route('home'));

        $this->assertTrue(Cache::has(Content::USEFUL_LINKS_CACHE_KEY));
        $response->assertSee('Public FAQ');
        $response->assertDontSee('Staff Wiki');
    }

    #[DataProvider('contentWrites')]
    public function test_every_admin_write_forgets_the_cached_sidebar_links(string $write): void
    {
        $admin = $this->createUserWithRole('Admin');
        $content = Content::factory()->create(['ordinal' => 1]);
        $fields = [
            'title' => 'Changed',
            'url' => 'changed',
            'contenttype' => Content::TYPE_USEFUL,
            'status' => Content::STATUS_ENABLED,
            'role' => Content::ROLE_EVERYONE,
        ];
        Cache::put(Content::USEFUL_LINKS_CACHE_KEY, 'stale', 300);
        $this->actingAs($admin);

        match ($write) {
            'create' => $this->post(route('admin.content.store'), $fields),
            'update' => $this->put(route('admin.content.update', $content), $fields),
            'toggle' => $this->patch(route('admin.content.toggle', $content)),
            'reorder' => $this->postJson(route('admin.content.reorder'), [
                'contenttype' => Content::TYPE_USEFUL,
                'ordered_ids' => [$content->id],
            ]),
            'delete' => $this->delete(route('admin.content.destroy', $content)),
        };

        $this->assertFalse(Cache::has(Content::USEFUL_LINKS_CACHE_KEY));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function contentWrites(): array
    {
        return [
            'create' => ['create'],
            'update' => ['update'],
            'toggle' => ['toggle'],
            'reorder' => ['reorder'],
            'delete' => ['delete'],
        ];
    }

    public function test_creating_content_records_the_admin_as_creator_and_editor(): void
    {
        $admin = $this->createUserWithRole('Admin');

        $this->actingAs($admin)->post(route('admin.content.store'), $this->contentFields(['title' => 'Rules']));

        $content = Content::query()->where('title', 'Rules')->firstOrFail();
        $this->assertSame($admin->id, $content->created_by);
        $this->assertSame($admin->id, $content->updated_by);
        $this->assertNotNull($content->created_at);
    }

    public function test_editing_content_records_the_editor_and_keeps_the_creator(): void
    {
        $creator = $this->createUserWithRole('Admin');
        $editor = $this->createUserWithRole('Admin');
        $content = Content::factory()->create(['created_by' => $creator->id, 'updated_by' => $creator->id]);

        $this->actingAs($editor)->put(route('admin.content.update', $content), $this->contentFields(['title' => 'Edited']));

        $content->refresh();
        $this->assertSame('Edited', $content->title);
        $this->assertSame($creator->id, $content->created_by);
        $this->assertSame($editor->id, $content->updated_by);
    }

    public function test_saving_an_unchanged_form_keeps_the_last_editor_and_time(): void
    {
        $creator = $this->createUserWithRole('Admin');
        $visitor = $this->createUserWithRole('Admin');
        $editedAt = now()->subDay()->startOfSecond();
        $content = Content::factory()->create(['updated_by' => $creator->id, 'updated_at' => $editedAt]);

        $this->actingAs($visitor)->put(route('admin.content.update', $content), [
            'title' => $content->title,
            'url' => $content->url,
            'body' => $content->body,
            'metadescription' => $content->metadescription,
            'metakeywords' => $content->metakeywords,
            'contenttype' => $content->contenttype,
            'status' => $content->status,
            'role' => $content->role,
        ])->assertSessionHasNoErrors();

        $content->refresh();
        $this->assertSame($creator->id, $content->updated_by);
        $this->assertTrue($editedAt->equalTo($content->updated_at));
    }

    public function test_toggling_status_flips_it_and_records_the_editor(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $content = Content::factory()->create();

        $response = $this->actingAs($admin)
            ->from(route('admin.content.index'))
            ->patch(route('admin.content.toggle', $content));

        $response->assertRedirect(route('admin.content.index'));
        $response->assertSessionHas('success', 'Content disabled');
        $content->refresh();
        $this->assertSame(Content::STATUS_DISABLED, $content->status);
        $this->assertSame($admin->id, $content->updated_by);
    }

    public function test_reordering_is_not_recorded_as_an_edit(): void
    {
        $creator = $this->createUserWithRole('Admin');
        $admin = $this->createUserWithRole('Admin');
        $editedAt = now()->subDay()->startOfSecond();
        $first = Content::factory()->create(['ordinal' => 1, 'updated_by' => $creator->id, 'updated_at' => $editedAt]);
        $second = Content::factory()->create(['ordinal' => 2, 'updated_by' => $creator->id, 'updated_at' => $editedAt]);

        $this->actingAs($admin)->postJson(route('admin.content.reorder'), [
            'contenttype' => Content::TYPE_USEFUL,
            'ordered_ids' => [$second->id, $first->id],
        ])->assertOk();

        $second->refresh();
        $this->assertSame(1, $second->ordinal);
        $this->assertSame($creator->id, $second->updated_by);
        $this->assertTrue($editedAt->equalTo($second->updated_at));
    }

    public function test_content_with_an_unknown_type_is_rejected(): void
    {
        $admin = $this->createUserWithRole('Admin');

        $response = $this->actingAs($admin)->post(route('admin.content.store'), $this->contentFields(['contenttype' => 2]));

        $response->assertSessionHasErrors('contenttype');
        $this->assertSame(0, Content::query()->count());
    }

    public function test_a_useful_link_without_a_url_is_stored_as_a_text_only_entry(): void
    {
        $admin = $this->createUserWithRole('Admin');

        $this->actingAs($admin)->post(route('admin.content.store'), $this->contentFields(['title' => 'Notice', 'url' => '']));

        $this->assertNull(Content::query()->where('title', 'Notice')->firstOrFail()->url);
    }

    public function test_content_admin_is_forbidden_for_ordinary_users(): void
    {
        $user = $this->createUserWithRole('User');
        $this->actingAs($user);

        $this->get(route('admin.content.index'))->assertForbidden();
        $this->post(route('admin.content.store'), $this->contentFields())->assertForbidden();
        $this->assertSame(0, Content::query()->count());
    }

    public function test_old_content_urls_redirect_to_the_new_pages(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $this->actingAs($admin);

        $this->get('/admin/content-list')->assertRedirect(route('admin.content.index'));
        $this->get('/admin/content-add')->assertRedirect(route('admin.content.create'));
        $this->get('/admin/content-add?id=7')->assertRedirect(route('admin.content.edit', ['content' => 7]));
    }

    public function test_content_list_shows_who_may_see_a_row_and_who_last_edited_it(): void
    {
        $admin = $this->createUserWithRole('Admin');
        Content::factory()->visibleTo(Content::ROLE_LOGGED_IN)->create(['updated_by' => $admin->id]);

        $response = $this->actingAs($admin)->get(route('admin.content.index'));

        $response->assertOk();
        $response->assertSee('Logged in Users');
        $response->assertSee($admin->username);
    }

    public function test_edit_form_shows_who_created_and_last_edited_the_row(): void
    {
        $creator = $this->createUserWithRole('Admin');
        $editor = $this->createUserWithRole('Admin');
        $content = Content::factory()->create(['created_by' => $creator->id, 'updated_by' => $editor->id]);

        $response = $this->actingAs($editor)->get(route('admin.content.edit', $content));

        $response->assertOk();
        $response->assertSeeInOrder(['Created by', $creator->username, 'Last edited by', $editor->username]);
    }

    public function test_trashed_content_disappears_from_the_site_and_the_active_list(): void
    {
        $admin = $this->createUserWithRole('Admin');
        Content::factory()->homepage()->create(['title' => 'Still Here']);
        Content::factory()->homepage()->trashed()->create(['title' => 'Binned Block']);
        Content::factory()->trashed()->create(['title' => 'Binned Link']);
        $this->actingAs($admin);

        $home = $this->get(route('home'));
        $this->resetGlobalComposerState();
        $list = $this->get(route('admin.content.index'));

        $home->assertSee('Still Here')->assertDontSee('Binned Block')->assertDontSee('Binned Link');
        $list->assertSee('Still Here')->assertDontSee('Binned Block')->assertDontSee('Binned Link');
    }

    public function test_trash_view_lists_trashed_content_with_who_trashed_it(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $trashed = Content::factory()->trashed($admin->id)->create(['title' => 'Binned Link']);
        Content::factory()->create(['title' => 'Live Link']);

        $response = $this->actingAs($admin)->get(route('admin.content.index', ['view' => 'trash']));

        $response->assertOk();
        $response->assertSee('Binned Link')->assertSee($admin->username)->assertDontSee('Live Link');
        $response->assertSee('action="'.route('admin.content.restore', $trashed).'"', false);
    }

    public function test_restoring_content_returns_it_to_the_bottom_of_its_group(): void
    {
        $admin = $this->createUserWithRole('Admin');
        Content::factory()->create(['ordinal' => 1]);
        Content::factory()->create(['ordinal' => 2]);
        $trashed = Content::factory()->trashed($admin->id)->create(['ordinal' => 1]);

        $response = $this->actingAs($admin)->post(route('admin.content.restore', $trashed));

        $response->assertSessionHas('success', 'Content restored');
        $trashed->refresh();
        $this->assertFalse($trashed->trashed());
        $this->assertNull($trashed->deleted_by);
        $this->assertSame(3, $trashed->ordinal);
    }

    public function test_content_can_only_be_deleted_permanently_from_the_trash(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $live = Content::factory()->create();
        $trashed = Content::factory()->trashed()->create();
        $this->actingAs($admin);

        $this->delete(route('admin.content.force-destroy', $live))->assertNotFound();
        $this->delete(route('admin.content.force-destroy', $trashed))->assertSessionHas('success', 'Content permanently deleted');

        $this->assertDatabaseHas('content', ['id' => $live->id]);
        $this->assertDatabaseMissing('content', ['id' => $trashed->id]);
    }

    public function test_reordering_ignores_trashed_rows_and_rejects_a_payload_that_names_one(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $first = Content::factory()->create(['ordinal' => 1]);
        $second = Content::factory()->create(['ordinal' => 2]);
        $trashed = Content::factory()->trashed()->create(['ordinal' => 3]);
        $this->actingAs($admin);

        $withTrashed = $this->postJson(route('admin.content.reorder'), [
            'contenttype' => Content::TYPE_USEFUL,
            'ordered_ids' => [$trashed->id, $second->id, $first->id],
        ]);
        $liveOnly = $this->postJson(route('admin.content.reorder'), [
            'contenttype' => Content::TYPE_USEFUL,
            'ordered_ids' => [$second->id, $first->id],
        ]);

        $withTrashed->assertUnprocessable();
        $liveOnly->assertOk();
        $this->assertSame(1, $second->fresh()->ordinal);
        $this->assertSame(3, Content::withTrashed()->findOrFail($trashed->id)->ordinal);
    }

    public function test_content_list_can_be_searched_and_filtered(): void
    {
        $admin = $this->createUserWithRole('Admin');
        Content::factory()->create(['title' => 'Donation Guide', 'body' => '<p>How to donate.</p>']);
        Content::factory()->create(['title' => 'House Rules', 'body' => '<p>See the donation page first.</p>']);
        Content::factory()->disabled()->create(['title' => 'Old Notice', 'body' => '<p>Expired.</p>']);
        $this->actingAs($admin);

        $search = $this->get(route('admin.content.index', ['search' => 'donat']));
        $disabled = $this->get(route('admin.content.index', ['status' => Content::STATUS_DISABLED]));

        $search->assertSee('Donation Guide')->assertSee('House Rules')->assertDontSee('Old Notice');
        $disabled->assertSee('Old Notice')->assertDontSee('Donation Guide');
    }

    public function test_rows_can_only_be_dragged_while_the_whole_list_is_shown(): void
    {
        $admin = $this->createUserWithRole('Admin');
        Content::factory()->create(['title' => 'Donation Guide']);
        $this->actingAs($admin);

        $whole = $this->get(route('admin.content.index'));
        $filtered = $this->get(route('admin.content.index', ['search' => 'Donation']));

        $whole->assertSee('data-drag-handle', false)->assertSee('data-content-group', false);
        $filtered->assertSee('Donation Guide')
            ->assertSee('Reordering is off while filters are active.')
            ->assertDontSee('data-drag-handle', false)
            ->assertDontSee('data-content-group', false);
    }

    public function test_content_list_shows_a_plain_text_excerpt_of_the_body(): void
    {
        $admin = $this->createUserWithRole('Admin');
        Content::factory()->create(['body' => '<h2>Welcome</h2><p>Read the <strong>rules</strong> first.</p>']);

        $response = $this->actingAs($admin)->get(route('admin.content.index'));

        $response->assertSee('Welcome Read the rules first.');
    }

    public function test_preview_of_a_homepage_block_is_the_public_article_without_scripts(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $content = Content::factory()->homepage()->create(['title' => 'Welcome', 'body' => '<p>Read the <em>rules</em>.</p>']);

        $response = $this->actingAs($admin)->getJson(route('admin.content.preview.show', $content));

        $response->assertOk();
        $html = (string) $response->json('html');
        $this->assertStringContainsString('<p>Read the <em>rules</em>.</p>', $html);
        $this->assertStringContainsString('<h2 class="mb-4 text-3xl font-bold">Welcome</h2>', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('app-shell', $html);
    }

    public function test_preview_of_a_useful_link_is_its_sidebar_entry_with_the_link_target(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $content = Content::factory()->create(['title' => 'Wiki', 'url' => 'https://wiki.example.com', 'body' => '<p>How-tos</p>']);

        $response = $this->actingAs($admin)->getJson(route('admin.content.preview.show', $content));

        $html = (string) $response->json('html');
        $this->assertStringContainsString('useful-link-content', $html);
        $this->assertStringContainsString('href="https://wiki.example.com"', $html);
        $this->assertStringContainsString('opening in a new tab', $html);
    }

    public function test_preview_follows_the_theme_of_the_page_that_asks_for_it(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $content = Content::factory()->homepage()->create();
        $this->actingAs($admin);

        $dark = (string) $this->getJson(route('admin.content.preview.show', [$content, 'dark' => 1, 'scheme' => 'teal']))->json('html');
        $unknown = (string) $this->getJson(route('admin.content.preview.show', [$content, 'scheme' => '"><script>']))->json('html');

        $this->assertStringContainsString('class="dark" data-color-scheme="teal"', $dark);
        $this->assertStringContainsString('data-color-scheme="blue"', $unknown);
        $this->assertStringNotContainsString('class="dark"', $unknown);
    }

    public function test_trashed_content_can_still_be_previewed(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $content = Content::factory()->homepage()->trashed()->create(['body' => '<p>Binned text</p>']);

        $response = $this->actingAs($admin)->getJson(route('admin.content.preview.show', $content));

        $response->assertOk();
        $this->assertStringContainsString('<p>Binned text</p>', (string) $response->json('html'));
    }

    public function test_previewing_unsaved_form_values_renders_them_and_saves_nothing(): void
    {
        $admin = $this->createUserWithRole('Admin');

        $response = $this->actingAs($admin)->postJson(route('admin.content.preview'), $this->contentFields([
            'title' => 'Draft Block',
            'body' => '<p>Not saved yet</p>',
            'contenttype' => Content::TYPE_INDEX,
        ]));

        $response->assertOk();
        $this->assertStringContainsString('<p>Not saved yet</p>', (string) $response->json('html'));
        $this->assertSame(0, Content::query()->count());
    }

    public function test_previewing_an_invalid_form_reports_the_error_instead_of_a_document(): void
    {
        $admin = $this->createUserWithRole('Admin');

        $response = $this->actingAs($admin)->postJson(route('admin.content.preview'), $this->contentFields(['contenttype' => 2]));

        $response->assertUnprocessable();
        $response->assertJsonMissingPath('html');
    }

    public function test_preview_is_forbidden_for_ordinary_users(): void
    {
        $user = $this->createUserWithRole('User');
        $content = Content::factory()->visibleTo(Content::ROLE_ADMIN)->create();

        $this->actingAs($user)->getJson(route('admin.content.preview.show', $content))->assertForbidden();
    }

    public function test_preview_frame_is_sandboxed_without_script_execution(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $content = Content::factory()->create();

        $response = $this->actingAs($admin)->get(route('admin.content.index'));

        $response->assertSee('sandbox="allow-same-origin"', false);
        $response->assertDontSee('allow-scripts', false);
        $response->assertSee('data-preview-url="'.route('admin.content.preview.show', $content).'"', false);
    }

    public function test_content_form_only_shows_the_fields_its_type_uses(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $homepage = Content::factory()->homepage()->create();
        $link = Content::factory()->create();
        $this->actingAs($admin);

        $homepageForm = (string) $this->get(route('admin.content.edit', $homepage))->getContent();
        $linkForm = (string) $this->get(route('admin.content.edit', $link))->getContent();

        $this->assertSame(['isUsefulLink'], $this->fieldsHiddenOnLoad($homepageForm));
        $this->assertSame(['isHomepage', 'isHomepage'], $this->fieldsHiddenOnLoad($linkForm));
        $this->assertStringContainsString('name="url"', $homepageForm);
    }

    public function test_content_form_has_a_sandboxed_live_preview_and_starts_dirty_after_a_failed_save(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $this->actingAs($admin);

        $clean = $this->get(route('admin.content.create'));
        $this->from(route('admin.content.create'))->post(route('admin.content.store'), $this->contentFields(['contenttype' => 2]));
        $afterFailedSave = $this->get(route('admin.content.create'));

        $clean->assertSee('x-data="contentEditor"', false)
            ->assertSee('data-preview-url="'.route('admin.content.preview').'"', false)
            ->assertSee('sandbox="allow-same-origin"', false)
            ->assertDontSee('allow-scripts', false)
            ->assertDontSee('data-dirty', false);
        $afterFailedSave->assertSee('data-dirty', false);
    }

    /**
     * The x-show expressions of the form fields that are printed hidden (x-cloak).
     *
     * @return list<string>
     */
    private function fieldsHiddenOnLoad(string $html): array
    {
        preg_match_all('/<div[^>]*\bx-cloak\b[^>]*x-show="(is[A-Za-z]+)"|<div[^>]*x-show="(is[A-Za-z]+)"[^>]*\bx-cloak\b/', $html, $matches, PREG_SET_ORDER);

        return array_map(static fn (array $match): string => $match[1] !== '' ? $match[1] : $match[2], $matches);
    }

    public function test_content_row_actions_are_colour_coded_by_what_they_do(): void
    {
        $admin = $this->createUserWithRole('Admin');
        Content::factory()->create(['title' => 'Live Link']);
        Content::factory()->disabled()->create(['title' => 'Hidden Link']);

        $html = (string) $this->actingAs($admin)->get(route('admin.content.index'))->getContent();

        $this->assertMatchesRegularExpression('/<button[^>]*bg-success-50[^>]*aria-label="Disable Live Link"/', $html);
        $this->assertMatchesRegularExpression('/<button[^>]*bg-surface-sunken[^>]*aria-label="Enable Hidden Link"/', $html);
        $this->assertMatchesRegularExpression('/<button[^>]*bg-danger-50[^>]*aria-label="Move Live Link to trash"/', $html);
        $this->assertMatchesRegularExpression('/<button[^>]*bg-info-50[^>]*aria-label="Preview Live Link"/', $html);
        $this->assertMatchesRegularExpression('/<a[^>]*bg-primary-50[^>]*aria-label="Edit Live Link"/', $html);
    }

    /**
     * A valid content form submission.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function contentFields(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Test Content',
            'url' => 'test-content',
            'body' => '<p>Test content body</p>',
            'metadescription' => '',
            'metakeywords' => '',
            'contenttype' => Content::TYPE_USEFUL,
            'status' => Content::STATUS_ENABLED,
            'role' => Content::ROLE_EVERYONE,
        ], $overrides);
    }

    private function createContent(array $overrides = []): Content
    {
        $defaults = [
            'title' => 'Test Content',
            'url' => '/test-content/',
            'body' => '<p>Test content body</p>',
            'metadescription' => 'Test description',
            'metakeywords' => 'test',
            'contenttype' => Content::TYPE_USEFUL,
            'status' => Content::STATUS_ENABLED,
            'ordinal' => 1,
            'role' => Content::ROLE_EVERYONE,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        return Content::query()->create(array_merge($defaults, $overrides));
    }

    private function createSchema(): void
    {

        Schema::create('roles', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
            $table->string('guard_name');
            $table->integer('rate_limit')->default(60);
            $table->boolean('isdefault')->default(false);
            $table->unsignedInteger('defaultinvites')->default(0);
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('username');
            $table->string('email')->unique();
            $table->string('password');
            $table->unsignedInteger('roles_id')->default(1);
            $table->integer('rate_limit')->default(60);
            $table->string('api_token')->nullable();
            $table->boolean('verified')->default(true);
            $table->boolean('can_post')->default(true);
            $table->string('theme_preference', 10)->default('light');
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamp('lastlogin')->nullable();
            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('model_has_roles', function (Blueprint $table): void {
            $table->unsignedInteger('role_id');
            $table->string('model_type');
            $table->unsignedInteger('model_id');
            $table->primary(['role_id', 'model_id', 'model_type']);
        });

        Schema::create('model_has_permissions', function (Blueprint $table): void {
            $table->unsignedInteger('permission_id');
            $table->string('model_type');
            $table->unsignedInteger('model_id');
            $table->primary(['permission_id', 'model_id', 'model_type']);
        });

        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->unsignedInteger('permission_id');
            $table->unsignedInteger('role_id');
            $table->primary(['permission_id', 'role_id']);
        });

        Schema::create('root_categories', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title')->default('');
            $table->integer('status')->default(1);
            $table->timestamps();
        });

        Schema::create('categories', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title')->default('');
            $table->unsignedInteger('root_categories_id')->nullable();
            $table->text('description')->nullable();
            $table->integer('status')->default(1);
            $table->timestamps();
        });

        Schema::create('users_releases', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('users_id');
            $table->unsignedInteger('releases_id');
            $table->timestamps();
        });

        Schema::create('user_excluded_categories', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('users_id');
            $table->unsignedInteger('categories_id');
        });

        $this->createContentTable();

        Schema::create('user_activities', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('user_id')->nullable();
            $table->string('username');
            $table->string('activity_type', 50);
            $table->text('description');
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    private function seedCategories(): void
    {
        DB::table('root_categories')->insert([
            'id' => 1,
            'title' => 'General',
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('categories')->insert([
            'id' => 1,
            'title' => 'General',
            'root_categories_id' => 1,
            'description' => 'General category',
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createUserWithRole(string $roleName): User
    {
        $role = Role::query()->firstOrCreate(
            [
                'name' => $roleName,
                'guard_name' => 'web',
            ],
            [
                'rate_limit' => 60,
                'isdefault' => $roleName === 'User',
                'defaultinvites' => 1,
            ]
        );

        /** @var User $user */
        $user = User::withoutEvents(fn () => User::query()->create([
            'username' => strtolower($roleName).'_'.Str::random(8),
            'email' => Str::random(12).'@example.test',
            'password' => bcrypt('password'),
            'roles_id' => $role->id,
            'rate_limit' => 60,
            'api_token' => Str::random(32),
            'verified' => true,
            'email_verified_at' => now(),
            'lastlogin' => now(),
        ]));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user->assignRole($role);

        return $user->fresh();
    }

    private function resetGlobalComposerState(): void
    {
        $reflection = new ReflectionClass(GlobalDataComposer::class);
        $property = $reflection->getProperty('resolvedData');
        $property->setValue(null, null);
    }
}
