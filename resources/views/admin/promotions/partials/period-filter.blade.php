<x-admin.card class="p-4 sm:p-5">
    <form method="GET" action="{{ $action }}" class="flex flex-wrap items-end gap-4"
          x-data="periodFilter({{ $selectedPeriod === 'custom' ? 'true' : 'false' }})" x-ref="periodForm">
        <label class="flex flex-col gap-1">
            Time period
            <select name="period" @change="onPeriodChange()">
                @foreach (['7days' => 'Last 7 Days', '30days' => 'Last 30 Days', '90days' => 'Last 90 Days', 'year' => 'Last Year', 'all' => 'All Time', 'custom' => 'Custom Range'] as $value => $label)
                    <option value="{{ $value }}" @selected($selectedPeriod === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <fieldset class="flex min-w-0 flex-wrap items-end gap-4" x-show="showCustom" :disabled="!showCustom" x-cloak>
            <label class="flex flex-col gap-1">
                Start date
                <input type="date" name="start_date" value="{{ formatDate($startDate) }}">
            </label>
            <label class="flex flex-col gap-1">
                End date
                <input type="date" name="end_date" value="{{ formatDate($endDate) }}">
            </label>
            <x-admin.button type="submit" icon="fas fa-filter">Apply</x-admin.button>
        </fieldset>
    </form>
</x-admin.card>
