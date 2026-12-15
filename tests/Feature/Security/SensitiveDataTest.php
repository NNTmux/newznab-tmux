<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Exceptions\InvitationException;
use App\Http\Controllers\InvitationController;
use App\Http\Middleware\NoCacheForAuthenticatedUsers;
use App\Models\PasswordSecurity;
use App\Models\User;
use App\Services\InvitationService;
use App\Services\RegistrationStatusService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class SensitiveDataTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'cache.default' => 'array']);
    }

    public function test_migration_preserves_active_and_pending_secrets_across_batches(): void
    {
        Schema::create('password_securities', function (Blueprint $table): void {
            $table->id();
            $table->boolean('google2fa_enable');
            $table->string('google2fa_secret')->nullable();
        });
        $rows = [];
        for ($id = 1; $id <= 252; $id++) {
            $rows[] = ['google2fa_enable' => $id % 2, 'google2fa_secret' => $id === 252 ? null : 'seed-'.$id];
        }
        DB::table('password_securities')->insert($rows);
        $migration = require database_path('migrations/2026_12_15_082326_encrypt_google2fa_secrets.php');
        $migration->up();

        $this->assertSame('text', Schema::getColumnType('password_securities', 'google2fa_secret'));
        $this->assertFalse(Schema::hasColumn('password_securities', 'plaintext_secret'));
        $this->assertSame(0, DB::table('password_securities')->where('google2fa_secret', 'like', 'seed-%')->count());
        $this->assertSame(array_column($rows, 'google2fa_secret'), PasswordSecurity::query()->orderBy('id')->pluck('google2fa_secret')->all());
        $this->assertTrue(PasswordSecurity::query()->findOrFail(251)->google2fa_enable);
        $migration->down();
        $this->assertSame(array_column($rows, 'google2fa_secret'), DB::table('password_securities')->orderBy('id')->pluck('google2fa_secret')->all());
    }

    public function test_bad_interrupted_encryption_copy_keeps_the_original_secret(): void
    {
        Schema::create('password_securities', function (Blueprint $table): void {
            $table->id();
            $table->string('google2fa_secret')->nullable();
            $table->text('encrypted_secret')->nullable();
        });
        DB::table('password_securities')->insert(['google2fa_secret' => 'original', 'encrypted_secret' => 'damaged']);
        $migration = require database_path('migrations/2026_12_15_082326_encrypt_google2fa_secrets.php');
        try {
            $migration->up();
            $this->fail('A bad encrypted copy cannot replace the original.');
        } catch (DecryptException) {
            $this->assertSame('original', DB::table('password_securities')->value('google2fa_secret'));
        }
        DB::table('password_securities')->update(['encrypted_secret' => null]);
        $migration->up();
        $this->assertSame('original', PasswordSecurity::query()->sole()->google2fa_secret);
    }

    public function test_shipped_nginx_access_logs_exclude_raw_requests_and_referrers(): void
    {
        foreach (['docker/8.6/nginx.conf' => 1, 'infra/ansible/roles/tls/templates/nginx.conf.j2' => 2] as $path => $servers) {
            $config = (string) file_get_contents(base_path($path));
            $this->assertSame($servers, preg_match_all('/^\s*access_log\s+\S+\s+nntmux_safe;/m', $config));
            $this->assertSame(1, preg_match('/log_format nntmux_safe ([^;]+);/', $config, $matches));
            $this->assertDoesNotMatchRegularExpression('/\$(request|request_uri|uri|args|query_string|http_referer|http_authorization)\b/', $matches[1]);
        }
    }

    public function test_credentials_are_hidden_including_loaded_relations_and_invalid_ciphertext_fails_closed(): void
    {
        $security = new PasswordSecurity(['google2fa_enable' => true, 'google2fa_secret' => 'test-seed']);
        $user = new User(['api_token' => 'api-key', 'resetguid' => 'reset-code', 'verification_token' => 'email-code']);
        $user->setRelation('passwordSecurity', $security);
        $this->assertSame('api-key', $user->api_token);
        $this->assertSame('test-seed', $security->google2fa_secret);
        $this->assertNotSame('test-seed', $security->getAttributes()['google2fa_secret']);
        $this->assertSame([], array_intersect(['api_token', 'resetguid', 'verification_token'], array_keys($user->toArray())));
        $this->assertArrayNotHasKey('google2fa_secret', $user->toArray()['password_security']);

        $security->setRawAttributes(['google2fa_enable' => true, 'google2fa_secret' => 'damaged']);
        $this->expectException(DecryptException::class);
        $this->assertNotNull($security->google2fa_secret);
    }

    public function test_failed_validation_never_flashes_authentication_material(): void
    {
        Route::post('/validation-test', static fn (Request $request) => $request->validate(['required_field' => 'required']))->middleware('web');
        $keys = ['password', 'current-password', 'one_time_password', 'verify-code', 'token', 'api_token', 'apikey'];
        $this->post('/validation-test', array_fill_keys($keys, 'private') + ['username' => 'visible'])
            ->assertSessionHasErrors('required_field')
            ->assertSessionHas('_old_input', ['username' => 'visible']);
    }

    public function test_guest_password_and_passkey_responses_cannot_be_cached(): void
    {
        foreach (['password.reset', 'resetpassword', 'password.update', 'passkeys.authentication_options', 'invitation.show', 'verification.verify'] as $name) {
            $request = Request::create('/test');
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route);
            $request->setRouteResolver(static fn () => $route);
            $response = app(NoCacheForAuthenticatedUsers::class)->handle($request, static fn () => response('ok'));
            $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
            $this->assertTrue($response->headers->hasCacheControlDirective('private'));
            $this->assertSame('no-store', $response->headers->get('CDN-Cache-Control'));
        }
    }

    public function test_invitation_failures_expose_only_expected_messages_and_keep_ownership_checks(): void
    {
        Schema::create('invitations', function (Blueprint $table): void {
            $table->id();
            $table->integer('invited_by');
        });
        DB::table('invitations')->insert([['invited_by' => 1], ['invited_by' => 2]]);
        $this->actingAs(new User(['id' => 1]));
        $status = $this->createStub(RegistrationStatusService::class);
        $status->method('resolve')->willReturn(['is_invite_only' => true]);
        $service = $this->createMock(InvitationService::class);
        $service->expects($this->once())->method('resendInvitation')->willThrowException(new RuntimeException('private mail data'));
        $service->expects($this->once())->method('cancelInvitation')->willThrowException(new InvitationException('Already used.'));
        $controller = new InvitationController($service, $status);
        $log = Log::spy();
        $response = $controller->resend(1);
        $this->assertSame('Unable to process the invitation. Please try again later.', $response->getSession()?->get('error'));
        $log->shouldHaveReceived('error')->once()->with('Invitation operation failed.', \Mockery::on(
            static fn (array $details): bool => $details['exception'] === RuntimeException::class && ! in_array('private mail data', $details, true)
        ));
        $this->assertSame('Already used.', $controller->destroy(1)->getSession()?->get('error'));
        try {
            $controller->resend(2);
            $this->fail('Another user cannot resend this invitation.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }
}
