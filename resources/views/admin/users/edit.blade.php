@extends('layouts.admin')

@section('content')
@php
    $editing = $user->exists;
    $currentRole = $roles->find($user->roles_id)?->name;
    $manageable = $editing && auth()->id() !== $user->id && $currentRole !== 'Admin' && !$user->roles->contains('name', 'Admin');
    $backUrl = route('admin.user-list', $list);
@endphp
<div class="user-admin" x-data="adminUserEdit" data-zone="{{ config('app.timezone') }}">
    <x-admin.page-header :title="$editing ? $user->username : $title" icon="fas fa-user"
        :subtitle="$editing ? 'Account #'.$user->id.' · '.$currentRole.' · '.($user->hasVerifiedEmail() ? 'Verified' : 'Unverified') : 'Create an account and set its access.'">
        <x-slot:actions>
            @if($editing)
                <x-admin.button :href="url('admin/user-role-history/'.$user->id)" tone="gray" icon="fas fa-history">Role history</x-admin.button>
            @endif
        </x-slot:actions>
    </x-admin.page-header>
    @if($errors->any())
        <ul role="alert" class="user-panel mb-4 text-danger-700 dark:text-danger-300">
            @foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach
        </ul>
    @endif
    <div class="user-editor">
        <div class="space-y-4">
            <form method="post" action="{{ route('admin.user-edit', ['list'=>$list]) }}" class="space-y-4" id="user-editor">
                @csrf
                <input type="hidden" name="action" value="submit">
                @if($editing)<input type="hidden" name="id" value="{{ $user->id }}">@endif
                <section class="user-panel">
                    <h2><i class="fas fa-id-card" aria-hidden="true"></i> Account</h2>
                    <div class="user-fields">
                        <label>Username<input name="username" type="text" maxlength="50" required value="{{ old('username', $user->username) }}"></label>
                        <label>Email<input name="email" type="email" maxlength="255" required value="{{ old('email', $user->email) }}"></label>
                    </div>
                    <div class="mt-4">
                        <label for="password">{{ $editing ? 'New password (optional)' : 'Password' }}</label>
                        <div class="mt-1 flex gap-2">
                            <input id="password" type="password" name="password" minlength="8" maxlength="255" autocomplete="new-password" @required(!$editing)
                                placeholder="{{ $editing ? 'Leave blank to keep password' : 'At least 8 characters' }}">
                            <button type="button" class="user-tag shrink-0" @click="togglePassword" x-text="passwordLabel">Show</button>
                        </div>
                    </div>
                </section>
                @include('admin.users.partials.role-expiry')
                @include('admin.users.partials.view-preferences')
            </form>
            @if($editing)
                @if($manageable)
                    <section class="user-panel">
                        <h2><i class="fas fa-key" aria-hidden="true"></i> API token</h2>
                        <p class="mb-3 text-fg-muted">Replace the token used by API clients, RSS feeds and NZB download links.</p>
                        <x-admin.button tone="gray" data-id="{{ $user->id }}" data-username="{{ $user->username }}" @click="openSingleToken">Regenerate API token</x-admin.button>
                        @include('admin.users.partials.api-tokens')
                    </section>
                @endif
                @include('admin.users.partials.passkeys')
                @if($manageable)
                    <form class="user-panel" method="post" action="{{ route('admin.user-delete', ['list'=>$list]) }}">
                        @csrf
                        <input type="hidden" name="id" value="{{ $user->id }}">
                        <h2>Delete account</h2>
                        <p class="mb-3 text-fg-muted">This stops sign-in. You can restore the account from Deleted Users.</p>
                        <x-admin.button type="submit" tone="danger" data-confirm="Move {{ $user->username }} to deleted users?">Move to deleted</x-admin.button>
                    </form>
                @endif
            @endif
        </div>
        @if($editing)
            @include('admin.users.partials.activity-stats')
        @endif
    </div>
    <div class="user-save">
        <x-admin.button tone="gray" :href="$backUrl">Cancel</x-admin.button>
        <x-admin.button type="submit" form="user-editor" icon="fas fa-check">{{ $editing ? 'Save changes' : 'Create user' }}</x-admin.button>
    </div>
</div>
@endsection
