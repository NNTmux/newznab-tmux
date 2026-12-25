@extends('layouts.admin')

@section('content')
@php
    $url = route($deleted ? 'admin.deleted.users.index' : 'admin.user-list');
    $context = $params + ['page' => $userlist->currentPage()];
    $sorts = ['username' => 'Username', 'email' => 'Email', 'role' => 'Role', 'verification' => 'Verification',
        'createdat' => 'Registered', 'lastlogin' => 'Last login', 'host' => 'Host', 'apiaccess' => 'Last API access',
        'grabs' => 'Total grabs', 'rolechangedate' => 'Expiry', 'apirequests' => 'API requests (24h)'];
    if ($deleted) {
        $sorts['deletedat'] = 'Deleted';
    }
    $status = $filters['status'] ?? '';
    $now = now();
    $soon = $now->copy()->addDays(7);
@endphp
<div class="user-admin" x-data="adminUserList" @click="handleClick" @keydown.escape="closeMenu" @click.outside="closeMenu">
    <x-admin.page-header :title="$title" icon="fas fa-users" :subtitle="number_format($userlist->total()).' matching accounts'">
        <x-slot:actions>
            @if($deleted)
                <x-admin.button :href="route('admin.user-list')" tone="gray" icon="fas fa-arrow-left">All users</x-admin.button>
            @else
                @if($status !== 'deleted')
                    <x-admin.button tone="gray" icon="fas fa-key" @click="previewAllTokens" x-bind:disabled="tokenRunActive">Regenerate all API tokens</x-admin.button>
                @endif
                <x-admin.button :href="route('admin.deleted.users.index')" tone="gray" icon="fas fa-trash-can">Manage deleted</x-admin.button>
                <x-admin.button :href="route('admin.user-edit', ['action'=>'add', 'list'=>$context])" icon="fas fa-plus">Add user</x-admin.button>
            @endif
        </x-slot:actions>
    </x-admin.page-header>
    @if(!$deleted && $status !== 'deleted')
        @include('admin.users.partials.api-tokens')
    @endif
    @if($errors->any())
        <p role="alert" class="mb-3 text-danger-600">{{ $errors->first() }}</p>
    @endif
    @if(session('skipped'))
        <p role="status" class="mb-3">{{ session('skipped') }} ineligible accounts skipped.</p>
    @endif
    <section class="user-panel mb-4" aria-label="Find users">
        @unless($deleted)
            <nav class="user-tabs" aria-label="Account status">
                @foreach([''=>'All', 'active'=>'Active', 'unverified'=>'Unverified', 'disabled'=>'Disabled', 'deleted'=>'Deleted'] as $value=>$label)
                    <a href="{{ $url.'?'.http_build_query(array_filter(array_replace($params, ['status'=>$value]), fn ($v) => $v !== '')) }}" @if($status === $value) aria-current="page" @endif>{{ $label }}</a>
                @endforeach
            </nav>
        @endunless
        <form method="get" action="{{ $url }}">
            @if($status)<input type="hidden" name="status" value="{{ $status }}">@endif
            <div class="user-search">
                <input type="search" aria-label="Search username or email" placeholder="Search username or email" name="q" value="{{ $filters['q'] ?? '' }}" maxlength="255">
                <select aria-label="Sort users" name="ob" @change="applyFilters">
                    @foreach($sorts as $key=>$label)
                        @foreach(['asc'=>'↑','desc'=>'↓'] as $dir=>$arrow)
                            <option value="{{ $key.'_'.$dir }}" @selected($params['ob'] === $key.'_'.$dir)>{{ $label }} {{ $arrow }}</option>
                        @endforeach
                    @endforeach
                </select>
                <select aria-label="Users per page" name="per_page" @change="applyFilters">
                    @foreach([25,50,100] as $size)
                        <option value="{{ $size }}" @selected($size === $params['per_page'])>{{ $size }} / page</option>
                    @endforeach
                </select>
                <x-admin.button type="submit" icon="fas fa-search">Search</x-admin.button>
            </div>
            <details class="mt-3">
                <summary class="w-fit cursor-pointer font-semibold text-link">More filters</summary>
                <div class="user-fields mt-3">
                    @foreach(['username'=>'Username','email'=>'Email','host'=>'Host or IP'] as $key=>$label)
                        <label>{{ $label }}<input type="text" name="{{ $key }}" value="{{ $filters[$key] ?? '' }}"></label>
                    @endforeach
                    <label>Role
                        <select name="role">
                            <option value="">All roles</option>
                            @foreach($role_names as $id=>$name)
                                <option value="{{ $id }}" @selected(($filters['role'] ?? '') === (string)$id)>{{ $name }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>Verification
                        <select name="verified">
                            <option value="">Any</option>
                            <option value="1" @selected(($filters['verified'] ?? '') === '1')>Verified</option>
                            <option value="0" @selected(($filters['verified'] ?? '') === '0')>Unverified</option>
                        </select>
                    </label>
                    @foreach($deleted ? ['created','deleted'] : ['created'] as $field)
                        @foreach(['from','to'] as $bound)
                            <label>{{ ucfirst($field).' '.$bound }}<input type="date" name="{{ $field.'_'.$bound }}" value="{{ $filters[$field.'_'.$bound] ?? '' }}"></label>
                        @endforeach
                    @endforeach
                </div>
                <x-admin.button type="submit" class="mt-3">Apply filters</x-admin.button>
            </details>
        </form>
        @if($filters)
            <div class="mt-3 flex flex-wrap items-center gap-2">
                @foreach($filters as $key=>$value)
                    <a class="user-tag" href="{{ $url.'?'.http_build_query(Arr::except($params, $key)) }}">
                        {{ ucfirst(str_replace('_',' ', $key === 'q' ? 'search' : $key)) }} · {{ match($key) {'role'=>$role_names[$value] ?? $value, 'verified'=>$value ? 'Yes' : 'No', default=>$value} }} ×
                    </a>
                @endforeach
                <a class="text-link" href="{{ $url }}">Clear all</a>
            </div>
        @endif
    </section>
    @if($userlist->isEmpty())
        <div class="user-panel text-center">No accounts on this page. <a class="text-link" href="{{ $url }}">Reset filters</a></div>
    @else
        <form method="post" id="user-single" @submit.prevent="confirmSingle">
            @csrf
            <input type="hidden" name="id">
            @foreach($context as $key=>$value)
                <input type="hidden" name="list[{{ $key }}]" value="{{ $value }}">
            @endforeach
        </form>
        <form method="post" id="user-bulk" action="{{ route($deleted ? 'admin.deleted.users.bulk' : 'admin.user-list.bulk') }}" @submit.prevent="confirmBulk">
            @csrf
            <div class="user-bulk">
                <label class="flex items-center gap-2"><input type="checkbox" x-ref="all" @change="selectAll" aria-label="Select all on page"><span aria-live="polite"><span x-text="selected">0</span> selected</span></label>
                <select name="action" required aria-label="Bulk action" @change="updateSelection">
                    <option value="">Bulk action</option>
                    @if($deleted)
                        <option value="restore">Restore</option>
                        <option value="delete" data-permanent>Delete permanently</option>
                    @else
                        @if($status !== 'deleted')
                            <option value="regenerate_api_tokens">Regenerate API tokens</option>
                        @endif
                        <option value="verify">Mark verified</option>
                        <option value="resend_verification">Resend verification</option>
                        <option value="delete">Move to deleted</option>
                    @endif
                </select>
                <x-admin.button type="submit" tone="gray" x-bind:disabled="!eligible">Apply</x-admin.button>
                <span class="text-fg-muted" x-text="skipped"></span>
            </div>
        </form>
        <table class="user-table" aria-label="{{ $title }}">
            <thead><tr>
                <x-admin.th>Account</x-admin.th>
                <x-admin.th>Role &amp; expiry</x-admin.th>
                <x-admin.th>{{ $deleted ? 'Deletion' : 'Last 24 hours' }}</x-admin.th>
                <x-admin.th>Actions</x-admin.th>
            </tr></thead>
            @foreach($userlist as $member)
                @php
                    $id = $member->id;
                    $verified = $member->hasVerifiedEmail();
                    $role = $role_names[$member->roles_id] ?? 'Unknown';
                    $protected = $id === auth()->id() || $role === 'Admin' || $member->roles->contains('name','Admin');
                    $expiry = $member->rolechangedate;
                @endphp
                <tbody data-name="{{ $member->username }}">
                <tr>
                    <td>
                        <div class="user-id">
                            <input type="checkbox" form="user-bulk" name="user_ids[]" aria-label="Select {{ $member->username }}" value="{{ $id }}"
                                @disabled(!$deleted && ($protected || $member->trashed())) @if($protected) data-protected @endif @if(!$verified) data-unverified @endif>
                            <div>
                                <strong>{{ $member->username }}</strong>
                                <span class="user-state" data-ok="{{ (int)$verified }}">{{ $verified ? 'Verified' : 'Unverified' }}</span>
                                @if($member->trashed() && !$deleted)<span class="user-state">Deleted</span>
                                @elseif($member->is_disabled)<span class="user-state">Disabled</span>@endif
                                <small>{{ $member->email }}</small>
                            </div>
                        </div>
                    </td>
                    <td>
                        <strong>{{ $role }}</strong>
                        @if($expiry)
                            <small @class(['text-warning-700 dark:text-warning-300'=>$expiry <= $soon])>{{ $expiry <= $now ? 'Expired' : 'Until' }} {{ $expiry->format('d M Y') }}</small>
                        @else
                            <small>No expiry</small>
                        @endif
                        @if($member->pending_roles_id)
                            <small>Next · {{ $role_names[$member->pending_roles_id] ?? 'Unknown' }} {{ $member->pending_role_start_date?->format('d M Y') }}</small>
                        @endif
                    </td>
                    <td data-label="{{ $deleted ? 'Deletion' : 'Last 24 hours' }}">
                        @if($deleted)
                            <strong>{{ $member->deleted_at?->format('d M Y H:i') }}</strong>
                            <small>Deleted By · {{ $member->deleted_by ?: 'Unknown' }}</small>
                            @if($member->gdpr_erasure_request_id)
                                <a class="text-link" href="{{ route('admin.gdpr-requests.show', $member->gdpr_erasure_request_id) }}">GDPR erasure</a>
                            @endif
                        @else
                            <strong>{{ number_format($member->daily_api_count) }}</strong> API
                            <small>{{ number_format($member->daily_download_count) }} {{ Str::plural("download", $member->daily_download_count) }}</small>
                        @endif
                    </td>
                    <td>
                        <div class="user-actions">
                            <button type="button" data-details aria-expanded="false" aria-controls="details-{{ $id }}">Details</button>
                            @if($member->trashed())
                                <button form="user-single" formaction="{{ route('admin.deleted.users.restore', $id) }}" value="{{ $id }}">Restore</button>
                                @if($deleted && !$protected)
                                    <button form="user-single" formaction="{{ route('admin.deleted.users.permanent-delete', $id) }}" value="{{ $id }}" data-danger aria-label="Delete permanently" title="Delete permanently"><i class="fas fa-trash" aria-hidden="true"></i></button>
                                @endif
                            @else
                                <a href="{{ route('admin.user-edit', ['id'=>$id, 'list'=>$context]) }}">Edit</a>
                                <details class="user-more">
                                    <summary aria-label="More actions for {{ $member->username }}"><i class="fas fa-ellipsis" aria-hidden="true"></i></summary>
                                    <div>
                                        <a href="{{ url('admin/user-role-history/'.$id) }}">Role history</a>
                                        @unless($verified)
                                            <button form="user-single" formaction="{{ route('admin.verify') }}" value="{{ $id }}">Mark verified</button>
                                            <button form="user-single" formaction="{{ route('admin.resend-verification') }}" value="{{ $id }}">Resend verification</button>
                                        @endunless
                                        @unless($protected)
                                            <button type="button" data-id="{{ $id }}" data-username="{{ $member->username }}" @click="openSingleToken">Regenerate API token</button>
                                            <button form="user-single" formaction="{{ route('admin.user-delete') }}" value="{{ $id }}" data-danger>Move to deleted</button>
                                        @endunless
                                    </div>
                                </details>
                            @endif
                        </div>
                    </td>
                </tr>
                <tr id="details-{{ $id }}" hidden>
                    <td colspan="4">
                        <dl data-id="{{ $id }}" data-host="{{ $member->host }}"
                            data-registered="{{ $member->created_at?->format('d M Y H:i') ?? 'Unknown' }}"
                            data-login="{{ $member->lastlogin?->format('d M Y H:i') ?? 'Never' }}"
                            data-grabs="{{ number_format($member->grabs) }}"
                            data-country="{{ route('admin.user-country', $id) }}"></dl>
                    </td>
                </tr>
                </tbody>
            @endforeach
        </table>
        <x-admin.pagination :paginator="$userlist" />
    @endif
</div>
@endsection
