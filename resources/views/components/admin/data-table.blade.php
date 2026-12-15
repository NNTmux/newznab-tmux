{{-- Admin data table with consistent thead styling --}}
@props([
    'dense' => true,
    'sticky' => false,
    'striped' => false,
])

<div class="admin-data-table-wrap overflow-x-auto overscroll-x-contain rounded-2xl border">
    <table {{ $attributes->merge(['class' => 'w-full table-auto text-sm tabular-nums']) }}>
        @if(isset($head))
            <thead @class([
                'admin-data-table__head',
                'sticky top-0 z-10' => $sticky,
            ])>
                <tr>
                    {{ $head }}
                </tr>
            </thead>
        @endif
        <tbody @class([
            'divide-y divide-line',
            'admin-rows-striped' => $striped,
            'admin-rows-dense' => $dense,
        ])>
            {{ $slot }}
        </tbody>
    </table>
</div>
