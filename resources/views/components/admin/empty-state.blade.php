@props([
    'icon' => 'fas fa-circle-info',
    'title',
    'message' => null,
])

<div {{ $attributes->merge(['class' => 'empty-state px-4 py-10 text-center']) }}>
    <span class="empty-state__icon mb-3 inline-flex size-12 items-center justify-center rounded-2xl" aria-hidden="true"><i class="{{ $icon }} text-xl"></i></span>
    <h3 class="text-base font-semibold tracking-tight text-fg">{{ $title }}</h3>
    @if($message)
        <p class="mx-auto mt-1.5 max-w-lg text-sm text-fg-muted">{{ $message }}</p>
    @endif
    @if(trim($slot) !== '')
        <div class="mt-4">
            {{ $slot }}
        </div>
    @endif
</div>
