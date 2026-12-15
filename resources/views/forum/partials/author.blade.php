<span class="inline-flex flex-wrap items-center gap-2 text-sm">
    <span class="break-all font-semibold">{{ $author?->username ?? __('Deleted member') }}</span>
    @if ($author?->role)
        <x-badge tone="neutral" size="xs">{{ $author->role->name }}</x-badge>
    @endif
</span>
