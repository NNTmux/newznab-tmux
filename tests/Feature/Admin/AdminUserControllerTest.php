<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Middleware\Google2FAMiddleware;
use App\Models\ApiTokenRegeneration;
use App\Models\User;
use App\Notifications\ApiTokenRegenerated;
use App\Notifications\VerifyEmailBranded;
use App\Services\Admin\ApiTokenRegenerator;
use App\Services\Api\ApiUserResolver;
use App\Services\Gdpr\GdprErasureService;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\CreatesContentTable;
use Tests\TestCase;

class AdminUserControllerTest extends TestCase
{
    use CreatesContentTable;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'session.driver' => 'array',
        ]);

        DB::purge();
        DB::reconnect();

        $this->createSchema();
        $this->seedReferenceData();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->withoutMiddleware(Google2FAMiddleware::class);
    }

    public function test_admin_can_create_user_with_string_role_id(): void
    {
        $admin = $this->createUserWithRole('Admin', false);
        $userRole = Role::query()->firstOrCreate(
            ['name' => 'User', 'guard_name' => 'web'],
            ['rate_limit' => 60, 'isdefault' => true, 'defaultinvites' => 3]
        );

        $response = $this->actingAs($admin)->post(route('admin.user-edit'), [
            'action' => 'submit',
            'username' => 'new_user',
            'password' => 'password',
            'email' => 'new-user@example.test',
            'role' => (string) $userRole->id,
            'notes' => 'created from test',
        ]);

        $response->assertRedirect('admin/user-list');
        $this->assertDatabaseHas('users', [
            'username' => 'new_user',
            'email' => 'new-user@example.test',
            'roles_id' => $userRole->id,
            'invites' => 3,
            'notes' => 'created from test',
        ]);
    }

    public function test_admin_create_user_rejects_unknown_role_id(): void
    {
        $admin = $this->createUserWithRole('Admin', false);

        $response = $this->from('admin/user-edit?action=add')
            ->actingAs($admin)
            ->post(route('admin.user-edit'), [
                'action' => 'submit',
                'username' => 'new_user',
                'password' => 'password',
                'email' => 'new-user@example.test',
                'role' => '9999',
                'notes' => '',
            ]);

        $response->assertRedirect('admin/user-edit?action=add');
        $response->assertSessionHasErrors('role');
        $this->assertDatabaseMissing('users', ['email' => 'new-user@example.test']);
    }

    public function test_admin_user_list_can_filter_by_verified_status(): void
    {
        $admin = $this->createUserWithRole('Admin', false);
        $verifiedUser = $this->createUserWithRole('User', true);
        $unverifiedUser = $this->createUserWithRole('User', true);
        $unverifiedUser->forceFill([
            'verified' => false,
            'email_verified_at' => null,
        ])->save();

        $unverifiedResponse = $this->actingAs($admin)->get(route('admin.user-list', ['verified' => '0']));
        $unverifiedResponse->assertOk();
        $unverifiedResponse->assertSee($unverifiedUser->username);
        $unverifiedResponse->assertDontSee($verifiedUser->username);

        $verifiedResponse = $this->actingAs($admin)->get(route('admin.user-list', ['verified' => '1']));
        $verifiedResponse->assertOk();
        $verifiedResponse->assertSee($verifiedUser->username);
        $verifiedResponse->assertDontSee($unverifiedUser->username);
    }

    public function test_single_token_regeneration_revokes_cached_credentials_without_touching_account_activity(): void
    {
        $admin = $this->createUserWithRole('Admin', false);
        $member = $this->createUserWithRole('User', true);
        User::whereKey($member->id)->update(['updated_at' => now()->subYear()]);
        $before = $member->refresh()->getAttributes();
        Notification::fake();
        $audit = Mockery::spy(LoggerInterface::class);
        Log::partialMock()->shouldReceive('channel')->with('admin')->andReturn($audit);
        $resolver = new ApiUserResolver;
        $old = $member->api_token;
        $this->assertSame($member->id, $resolver->v1($old)?->id);
        $this->assertSame($member->id, $resolver->v2($old)?->id);
        // Simulate entries cached before migration from a case-insensitive token lookup.
        $alias = strtoupper($old).' ';
        foreach (ApiUserResolver::cacheKeys($alias) as $key) {
            Cache::put($key, $member, 300);
        }

        $this->actingAs($admin)->get(route('admin.user-edit', ['id' => $member->id]))
            ->assertOk()->assertSee('Regenerate API token')->assertDontSee($old);
        $response = $this->postJson(route('admin.user-list.bulk'), [
            'action' => 'regenerate_api_tokens', 'user_ids' => [$member->id], 'confirmed' => true,
        ]);
        $new = $member->refresh()->api_token;
        $response->assertOk()->assertExactJson(['regenerated' => 1, 'skipped' => 0, 'failed' => 0, 'notice_failures' => 0]);
        $this->assertNotSame($old, $new);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $new);
        $audit->shouldHaveReceived('notice')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['admin_user_id'] === $admin->id
                && $context['target_user_ids'] === [$member->id] && ! $context['notify_users']
                && ! str_contains($message.json_encode($context), $old)
                && ! str_contains($message.json_encode($context), $new)
        );
        $this->assertSame(array_replace($before, ['api_token' => $new]), $member->getAttributes());
        $this->assertNull($resolver->v1($old));
        $this->assertNull($resolver->v2($old));
        $this->assertNull($resolver->v1($alias));
        $this->assertNull($resolver->v2($alias));
        $this->assertSame($member->id, $resolver->v1($new)?->id);
        $this->assertSame($member->id, $resolver->v2($new)?->id);
        User::updateRssKey($member->id);
        $this->assertNull($resolver->v1($new));
        $this->assertNull($resolver->v2($new));
        Notification::assertNothingSent();
    }

    public function test_selected_token_regeneration_skips_protected_accounts_and_can_notify_changed_users(): void
    {
        $admin = $this->createUserWithRole('Admin', false);
        $other = $this->createUserWithRole('Admin', false);
        $secondary = $this->createUserWithRole('User', true);
        $secondary->assignRole('Admin');
        $deleted = $this->createUserWithRole('User', true);
        $deleted->delete();
        $sharing = $this->createUserWithRole('User', true);
        $sharing->update(['email' => 'sharing@nZEDb.com']);
        $untouched = $this->createUserWithRole('User', true);
        $pending = $this->createUserWithRole('User', true);
        $pending->update(['verified' => false, 'email_verified_at' => null]);
        $disabled = $this->createUserWithRole('Disabled', false);
        Notification::fake();
        $this->actingAs($admin)->get(route('admin.user-edit', ['id' => $secondary->id]))->assertDontSee('Regenerate API token');
        $this->get(route('admin.deleted.users.index'))->assertDontSee('Regenerate API token');
        $this->postJson(route('admin.user-list.bulk'), [
            'action' => 'regenerate_api_tokens', 'notify_users' => 1, 'confirmed' => 1,
            'user_ids' => [$admin->id, $other->id, $secondary->id, $deleted->id, $sharing->id, $pending->id, $disabled->id, $disabled->id],
        ])->assertOk()->assertJson(['regenerated' => 2, 'skipped' => 5]);
        foreach ([$admin, $other, $secondary, $deleted, $sharing, $untouched] as $excluded) {
            $this->assertDatabaseHas('users', ['id' => $excluded->id, 'api_token' => $excluded->api_token]);
            Notification::assertNothingSentTo($excluded);
        }
        foreach ([$disabled, $pending] as $changed) {
            $new = $changed->fresh()->api_token;
            $this->assertNotSame($changed->api_token, $new);
            Notification::assertSentToTimes($changed, ApiTokenRegenerated::class, 1);
            $mail = (string) (new ApiTokenRegenerated)->toMail($changed)->render();
            $this->assertStringContainsString(route('profile'), $mail);
            $this->assertStringNotContainsString($new, $mail);
            $this->assertStringNotContainsString($changed->api_token, $mail);
        }
        $this->assertNotSame($disabled->fresh()->api_token, $pending->fresh()->api_token);
        $this->assertFalse($pending->fresh()->hasVerifiedEmail());
    }

    public function test_token_actions_require_admin_access(): void
    {
        $member = $this->createUserWithRole('User', true);
        $selected = ['action' => 'regenerate_api_tokens', 'user_ids' => [$member->id]];
        $all = ['confirmation' => 'REGENERATE ALL', 'total' => 1];
        $this->actingAs($member)->postJson(route('admin.user-list.bulk'), $selected + ['confirmed' => 1])->assertForbidden();
        $this->postJson(route('admin.user-tokens.all'), $all)->assertForbidden();
        $this->getJson(route('admin.user-tokens.status'))->assertForbidden();
        $this->assertDatabaseCount('api_token_regenerations', 0);
        $this->assertDatabaseHas('users', ['id' => $member->id, 'api_token' => $member->api_token]);
    }

    public function test_token_actions_require_explicit_confirmation(): void
    {
        $admin = $this->createUserWithRole('Admin', false);
        $member = $this->createUserWithRole('User', true);
        $selected = ['action' => 'regenerate_api_tokens', 'user_ids' => [$member->id]];
        $all = ['confirmation' => 'REGENERATE ALL', 'total' => 1];
        $this->actingAs($admin)->postJson(route('admin.user-list.bulk'), $selected)->assertJsonValidationErrors('confirmed');
        $this->postJson(route('admin.deleted.users.bulk'), $selected + ['confirmed' => 1])->assertJsonValidationErrors('action');
        $this->postJson(route('admin.user-tokens.all'), ['confirmation' => 'yes', 'total' => 1])->assertJsonValidationErrors('confirmation');
        $this->postJson(route('admin.user-tokens.all'), ['total' => 2] + $all)->assertJsonValidationErrors('total');
        $this->postJson(route('admin.user-tokens.all'), ['notify_users' => 'yes'] + $all)->assertJsonValidationErrors('notify_users');
        $this->assertDatabaseCount('api_token_regenerations', 0);
        $this->assertDatabaseHas('users', ['id' => $member->id, 'api_token' => $member->api_token]);
    }

    public function test_site_wide_run_resumes_at_its_cursor_and_rechecks_eligibility_before_saving(): void
    {
        $admin = $this->createUserWithRole('Admin', false);
        $member = $this->createUserWithRole('User', true);
        $rows = [];
        for ($i = 0; $i < 100; $i++) {
            $rows[] = ['username' => "member$i", 'email' => "member$i@example.test", 'password' => 'unused',
                'roles_id' => $member->roles_id, 'api_token' => "old-$i"];
        }
        DB::table('users')->insert($rows);
        $promoted = $this->createUserWithRole('User', true);
        Notification::fake();
        $this->actingAs($admin)->getJson(route('admin.user-tokens.status', ['preview' => 1, 'q' => 'missing']))
            ->assertJsonPath('eligible', 102);
        $all = ['confirmation' => 'REGENERATE ALL', 'total' => 102, 'notify_users' => true];
        $this->postJson(route('admin.user-tokens.all'), $all)->assertAccepted()->assertJsonPath('run.active', true);
        $this->postJson(route('admin.user-tokens.all'), $all)->assertJsonValidationErrors('confirmation');
        $this->assertDatabaseCount('api_token_regenerations', 1);
        $this->assertDatabaseHas('users', ['id' => $member->id, 'api_token' => $member->api_token]);
        $newcomer = $this->createUserWithRole('User', true);
        $run = ApiTokenRegeneration::firstOrFail();
        $this->assertTrue(app(ApiTokenRegenerator::class)->processBatch($run->id));
        $this->assertSame(100, $run->refresh()->regenerated);
        $firstToken = $member->fresh()->api_token;
        $this->assertNotSame($member->api_token, $firstToken);
        $promoted->assignRole('Admin');
        $this->artisan('admin:regenerate-api-tokens')->assertSuccessful();
        $this->artisan('admin:regenerate-api-tokens')->assertSuccessful();
        $this->getJson(route('admin.user-tokens.status'))->assertJson(['run' => [
            'active' => false, 'regenerated' => 101, 'skipped' => 1, 'failed' => 0,
        ]]);
        $this->assertSame($firstToken, $member->fresh()->api_token);
        foreach ([$admin, $promoted, $newcomer] as $excluded) {
            $this->assertDatabaseHas('users', ['id' => $excluded->id, 'api_token' => $excluded->api_token]);
        }
        Notification::assertSentTimes(ApiTokenRegenerated::class, 101);
        $this->postJson(route('admin.user-tokens.all'), $all)->assertAccepted();
    }

    public function test_interrupted_batch_rolls_back_tokens_and_cursor_before_retry(): void
    {
        $admin = $this->createUserWithRole('Admin', false);
        $first = $this->createUserWithRole('User', true);
        $second = $this->createUserWithRole('User', true);
        Notification::fake();
        $this->actingAs($admin)->postJson(route('admin.user-tokens.all'), [
            'confirmation' => 'REGENERATE ALL', 'total' => 2,
        ])->assertAccepted();
        $interrupt = true;
        User::updating(function (User $user) use ($second, &$interrupt): void {
            if ($interrupt && $user->id === $second->id) {
                throw new RuntimeException('Temporary interruption');
            }
        });
        $this->artisan('admin:regenerate-api-tokens')->assertFailed();
        $this->assertDatabaseHas('api_token_regenerations', ['retrying' => true, 'last_user_id' => 0, 'regenerated' => 0]);
        $this->assertSame($first->api_token, $first->fresh()->api_token);
        $interrupt = false;
        $this->artisan('admin:regenerate-api-tokens')->assertSuccessful();
        $this->assertDatabaseHas('api_token_regenerations', ['retrying' => false, 'active' => null, 'regenerated' => 2]);
        $this->assertNotSame($first->api_token, $first->fresh()->api_token);
        $this->assertNotSame($second->api_token, $second->fresh()->api_token);
        Notification::assertNothingSent();
    }

    public function test_failed_selected_write_does_not_expose_query_bindings_or_dispatch_mail(): void
    {
        $admin = $this->createUserWithRole('Admin', false);
        $member = $this->createUserWithRole('User', true);
        Notification::fake();
        $audit = Mockery::spy(LoggerInterface::class);
        Log::partialMock()->shouldReceive('channel')->with('admin')->andReturn($audit);
        User::updating(static function (): void {
            throw new QueryException('sqlite', 'update users set api_token = ?', ['private-binding'], new RuntimeException);
        });

        $this->actingAs($admin)->postJson(route('admin.user-list.bulk'), [
            'action' => 'regenerate_api_tokens', 'user_ids' => [$member->id], 'notify_users' => 1, 'confirmed' => 1,
        ])->assertJsonValidationErrors('user_ids')->assertDontSee('private-binding');
        $audit->shouldHaveReceived('error')->once()->withArgs(
            static fn (string $message, array $context): bool => ! str_contains($message.json_encode($context), 'private-binding')
        );
        $this->assertSame($member->api_token, $member->fresh()->api_token);
        Notification::assertNothingSent();
    }

    public function test_email_failure_never_replays_a_site_wide_token_change(): void
    {
        $admin = $this->createUserWithRole('Admin', false);
        $member = $this->createUserWithRole('User', true);
        $this->mock(Dispatcher::class)->shouldReceive('send')->once()->andThrow(new RuntimeException('Mail unavailable'));
        $this->actingAs($admin)->postJson(route('admin.user-tokens.all'), [
            'confirmation' => 'REGENERATE ALL', 'total' => 1, 'notify_users' => 1,
        ])->assertAccepted();
        $this->artisan('admin:regenerate-api-tokens')->assertSuccessful();
        $this->assertDatabaseHas('api_token_regenerations', ['regenerated' => 1, 'notice_failures' => 1, 'active' => null]);
        $updated = $member->fresh()->api_token;
        $this->assertNotSame($member->api_token, $updated);
        $this->artisan('admin:regenerate-api-tokens')->assertSuccessful();
        $this->assertSame($updated, $member->fresh()->api_token);
    }

    public function test_admin_can_bulk_soft_delete_selected_users(): void
    {
        $admin = $this->createUserWithRole('Admin', false);
        $firstUser = $this->createUserWithRole('User', true);
        $secondUser = $this->createUserWithRole('User', true);

        $response = $this->actingAs($admin)->post(route('admin.user-list.bulk'), [
            'action' => 'delete',
            'user_ids' => [$firstUser->id, $secondUser->id],
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('success', '2 user(s) soft-deleted successfully.');
        $this->assertSoftDeleted('users', ['id' => $firstUser->id]);
        $this->assertSoftDeleted('users', ['id' => $secondUser->id]);
    }

    public function test_admin_can_bulk_mark_selected_users_as_verified(): void
    {
        $admin = $this->createUserWithRole('Admin', false);
        $unverifiedUser = $this->createUserWithRole('User', true);
        $alreadyVerifiedUser = $this->createUserWithRole('User', true);
        $unverifiedUser->forceFill([
            'verified' => false,
            'email_verified_at' => null,
            'verification_token' => 'pending-token',
        ])->save();

        $response = $this->actingAs($admin)->post(route('admin.user-list.bulk'), [
            'action' => 'verify',
            'user_ids' => [$unverifiedUser->id, $alreadyVerifiedUser->id],
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('success', '1 user(s) marked as verified successfully.');

        $unverifiedUser->refresh();
        $this->assertTrue($unverifiedUser->verified);
        $this->assertNotNull($unverifiedUser->email_verified_at);
        $this->assertNull($unverifiedUser->verification_token);
    }

    public function test_admin_can_bulk_resend_verification_email_to_not_verified_users(): void
    {
        $admin = $this->createUserWithRole('Admin', false);
        $unverifiedUser = $this->createUserWithRole('User', true);
        $alreadyVerifiedUser = $this->createUserWithRole('User', true);

        $unverifiedUser->forceFill([
            'verified' => false,
            'email_verified_at' => null,
        ])->save();

        Notification::fake();

        $response = $this->actingAs($admin)->post(route('admin.user-list.bulk'), [
            'action' => 'resend_verification',
            'user_ids' => [$unverifiedUser->id, $alreadyVerifiedUser->id],
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('success', '1 verification email(s) queued successfully.');

        Notification::assertSentTo($unverifiedUser, VerifyEmailBranded::class);
        Notification::assertNotSentTo($alreadyVerifiedUser, VerifyEmailBranded::class);
    }

    public function test_bulk_user_action_rejects_role_updates(): void
    {
        $admin = $this->createUserWithRole('Admin', false);
        $user = $this->createUserWithRole('User', true);

        $response = $this->actingAs($admin)->post(route('admin.user-list.bulk'), [
            'action' => 'role',
            'user_ids' => [$user->id],
            'role' => $admin->roles_id,
        ]);

        $response->assertSessionHasErrors('action');
        $this->assertSame($user->roles_id, $user->fresh()->roles_id);
    }

    public function test_admin_user_list_shows_restore_form_only_for_deleted_users(): void
    {
        $admin = $this->createUserWithRole('Admin', false);
        $activeUser = $this->createUserWithRole('User', true);
        $deletedUser = $this->createUserWithRole('User', true);
        $deletedUser->delete();

        $response = $this->actingAs($admin)->get(route('admin.user-list'));

        $response->assertOk();
        $response->assertSee('action="'.route('admin.deleted.users.restore', $deletedUser->id).'"', false);
        $response->assertDontSee('action="'.route('admin.deleted.users.restore', $activeUser->id).'"', false);
    }

    public function test_admin_can_restore_soft_deleted_user(): void
    {
        $admin = $this->createUserWithRole('Admin', false);
        $user = $this->createUserWithRole('User', true);
        $user->delete();

        $response = $this->actingAs($admin)->post(route('admin.deleted.users.restore', $user->id));

        $response->assertRedirect(route('admin.deleted.users.index'));
        $response->assertSessionHas('success', "User '{$user->username}' has been restored successfully.");
        $this->assertNull($user->fresh()->deleted_at);
    }

    public function test_admin_restore_returns_error_for_missing_user(): void
    {
        $admin = $this->createUserWithRole('Admin', false);

        $response = $this->actingAs($admin)->post(route('admin.deleted.users.restore', 9999));

        $response->assertRedirect(route('admin.deleted.users.index'));
        $response->assertSessionHas('error', 'User not found.');
    }

    public function test_list_filters_and_sorts_before_pagination_without_country_requests(): void
    {
        Http::fake(['*' => Http::response(['status' => 'success', 'country' => 'Serbia', 'countryCode' => 'RS'])]);
        $admin = $this->createUserWithRole('Admin', false);
        $user = $this->createUserWithRole('User', true);
        $user->update(['host' => '8.8.8.8', 'email' => 'match@example.test', 'verified' => false]);
        $other = $this->createUserWithRole('User', true);
        $other->update(['username' => 'match_other']);
        foreach (range(1, 26) as $n) {
            DB::table('users')->insert(['username' => 'match_'.$n, 'email' => $n.'@example.test', 'password' => 'unused',
                'created_at' => now(), 'roles_id' => $other->roles_id]);
        }
        foreach (['user_requests', 'user_downloads'] as $table) {
            foreach ([now()->subHour(), now()->subDay()] as $timestamp) {
                DB::table($table)->insert(['users_id' => $user->id, 'timestamp' => $timestamp]);
            }
        }

        $params = ['q' => 'match', 'per_page' => 25, 'status' => 'active', 'ob' => 'apirequests_desc', 'created_to' => today()->toDateString()];
        $response = $this->actingAs($admin)->get(route('admin.user-list', $params))
            ->assertOk()->assertSee($user->email);
        $page = $response->viewData('userlist');
        $this->assertSame(28, $page->total());
        $this->assertCount(25, $page);
        $this->assertSame($user->id, $page->first()->id);
        $this->assertEquals(1, $page->first()->daily_api_count);
        $this->assertEquals(1, $page->first()->daily_download_count);
        $this->assertArrayNotHasKey('password', $page->first()->getAttributes());
        $this->assertStringContainsString('q=match', $page->nextPageUrl());
        Http::assertNothingSent();

        $this->getJson(route('admin.user-country', $user->id).'?ip=1.1.1.1')
            ->assertExactJson(['country' => 'Serbia', 'countryCode' => 'RS']);
        $this->getJson(route('admin.user-country', $user->id))->assertOk();
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/8.8.8.8'));
        $this->get(route('admin.user-list', ['per_page' => 101, 'ob' => 'bad']))->assertSessionHasErrors(['per_page', 'ob']);
    }

    public function test_protected_users_cannot_be_deleted_and_bulk_restore_clears_attribution(): void
    {
        $admin = $this->createUserWithRole('Admin', false);
        $otherAdmin = $this->createUserWithRole('Admin', false);
        $member = $this->createUserWithRole('User', true);
        $secondary = $this->createUserWithRole('User', true);
        $secondary->assignRole('Admin');
        $this->actingAs($admin);
        foreach ([$admin, $otherAdmin, $secondary] as $protected) {
            $this->post(route('admin.user-delete'), ['id' => $protected->id])->assertSessionHas('error');
        }
        $this->post(route('admin.user-list.bulk'), ['action' => 'delete', 'user_ids' => [$admin->id, $otherAdmin->id, $secondary->id, $member->id]])
            ->assertSessionHas('skipped', 3);
        $this->assertSame(3, User::count());
        $this->assertDatabaseHas('users', ['id' => $member->id, 'deleted_by' => $admin->username]);
        $this->get(route('admin.deleted.users.index', ['deleted_from' => today()->toDateString(), 'ob' => 'deleted_at_desc']))
            ->assertOk()->assertSee($member->username)->assertSee($admin->username)->assertDontSee($otherAdmin->username);
        $this->post(route('admin.deleted.users.bulk'), ['action' => 'restore', 'user_ids' => [$member->id]])->assertSessionHas('success');
        $this->assertDatabaseHas('users', ['id' => $member->id, 'deleted_at' => null, 'deleted_by' => null]);
        $this->post(route('admin.deleted.users.bulk'), ['action' => 'delete', 'user_ids' => [$member->id]])->assertSessionHas('skipped', 1);
        $this->post(route('admin.user-list.bulk'), ['action' => 'delete', 'user_ids' => range(1, 101)])->assertSessionHasErrors('user_ids');
        $this->post(route('admin.user-list.bulk'), ['action' => 'delete', 'user_ids' => [$member->id, 99999]])->assertSessionHasErrors('user_ids');
        $this->assertSame(4, User::count());
    }

    public function test_editor_keeps_seconds_and_preferences_and_returns_to_the_filtered_page(): void
    {
        $admin = $this->createUserWithRole('Admin', false);
        $user = $this->createUserWithRole('User', true);
        $expiry = now()->addMonth()->setTime(14, 21, 37);
        $user->update(['grabs' => 55, 'rolechangedate' => $expiry]);
        $context = ['q' => 'user', 'per_page' => 25, 'ob' => 'email_asc', 'page' => 2];
        $this->actingAs($admin)->get(route('admin.user-edit', ['id' => $user->id, 'list' => $context]))
            ->assertOk()->assertSee($expiry->format('Y-m-d\TH:i:s'))->assertSee('Passkeys (WebAuthn)')->assertDontSee($user->password);
        $payload = ['action' => 'submit', 'id' => $user->id, 'username' => $user->username, 'email' => $user->email, 'password' => '',
            'role' => $user->roles_id, 'rolechangedate' => $expiry->format('Y-m-d\TH:i:s'), 'movieview' => 1, 'invites' => 8, 'notes' => 'Edited',
            'grabs' => 0, 'list' => $context + ['redirect' => 'https://example.test']];
        $this->post(route('admin.user-edit'), $payload)->assertRedirect(route('admin.user-list', $context));
        $this->assertDatabaseHas('users', ['id' => $user->id, 'password' => $user->password, 'grabs' => 55, 'movieview' => 1, 'invites' => 8, 'notes' => 'Edited', 'rolechangedate' => $expiry]);
        $this->post(route('admin.user-edit'), array_replace($payload, ['rolechangedate' => 'bad', 'email' => $admin->email, 'invites' => -1, 'password' => 'short']))
            ->assertSessionHasErrors(['email', 'invites', 'rolechangedate', 'password']);
        $this->post(route('admin.user-edit'), array_replace($payload, ['rolechangedate' => '']))->assertSessionHasNoErrors();
        $this->assertNull($user->fresh()->rolechangedate);
    }

    public function test_editor_applies_creation_options_and_default_role(): void
    {
        $admin = $this->createUserWithRole('Admin', false);
        $member = $this->createUserWithRole('User', true);
        $response = $this->actingAs($admin)->get(route('admin.user-edit', ['action' => 'add']))->assertOk();
        $this->assertSame($member->roles_id, $response->viewData('user')->roles_id);
        $this->post(route('admin.user-edit'), ['action' => 'submit', 'username' => 'created', 'password' => 'secret123',
            'email' => 'created@example.test', 'role' => $member->roles_id, 'movieview' => '0', 'musicview' => '1', 'invites' => 7,
            'rolechangedate' => '2030-03-04T03:21'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('users', ['username' => 'created', 'movieview' => 0, 'musicview' => 1, 'invites' => 7, 'rolechangedate' => '2030-03-04 03:21:00']);
    }

    public function test_editor_queues_moves_and_cancels_a_pending_role(): void
    {
        $admin = $this->createUserWithRole('Admin', false);
        $user = $this->createUserWithRole('User', true);
        $upgrade = Role::create(['name' => 'Supporter', 'guard_name' => 'web', 'addyears' => 1]);
        $expiry = now()->addMonths(2)->startOfMinute();
        $user->update(['rolechangedate' => $expiry->copy()->addDay()]);
        $data = ['action' => 'submit', 'id' => $user->id, 'username' => $user->username, 'email' => $user->email,
            'role' => $upgrade->id, 'stack_role' => 1, 'rolechangedate' => $expiry->format('Y-m-d\TH:i')];
        $this->actingAs($admin)->post(route('admin.user-edit'), $data)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('users', ['id' => $user->id, 'roles_id' => $user->roles_id, 'pending_roles_id' => $upgrade->id, 'pending_role_start_date' => $expiry]);
        $this->get(route('admin.user-edit', ['id' => $user->id]))->assertOk()->assertSee('Current queue');
        $data['role'] = $user->roles_id;
        $data['rolechangedate'] = $expiry->addWeek()->format('Y-m-d\TH:i');
        $this->post(route('admin.user-edit'), $data)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('user_role_history', ['user_id' => $user->id, 'effective_date' => $expiry, 'changed_by' => $admin->id]);
        $this->post(route('admin.user-edit'), $data + ['cancel_pending_role' => 1])->assertSessionHasNoErrors();
        $this->assertNull($user->fresh()->pending_roles_id);
        $this->assertDatabaseHas('user_role_history', ['user_id' => $user->id, 'change_reason' => 'stacked_role_cancelled']);
    }

    public function test_immediate_role_and_password_change_updates_limits_history_and_trusted_devices(): void
    {
        Queue::fake();
        $admin = $this->createUserWithRole('Admin', false);
        $user = $this->createUserWithRole('User', true);
        $role = Role::create(['name' => 'Supporter', 'guard_name' => 'web', 'rate_limit' => 500]);
        DB::table('trusted_devices')->insert(['user_id' => $user->id]);
        $expiry = now()->addMonth()->startOfMinute();
        $this->actingAs($admin)->post(route('admin.user-edit'), [
            'action' => 'submit', 'id' => $user->id, 'username' => $user->username, 'email' => $user->email,
            'role' => $role->id, 'rolechangedate' => $expiry->format('Y-m-d\TH:i'), 'stack_role' => 0, 'password' => 'new-password-123',
        ])->assertSessionHasNoErrors();
        $user->refresh();
        $this->assertTrue(Hash::check('new-password-123', $user->password));
        $this->assertTrue($user->hasRole('Supporter'));
        $this->assertSame(500, $user->rate_limit);
        $this->assertDatabaseMissing('trusted_devices', ['user_id' => $user->id]);
        $this->assertDatabaseHas('user_role_history', ['user_id' => $user->id, 'old_expiry_date' => null, 'new_expiry_date' => $expiry, 'changed_by' => $admin->id]);
    }

    public function test_only_deleted_non_admin_accounts_reach_permanent_erasure(): void
    {
        $admin = $this->createUserWithRole('Admin', false);
        $deletedAdmin = $this->createUserWithRole('Admin', false);
        $deleted = $this->createUserWithRole('User', true);
        $live = $this->createUserWithRole('User', true);
        $deletedAdmin->delete();
        $deleted->delete();
        DB::table('users')->where('id', $deletedAdmin->id)->update(['deleted_by' => 'Self']);
        DB::table('gdpr_requests')->insert(['user_id' => $deleted->id, 'status' => 'completed', 'type' => 'erasure', 'completed_at' => now()]);
        $this->actingAs($admin)->get(route('admin.deleted.users.index'))->assertOk()
            ->assertSee('Deleted By · Self')->assertSee('Deleted By · System')->assertSee(route('admin.gdpr-requests.show', 1));
        $this->mock(GdprErasureService::class)->shouldReceive('forceDeleteWithErasure')->once()
            ->withArgs(fn (User $target, User $actor) => $target->is($deleted) && $actor->is($admin));
        $this->post(route('admin.deleted.users.permanent-delete', $deletedAdmin->id))->assertSessionHas('error');
        $this->post(route('admin.deleted.users.bulk'), ['action' => 'delete', 'user_ids' => [$deletedAdmin->id, $live->id, $deleted->id]])
            ->assertSessionHas('skipped', 2);
    }

    public function test_country_lookup_is_admin_only(): void
    {
        Http::fake();
        $admin = $this->createUserWithRole('Admin', false);
        $user = $this->createUserWithRole('User', true);
        $this->actingAs($user)->getJson(route('admin.user-country', $admin->id))->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_country_lookup_skips_private_addresses(): void
    {
        Http::fake();
        $admin = $this->createUserWithRole('Admin', false);
        $user = $this->createUserWithRole('User', true);
        $user->update(['host' => '10.0.0.1']);
        $this->actingAs($admin)->getJson(route('admin.user-country', $user->id))->assertExactJson(['country' => null, 'countryCode' => null]);
        Http::assertNothingSent();
    }

    private function createSchema(): void
    {
        (require database_path('migrations/2026_12_21_082600_create_api_token_regenerations_table.php'))->up();

        Schema::create('roles', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
            $table->string('guard_name');
            $table->integer('rate_limit')->default(60);
            $table->integer('addyears')->default(0);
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
            $table->string('username')->unique();
            $table->string('email')->unique();
            $table->string('password');
            $table->string('host')->default('');
            $table->unsignedInteger('roles_id')->default(1);
            $table->unsignedInteger('invites')->default(0);
            $table->unsignedInteger('invitedby')->nullable();
            $table->text('notes')->nullable();
            $table->integer('rate_limit')->default(60);
            $table->string('api_token')->nullable();
            $table->boolean('verified')->default(true);
            $table->boolean('can_post')->default(true);
            $table->timestamp('email_verified_at')->nullable();
            $table->string('verification_token')->nullable();
            $table->timestamp('lastlogin')->nullable();
            $table->timestamp('rolechangedate')->nullable();
            $table->timestamp('pending_role_start_date')->nullable();
            $table->unsignedInteger('pending_roles_id')->nullable();
            $table->unsignedInteger('grabs')->default(0);
            foreach (['movieview', 'musicview', 'gameview', 'consoleview', 'bookview'] as $field) {
                $table->boolean($field)->default(false);
            }
            $table->rememberToken();
            $table->string('deleted_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('trusted_devices', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('user_id');
        });

        Schema::create('gdpr_requests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('user_id');
            $table->string('type');
            $table->string('status');
            $table->timestamp('completed_at');
        });

        Schema::create('passkeys', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('authenticatable_id');
        });

        Schema::create('user_role_history', function (Blueprint $table): void {
            $table->id();
            foreach (['user_id', 'old_role_id', 'new_role_id', 'changed_by'] as $column) {
                $table->unsignedInteger($column)->nullable();
            }
            foreach (['old_expiry_date', 'new_expiry_date', 'effective_date'] as $column) {
                $table->timestamp($column)->nullable();
            }
            $table->boolean('is_stacked');
            $table->string('change_reason');
            $table->timestamps();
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

        Schema::create('user_requests', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('users_id');
            $table->string('request')->default('');
            $table->string('hosthash')->default('');
            $table->timestamp('timestamp')->nullable();
        });

        Schema::create('user_downloads', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('users_id');
            $table->unsignedInteger('releases_id')->default(0);
            $table->string('hosthash')->default('');
            $table->timestamp('timestamp')->nullable();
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
            $table->integer('status')->default(1);
            $table->timestamps();
        });

        Schema::create('user_excluded_categories', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('users_id');
            $table->unsignedInteger('categories_id');
        });
    }

    private function seedReferenceData(): void
    {

        DB::table('root_categories')->insert([
            'id' => 1,
            'title' => 'General',
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createUserWithRole(string $roleName, bool $isDefault): User
    {
        $role = Role::query()->firstOrCreate(
            ['name' => $roleName, 'guard_name' => 'web'],
            ['rate_limit' => 60, 'isdefault' => $isDefault, 'defaultinvites' => 1]
        );

        $user = User::query()->create([
            'username' => strtolower($roleName).'_'.Str::random(8),
            'email' => Str::random(12).'@example.test',
            'password' => bcrypt('password'),
            'roles_id' => $role->id,
            'rate_limit' => 60,
            'api_token' => Str::random(32),
            'verified' => true,
            'email_verified_at' => now(),
            'lastlogin' => now(),
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }
}
