<div class="mt-4 border-t border-line pt-4">
    <h3 class="font-semibold">Current queue</h3>
    <ol class="my-3 space-y-2 border-l-2 border-line pl-3">
        @forelse($pending as $item)
            <li>
                <strong>{{ $item['role_name'] }}</strong>
                <span class="block text-fg-muted">{{ $item['start_date']->format('d M Y H:i') }} – {{ $item['end_date']?->format('d M Y H:i') ?? 'No expiry' }}</span>
            </li>
        @empty
            <li>{{ $roles->find($user->pending_roles_id)?->name ?? 'Unknown role' }} · {{ $user->pending_role_start_date->format('d M Y H:i') }}</li>
        @endforelse
    </ol>
    <label class="flex items-center gap-2 text-danger-700 dark:text-danger-300">
        <input type="checkbox" name="cancel_pending_role" value="1" @checked(old('cancel_pending_role'))> Cancel all pending roles on save
    </label>
</div>
