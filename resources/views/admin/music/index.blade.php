@extends('layouts.admin')

@section('content')
<div class="space-y-6">
    <x-admin.page-header :title="$title" icon="fas fa-music" />
    <x-admin.card>
        <x-admin.list-search :action="url('admin/music-list')" name="musicsearch" :value="$lastSearch ?? ''"
                             placeholder="Search by artist or album" label="Search by artist or album" />

        <!-- Music List Table -->
        @if(!empty($musicList) && count($musicList) > 0)
            <x-admin.data-table>
                <x-slot:head>
                    <x-admin.th>ID</x-admin.th>
                    <x-admin.th>Title</x-admin.th>
                    <x-admin.th>Artist</x-admin.th>
                    <x-admin.th>Publisher</x-admin.th>
                    <x-admin.th>Year</x-admin.th>
                    <x-admin.th>Genre</x-admin.th>
                    <x-admin.th>Tracks</x-admin.th>
                    <x-admin.th>Cover</x-admin.th>
                    <x-admin.th>Actions</x-admin.th>
                </x-slot:head>

                        @foreach($musicList as $music)
                            <tr class="hover:bg-gray-50 dark:hover:bg-gray-700">
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900 dark:text-gray-200">
                                    {{ $music->id ?? 'N/A' }}
                                </td>
                                <td class="px-6 py-4">
                                    <div class="text-sm font-medium text-gray-900 dark:text-gray-200">
                                        {{ $music->title ?? 'N/A' }}
                                    </div>
                                </td>
                                <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400">
                                    {{ $music->artist ?? 'N/A' }}
                                </td>
                                <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400">
                                    {{ $music->publisher ?? 'N/A' }}
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500 dark:text-gray-400">
                                    {{ $music->year ?? 'N/A' }}
                                </td>
                                <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400">
                                    {{ \Illuminate\Support\Str::limit($music->genre ?? 'N/A', 30) }}
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500 dark:text-gray-400">
                                    {{ $music->tracks ?? 'N/A' }}
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm">
                                    @if(!empty($music->cover) && $music->cover == 1)
                                        <x-admin.badge tone="success" icon="fas fa-check">Yes</x-admin.badge>
                                    @else
                                        <x-admin.badge tone="danger" icon="fas fa-times">No</x-admin.badge>
                                    @endif
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm font-medium">
                                    <a href="{{ url('admin/music-edit?id=' . $music->id) }}" class="text-link dark:text-primary-400 hover:text-primary-900">
                                        <i aria-hidden="true" class="fas fa-edit"></i> Edit
                                    </a>
                                </td>
                            </tr>
                        @endforeach
            </x-admin.data-table>
            <x-admin.pagination :paginator="$musicList->withQueryString()" />
        @else
            <div class="px-6 py-12 text-center">
                <i aria-hidden="true" class="fas fa-music text-gray-400 text-5xl mb-4"></i>
                <p class="text-gray-500 dark:text-gray-400 text-lg">
                    @if(!empty($lastSearch))
                        No music found matching "{{ $lastSearch }}".
                    @else
                        No music found in the database.
                    @endif
                </p>
            </div>
        @endif
    </x-admin.card>
</div>
@endsection
