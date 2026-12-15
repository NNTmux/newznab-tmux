{{-- Admin pagination wrapper --}}
@props([
    'paginator',
    'position' => 'bottom',
])

@if($paginator->hasPages())
    @php
        $borderClass = $position === 'top'
            ? 'border-b border-gray-200 dark:border-gray-700'
            : 'border-t border-gray-200 dark:border-gray-700';
    @endphp
    <nav class="admin-pagination px-3 py-3 sm:px-4 {{ $borderClass }}" aria-label="Pagination">
        {{ $paginator->onEachSide(2)->links() }}
    </nav>
@endif
