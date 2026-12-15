{{-- Compact filter panel for admin list pages --}}
<div {{ $attributes->merge(['class' => 'admin-filters border-b border-line p-4 sm:p-5']) }}>
    {{ $slot }}
</div>
