<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\BasePageController;
use App\Http\Requests\Admin\AdminUserBulkRequest;
use App\Models\User;
use App\Services\AdminDashboardSnapshotService;
use App\Services\Gdpr\GdprErasureService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

class DeletedUsersController extends BasePageController
{
    public function bulkAction(AdminUserBulkRequest $request, GdprErasureService $erasureService): RedirectResponse
    {
        $restore = $request->validated('action') === 'restore';
        $ids = $request->ids();
        $users = User::onlyTrashed()->excludeSharing()->whereKey($ids);
        if (! $restore) {
            $users->manageableBy((int) Auth::id());
        }

        $count = 0;
        $actor = Auth::user();
        foreach ($users->lazyById(50) as $user) {
            if ($restore) {
                $count += (int) $user->restore();
            } else {
                $erasureService->forceDeleteWithErasure($user, $actor instanceof User ? $actor : null);
                $count++;
            }
        }
        Cache::forget(AdminDashboardSnapshotService::CACHE_KEY);
        $message = $restore ? ' user(s) restored successfully.' : ' user(s) permanently deleted with GDPR cleanup.';

        return back()->with('success', $count.$message)->with('skipped', count($ids) - $count);
    }

    /**
     * Restore single user.
     */
    public function restore(mixed $id): mixed
    {
        $user = User::onlyTrashed()->excludeSharing()->find($id);
        if ($user) {
            $user->restore();
            Cache::forget(AdminDashboardSnapshotService::CACHE_KEY);

            return redirect()->back(fallback: route('admin.deleted.users.index'))->with('success', "User '{$user->username}' has been restored successfully.");
        }

        return redirect()->route('admin.deleted.users.index')->with('error', 'User not found.');
    }

    /**
     * Permanently delete single user.
     */
    public function permanentDelete(mixed $id, GdprErasureService $erasureService): mixed
    {
        $user = User::onlyTrashed()->manageableBy((int) Auth::id())->find($id);
        if ($user) {
            $username = $user->username;
            $actor = Auth::user();
            $erasureService->forceDeleteWithErasure($user, $actor instanceof User ? $actor : null);
            Cache::forget(AdminDashboardSnapshotService::CACHE_KEY);

            return redirect()->back(fallback: route('admin.deleted.users.index'))->with('success', "User '{$username}' has been permanently deleted with GDPR cleanup.");
        }

        return redirect()->route('admin.deleted.users.index')->with('error', 'User not found.');
    }
}
