@extends('layouts.admin')

@section('content')
<div class="space-y-6">
    <x-admin.page-header :title="$title" icon="fas fa-gamepad" />
    <x-admin.card>
        <x-admin.list-search :action="url('admin/game-list')" name="gamesearch" :value="$lastSearch ?? ''"
                             placeholder="Search by game title" label="Search by game title" />

        <!-- Game List Table -->
        @if(!empty($gamelist) && count($gamelist) > 0)
            <x-admin.data-table>
                <x-slot:head>
                    <x-admin.th>ID</x-admin.th>
                    <x-admin.th>Title</x-admin.th>
                    <x-admin.th>Publisher</x-admin.th>
                    <x-admin.th>Genre</x-admin.th>
                    <x-admin.th>ESRB</x-admin.th>
                    <x-admin.th>Release Date</x-admin.th>
                    <x-admin.th>Cover</x-admin.th>
                    <x-admin.th>Actions</x-admin.th>
                </x-slot:head>

                        @foreach($gamelist as $game)
                            <tr class="hover:bg-gray-50 dark:hover:bg-gray-700">
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900 dark:text-gray-200">
                                    {{ $game['id'] ?? 'N/A' }}
                                </td>
                                <td class="px-6 py-4">
                                    <div class="text-sm font-medium text-gray-900 dark:text-gray-200">
                                        {{ $game['title'] ?? 'N/A' }}
                                    </div>
                                </td>
                                <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400">
                                    {{ $game['publisher'] ?? 'N/A' }}
                                </td>
                                <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400">
                                    {{ $game['genre'] ?? 'N/A' }}
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500 dark:text-gray-400">
                                    {{ $game['esrb'] ?? 'N/A' }}
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500 dark:text-gray-400">
                                    @if(!empty($game['releasedate']))
                                        {{ date('Y-m-d', $game['releasedate']) }}
                                    @else
                                        N/A
                                    @endif
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm">
                                    @if(!empty($game['cover']) && $game['cover'] == 1)
                                        <x-admin.badge tone="success" icon="fas fa-check">Yes</x-admin.badge>
                                    @else
                                        <x-admin.badge tone="danger" icon="fas fa-times">No</x-admin.badge>
                                    @endif
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm font-medium">
                                    <a href="{{ url('admin/game-edit?id=' . $game['id']) }}" class="text-link dark:text-primary-400 hover:text-primary-900">
                                        <i aria-hidden="true" class="fas fa-edit"></i> Edit
                                    </a>
                                </td>
                            </tr>
                        @endforeach
            </x-admin.data-table>
            <x-admin.pagination :paginator="$gamelist->withQueryString()" />
        @else
            @php
                $gamesEmptyMessage = ! empty($lastSearch) ? 'No games found matching "'.$lastSearch.'".' : 'No games found in the database.';
            @endphp
            <x-admin.empty-state icon="fas fa-gamepad" title="No games found" :message="$gamesEmptyMessage" />
        @endif
    </x-admin.card>
</div>
@endsection
