<div class="dashboard-columns grid gap-4">
    <section class="dashboard-panel" :class="{ 'col-span-full': !payments.length }" aria-labelledby="recent-title">
        <div class="dashboard-heading">
            <h2 id="recent-title"><i class="fas fa-clock-rotate-left" aria-hidden="true"></i>Recent user activity</h2>
        </div>
        <ul class="divide-y divide-line text-sm">
            <template x-for="activity in activities">
                <li class="flex items-center gap-3 py-2">
                    <span class="grid size-8 shrink-0 place-items-center rounded-full" :class="activity.icon_classes">
                        <i aria-hidden="true" :class="activity.iconClass"></i>
                    </span>
                    <span class="min-w-0 flex-1 wrap-anywhere" x-text="activity.description"></span>
                    <span class="text-xs text-fg-muted" x-text="activity.created_at_human"></span>
                </li>
            </template>
        </ul>
        <p class="dashboard-empty" x-show="!activities.length">No recent user activity.</p>
    </section>

    <section class="dashboard-panel" x-show="payments.length" x-cloak aria-labelledby="payments-title">
        <div class="dashboard-heading">
            <h2 id="payments-title"><i class="fas fa-coins" aria-hidden="true"></i>Last 5 payments</h2>
            <a href="{{ route('admin.payment-list') }}" class="dashboard-link ml-auto">View all <i class="fas fa-arrow-right" aria-hidden="true"></i></a>
        </div>
        <div class="grid grid-cols-2 gap-2">
            @foreach(['30d' => 'Last 30 days', 'year' => 'This year'] as $range => $label)
                <div class="min-w-0 rounded-xl bg-surface-sunken p-3 text-xs text-fg-muted">
                    <p>Revenue · {{ $label }}</p>
                    <p class="wrap-anywhere text-xl font-semibold tabular-nums text-fg" x-text="amount(revenue.revenue_{{ $range }})"></p>
                    <p><span x-text="number(revenue.count_{{ $range }})"></span> <span x-text="revenue.count_{{ $range }} === 1 ? 'payment' : 'payments'"></span></p>
                </div>
            @endforeach
        </div>
        <div class="mt-3 overflow-x-auto">
            <table aria-labelledby="payments-title">
                <thead><tr><x-admin.th>User / Date</x-admin.th><x-admin.th>Item</x-admin.th><x-admin.th align="right">Amount</x-admin.th><x-admin.th>State</x-admin.th></tr></thead>
                <tbody>
                    <template x-for="payment in payments" :key="payment.id">
                        <tr>
                            <td><p x-text="payment.username"></p><p class="whitespace-nowrap text-xs text-fg-muted" x-text="payment.created_at_formatted"></p></td>
                            <td class="min-w-28 wrap-anywhere" x-text="payment.item_description"></td>
                            <td class="text-right"><span x-text="payment.invoice_amount"></span> <span class="text-xs text-fg-muted" x-text="payment.coin"></span></td>
                            <td><span class="dashboard-badge" :class="payment.state.classes" x-text="payment.state.label"></span></td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
    </section>
</div>
