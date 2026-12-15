{{-- Dense action/filter bar for admin list pages --}}
<div {{ $attributes->merge(['class' => 'admin-toolbar border-b border-line p-3 sm:px-4']) }}>
    <div class="flex min-w-0 flex-wrap items-center justify-between gap-3">
        {{ $slot }}
    </div>
</div>
