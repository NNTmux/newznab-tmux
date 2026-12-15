<section class="user-panel">
    <h2><i class="fas fa-user-shield" aria-hidden="true"></i> Role and expiry</h2>
    <div class="user-fields">
        <label>Role
            <select name="role" x-ref="role" data-current="{{ $user->roles_id }}" @change="changeRole" required>
                @foreach($roles as $role)
                    <option value="{{ $role->id }}" data-invites="{{ $role->defaultinvites }}" @selected((string)old('role',$user->roles_id) === (string)$role->id)>{{ $role->name }}</option>
                @endforeach
            </select>
        </label>
        <label>Expiry ({{ config('app.timezone') }})
            <input name="rolechangedate" x-ref="expiry" @input="preview" type="datetime-local" step="1" value="{{ old('rolechangedate', $user->rolechangedate?->format('Y-m-d\TH:i:s')) }}">
        </label>
    </div>
    <div class="mt-3 flex flex-wrap gap-1.5" @click="setExpiry">
        @foreach([1,7,30,90,365] as $days)
            <button type="button" class="user-tag" data-hours="{{ $days * 24 }}">+{{ $days }}d</button>
        @endforeach
        @foreach([1,6,12,24] as $hours)
            <button type="button" class="user-tag" data-hours="{{ $hours }}">+{{ $hours }}h</button>
        @endforeach
        <button type="button" class="user-tag" data-hours="end">End of today</button>
        <button type="button" class="user-tag" data-hours="clear">Clear</button>
    </div>
    @if($editing)
        <div class="mt-4" x-show="changing" x-cloak>
            <input type="hidden" name="stack_role" value="0">
            <label class="flex items-center gap-2">
                <input type="checkbox" name="stack_role" value="1" x-ref="stack" @change="preview" @checked(old('stack_role', true))>
                Queue after the current role and any pending roles
            </label>
        </div>
        <p class="mt-3 text-fg-muted" aria-live="polite" x-text="summary"></p>
        @if($user->hasPendingRole())
            @include('admin.users.partials.pending-role')
        @endif
    @endif
</section>
