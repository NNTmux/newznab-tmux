<blockquote class="space-y-2 rounded-control border-s-4 border-accent bg-surface-sunken p-4 text-sm text-fg-muted">
    <a href="{{ $quoted->url() }}" class="font-semibold text-link">{{ $quoted->author?->username ?? __('Deleted member') }} · #{{ $quoted->sequence }}</a>
    @include('forum.partials.body', ['message' => $quoted])
</blockquote>
