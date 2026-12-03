# Role stacking (pending roles)

A role bought while another paid role is still running is queued: it starts when the current role expires. The queue is stored twice and both copies must agree:

- `users.pending_roles_id` / `users.pending_role_start_date`: the next role only.
- `user_role_history` rows with `change_reason = 'stacked_role_change'`: every queued purchase, with its start (`effective_date`) and end (`new_expiry_date`). The purchased years and promotion days exist only here.

`User::queuedPurchaseExpiry()` finds the purchase by `effective_date = pending_role_start_date`, so changing one without the other makes activation fall back to the role's default duration.

## The pending role always starts at `rolechangedate`

`User::syncPendingRoleSchedule()` is the only code that moves queued dates. It moves the user row and every queued history row together, each purchase keeping its length. `UserServiceObserver::updated()` calls it whenever `rolechangedate` changes, so every writer of the expiry is covered (admin edit, same-role renewal, activation, repair command).

- Change the expiry through an Eloquent model that was loaded with its pending fields. A query-builder update (`User::where(...)->update()`, `DB::table('users')`) fires no events and leaves the queue behind; call `syncPendingRoleSchedule()` yourself afterwards.
- Do not write `pending_role_start_date` or a queued row's dates anywhere else.
- A cleared expiry (`null`) leaves the queue untouched: a role that never expires has no end to queue behind.

## No nested save inside the `updated` event

`syncPendingRoleSchedule()` writes the user row with a query-builder update and `syncOriginalAttribute()`. A nested `update()` / `saveQuietly()` there would call `syncOriginal()` on the whole model, and `UserActivityObserver::updated()`, which runs later and checks `isDirty('roles_id')`, would stop logging role changes.

## Existing rows

`php artisan role:manage sync-pending {user}` (or `--all`) lists pending roles whose start differs from the current expiry and moves them after confirmation.
