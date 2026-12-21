<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\BasePageController;
use App\Http\Requests\Admin\AdminUserBulkRequest;
use App\Http\Requests\Admin\AdminUserListRequest;
use App\Http\Requests\Admin\AdminUserSaveRequest;
use App\Models\ApiTokenRegeneration;
use App\Models\Invitation;
use App\Models\User;
use App\Services\Admin\ApiTokenRegenerator;
use App\Services\AdminDashboardSnapshotService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Spatie\LaravelPasskeys\Models\Passkey;
use Spatie\Permission\Models\Role;

class AdminUserController extends BasePageController
{
    public function index(AdminUserListRequest $request): View
    {
        $this->setAdminPrefs();
        $deleted = $request->deletedOnly();
        $title = $deleted ? 'Deleted Users' : 'User List';
        $filters = $request->filters();
        $order = $request->orderBy();
        $perPage = $request->perPage();
        $params = $filters + ['ob' => $order, 'per_page' => $perPage];
        $users = User::adminListPaginator($filters, $order, $perPage, $deleted)->appends($params);

        return view('admin.users.index', array_merge($this->viewData, [
            'title' => $title, 'meta_title' => $title,
            'deleted' => $deleted, 'filters' => $filters, 'params' => $params,
            'userlist' => $users,
            'tokenRun' => $deleted ? null : ApiTokenRegeneration::query()->latest('id')->first()?->progress(),
            'role_names' => Cache::remember('admin:user-list:role-names', 60,
                fn () => Role::query()->orderBy('name')->pluck('name', 'id')->all()),
        ]));
    }

    public function country(int $id): JsonResponse
    {
        $user = User::withTrashed()->excludeSharing()->findOrFail($id, ['id', 'host']);

        return response()->json($user->getCountryFromIp());
    }

    public function edit(Request $request): View
    {
        $this->setAdminPrefs();
        $request->validate(['id' => ['nullable', 'integer', 'min:1']]);
        $roles = Role::query()->orderBy('name')->get(['id', 'name', 'isdefault', 'defaultinvites']);
        $default = $roles->firstWhere('isdefault', 1);
        $user = new User;
        $user->roles_id = $default->id ?? UserRole::USER->value;
        $user->invites = $default->defaultinvites ?? Invitation::DEFAULT_INVITES;
        if ($request->filled('id')) {
            $user = User::query()->excludeSharing()
                ->with(['passkeys', 'roles:id,name'])
                ->withDailyActivity()
                ->findOrFail($request->integer('id'));
        }
        $title = $user->exists ? 'Edit user' : 'Add user';

        return view('admin.users.edit', array_merge($this->viewData, [
            'title' => $title, 'meta_title' => $title, 'user' => $user, 'roles' => $roles,
            'preferences' => AdminUserSaveRequest::PREFERENCES,
            'pending' => $user->exists && $user->hasPendingRole() ? $user->getAllPendingStackedRoles() : collect(),
            'list' => $this->listContext($request),
        ]));
    }

    /** @return array<string, mixed> */
    private function listContext(Request $request): array
    {
        $list = $request->array('list');
        $validation = Validator::make($list, AdminUserListRequest::listRules($list));

        return $validation->fails() ? [] : $validation->validated();
    }

    public function save(AdminUserSaveRequest $request): RedirectResponse
    {
        $role = Role::query()->findOrFail($request->integer('role'));
        DB::transaction(function () use ($request, $role): void {
            $data = $request->safe()->only(['username', 'email', 'notes', 'invites', ...array_keys(AdminUserSaveRequest::PREFERENCES)]);
            $expiry = $request->filled('rolechangedate') ? Carbon::parse($request->validated('rolechangedate')) : null;
            if (! $request->filled('id')) {
                $data['invites'] ??= $role->defaultinvites ?? Invitation::DEFAULT_INVITES;
                $data['password'] = Hash::make($request->validated('password'));
                $data['roles_id'] = $role->id;
                $data['rolechangedate'] = $expiry;
                User::create($data);

                return;
            }

            $user = User::query()->excludeSharing()->lockForUpdate()->findOrFail($request->integer('id'));
            $originalExpiry = $user->rolechangedate?->toDateTimeString();
            if ($request->boolean('cancel_pending_role')) {
                $user->cancelPendingRole();
            }
            // The model observer moves queued purchases with the current expiry.
            $changedExpiry = $request->has('rolechangedate') && $originalExpiry !== $expiry?->toDateTimeString();
            if ($changedExpiry) {
                $user->update(['rolechangedate' => $expiry]);
            }
            if ($user->roles_id !== $role->id) {
                $customExpiry = $changedExpiry && $expiry !== null;
                // Stacking starts at the edited expiry, even when it was shortened.
                // Immediate changes instead record the pre-edit expiry in history.
                $stack = $request->boolean('stack_role');
                if (! User::updateUserRole(
                    $user->id, $role->id, applyPromotions: ! $customExpiry, stackRole: $stack,
                    changedBy: (int) Auth::id(),
                    originalExpiryBeforeEdits: $stack && $expiry?->isFuture() ? null : $originalExpiry,
                    preserveCurrentExpiry: $customExpiry,
                )) {
                    throw ValidationException::withMessages(['role' => 'Could not apply this role change.']);
                }
                $user->refresh();
                if ($user->roles_id === $role->id) {
                    $data['rate_limit'] = $role->rate_limit;
                }
            }
            if ($request->filled('password')) {
                $data['password'] = Hash::make($request->validated('password'));
            }
            $user->fill($data);
            if ($user->isDirty()) {
                $user->save();
            }
        });
        Cache::forget(AdminDashboardSnapshotService::CACHE_KEY);

        return redirect()->route('admin.user-list', $this->listContext($request))->with('success', 'User saved successfully.');
    }

