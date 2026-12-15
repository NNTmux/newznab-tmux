<aside class="user-panel">
    <h2><i class="fas fa-chart-line" aria-hidden="true"></i> Activity</h2>
    <dl class="space-y-3">
        @foreach(['API requests · 24h'=>$user->daily_api_count, 'Downloads · 24h'=>$user->daily_download_count, 'Total grabs'=>$user->grabs] as $label=>$count)
            <div class="flex justify-between gap-3"><dt>{{ $label }}</dt><dd class="font-semibold tabular-nums">{{ number_format($count) }}</dd></div>
        @endforeach
        <div><dt>Last login</dt><dd>{{ $user->lastlogin?->format('d M Y H:i') ?? 'Never' }}</dd></div>
        <div><dt>Registered</dt><dd>{{ $user->created_at?->format('d M Y H:i') ?? 'Unknown' }}</dd></div>
    </dl>
    @unless($user->hasVerifiedEmail())
        <form method="post" class="mt-4 flex flex-wrap gap-2 border-t border-line pt-4">
            @csrf
            <input type="hidden" name="id" value="{{ $user->id }}">
            <button class="user-tag" formaction="{{ route('admin.verify') }}" data-confirm-type="info" data-confirm="Verify the saved email address?">Mark verified</button>
            <button class="user-tag" formaction="{{ route('admin.resend-verification') }}" data-confirm-type="info" data-confirm="Send a verification email to the saved address?">Resend verification</button>
        </form>
    @endunless
</aside>
