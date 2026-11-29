{{--
    Shared button. Renders <a> when href is given. Variants: primary, secondary, soft, muted, ghost,
    success, danger, warning, and the tinted soft-success, soft-danger, soft-info for colour-coded
    row actions. Sizes: sm, md, lg, icon. `loading` disables it and shows a spinner.

    Colour belongs in the variant: a text colour class passed from outside does not reliably win
    over the variant's own text colour.
--}}
@blaze
@props([
    'type' => 'button',
    'variant' => 'primary',
    'size' => 'md',
    'icon' => null,
    'href' => null,
    'loading' => false,
])

@php
    $base = 'inline-flex items-center justify-center gap-2 rounded-control border font-semibold transition duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 focus-visible:ring-offset-2 focus-visible:ring-offset-canvas disabled:cursor-not-allowed disabled:opacity-60 aria-disabled:pointer-events-none aria-disabled:opacity-60';

    $sizes = [
        'sm' => 'min-h-9 px-3 py-1.5 text-xs',
        'md' => 'min-h-11 px-4 py-2 text-sm',
        'lg' => 'min-h-12 px-6 py-3 text-base',
        'icon' => 'h-11 w-11 p-0 text-sm',
    ];

    $variants = [
        'primary' => 'border-transparent bg-accent text-on-accent shadow-raised hover:bg-accent-hover',
        'secondary' => 'border-line bg-surface text-fg shadow-raised hover:bg-surface-hover',
        'soft' => 'border-transparent bg-primary-50 text-link hover:bg-primary-100 dark:bg-primary-950/50 dark:hover:bg-primary-900/60',
        'soft-success' => 'border-transparent bg-success-50 text-success-700 hover:bg-success-100 dark:bg-success-950/50 dark:text-success-300 dark:hover:bg-success-900/60',
        'soft-danger' => 'border-transparent bg-danger-50 text-danger-700 hover:bg-danger-100 dark:bg-danger-950/50 dark:text-danger-300 dark:hover:bg-danger-900/60',
        'soft-info' => 'border-transparent bg-info-50 text-info-700 hover:bg-info-100 dark:bg-info-950/50 dark:text-info-300 dark:hover:bg-info-900/60',
        'muted' => 'border-transparent bg-surface-sunken text-fg hover:bg-surface-hover',
        'ghost' => 'border-transparent bg-transparent text-fg hover:bg-surface-hover',
        'success' => 'border-transparent bg-success-700 text-white shadow-raised hover:bg-success-800',
        'danger' => 'border-transparent bg-danger-600 text-white shadow-raised hover:bg-danger-700',
        'warning' => 'border-transparent bg-warning-400 text-warning-950 shadow-raised hover:bg-warning-500',
    ];

    $classes = $base.' '.($sizes[$size] ?? $sizes['md']).' '.($variants[$variant] ?? $variants['primary']);
    $iconClass = $loading ? 'fa-solid fa-spinner fa-spin' : $icon;
@endphp

@if($href)
    <a href="{{ $href }}" {{ $attributes->merge(['class' => $classes]) }} @if($loading) aria-disabled="true" aria-busy="true" @endif>
        @if($iconClass)
            <i aria-hidden="true" class="{{ $iconClass }}"></i>
        @endif
        {{ $slot }}
    </a>
@else
    <button type="{{ $type }}" {{ $attributes->merge(['class' => $classes]) }} @if($loading) disabled aria-busy="true" @endif>
        @if($iconClass)
            <i aria-hidden="true" class="{{ $iconClass }}"></i>
        @endif
        {{ $slot }}
    </button>
@endif