    public function tokenStatus(Request $request): JsonResponse
    {
        return response()->json([
            'run' => ApiTokenRegeneration::query()->latest('id')->first()?->progress(),
            'eligible' => $request->boolean('preview') ? User::query()->manageableBy((int) Auth::id())->count() : null,
        ]);
    }

    public function regenerateAllTokens(Request $request, ApiTokenRegenerator $regenerator): JsonResponse
    {
        $request->validate([
            'confirmation' => ['required', 'string', 'in:REGENERATE ALL'],
            'notify_users' => ['sometimes', 'boolean'],
            'total' => ['required', 'integer', 'min:1'],
            'user_ids' => ['prohibited'],
            'id' => ['prohibited'],
        ]);
        $run = $regenerator->start((int) Auth::id(), $request->boolean('notify_users'), $request->integer('total'));

        return response()->json(['run' => $run->progress()], 202);
    }

    public function bulkAction(AdminUserBulkRequest $request, ApiTokenRegenerator $regenerator): RedirectResponse|JsonResponse
    {
        $ids = $request->ids();
        $action = $request->validated('action');
        if ($action === 'regenerate_api_tokens') {
            $result = $regenerator->selected((int) Auth::id(), $ids, $request->boolean('notify_users'));

            return response()->json($result);
        }
        $query = User::query()->manageableBy((int) Auth::id())->whereKey($ids);
        if ($action !== 'delete') {
            $query->where('verified', false)->whereNull('email_verified_at');
        }
        $count = 0;
        foreach ($query->lazyById(50) as $user) {
            if ($action === 'delete') {
                $count += (int) $user->delete();
            } elseif ($action === 'verify') {
                $count += (int) $user->markEmailAsVerified();
            } else {
                $user->sendEmailVerificationNotification();
                $count++;
            }
        }
        Cache::forget(AdminDashboardSnapshotService::CACHE_KEY);
        $message = match ($action) {
            'delete' => ' user(s) soft-deleted successfully.',
            'verify' => ' user(s) marked as verified successfully.',
            default => ' verification email(s) queued successfully.',
        };

        return back()->with('success', $count.$message)->with('skipped', count($ids) - $count);
    }

    public function destroy(Request $request): RedirectResponse
    {
        $request->validate(['id' => ['required', 'integer', 'min:1']]);
        $user = User::query()->manageableBy((int) Auth::id())->find($request->integer('id'));
        if (! $user) {
            return back()->with('error', 'This account cannot be deleted.');
        }
        $user->delete();
        Cache::forget(AdminDashboardSnapshotService::CACHE_KEY);

        return redirect()->route('admin.user-list', $this->listContext($request))
            ->with('success', 'User "'.$user->username.'" has been deleted successfully.');
    }

    public function resendVerification(Request $request): RedirectResponse
    {
        $user = $this->unverifiedUser($request);
        $user->sendEmailVerificationNotification();

        return back()->with('success', 'Email verification for '.$user->username.' sent');
    }

    public function verify(Request $request): RedirectResponse
    {
        $user = $this->unverifiedUser($request);
        $user->markEmailAsVerified();
        Cache::forget(AdminDashboardSnapshotService::CACHE_KEY);

        return back()->with('success', 'Email verification for '.$user->username.' completed');
    }

    private function unverifiedUser(Request $request): User
    {
        $request->validate(['id' => ['required', 'integer', 'min:1']]);
        $user = User::query()->excludeSharing()->findOrFail($request->integer('id'));
        if ($user->hasVerifiedEmail()) {
            throw ValidationException::withMessages(['id' => 'This account is already verified.']);
        }

        return $user;
    }

    public function destroyPasskey(Request $request, Passkey $passkey): RedirectResponse|JsonResponse
    {
        $targetUser = $passkey->authenticatable;
        $targetUserId = $targetUser?->id;
        $targetUsername = $targetUser?->username;
        $passkeyName = $passkey->name;

        $passkey->delete();

        Log::channel('admin')->info('Admin deleted user passkey', [
            'admin_user_id' => Auth::id(),
            'target_user_id' => $targetUserId,
            'target_username' => $targetUsername,
            'passkey_id' => $passkey->id,
            'passkey_name' => $passkeyName,
        ]);

        if ($request->expectsJson()) {
            return response()->json(['ok' => true]);
        }

        $redirect = $targetUserId
            ? redirect()->route('admin.user-edit', ['id' => $targetUserId, 'list' => $this->listContext($request)])
            : redirect()->route('admin.user-list');

        return $redirect->with('success', 'Passkey deleted successfully.');
    }

    public function wipePasskeys(Request $request): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'confirmation' => ['required', 'string', 'in:WIPE'],
        ]);

        $target = User::findOrFail((int) $validated['user_id']);
        $wipedCount = $target->passkeys()->count();
        $target->passkeys()->delete();

        Log::channel('admin')->warning('Admin wiped user passkeys', [
            'admin_user_id' => Auth::id(),
            'target_user_id' => $target->id,
            'target_username' => $target->username,
            'wiped_count' => $wipedCount,
        ]);

        $message = "{$wipedCount} passkeys removed from {$target->username}. They can now regain access with their password or an admin-issued reset.";

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'wiped_count' => $wipedCount,
                'message' => $message,
            ]);
        }

        return redirect()->route('admin.user-edit', ['id' => $target->id, 'list' => $this->listContext($request)])->with('success', $message);
    }
}
