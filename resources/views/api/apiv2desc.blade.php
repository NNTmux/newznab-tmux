@extends('layouts.main')

@section('content')
<x-page-header :title="$title" eyebrow="Help" description="Connect an app, search for releases and download NZBs." icon="fas fa-code" />

@php
    $sampleGuid = '9ca52909ba9b9e5e6758d815fef4ecda';
    $functions = [
        ['Capabilities', 'Check the available categories and search options. No token is required.', 'capabilities'],
        ['Search', 'Find a release by name. Use query or id for the search term.', 'search?query=ubuntu'],
        ['Browse', 'See the newest movies and TV releases. Change cat to select other categories.', 'search?cat=2000,5000'],
        ['TV Search', 'Find an episode by show and season. Omit episode for a full season or use season=0 for specials.', 'tv?tvdbid=121361&season=2&episode=3'],
        ['Daily shows', 'Use the broadcast date instead of a season and episode number.', 'tv?query=Daily%20Show&airdate=2025-11-10'],
        ['Movies', 'Search by title and year or use an IMDb, TMDB or Trakt ID.', 'movies?query=Interstellar&year=2014'],
        ['Music', 'Find an artist or album. You can also filter by year.', 'audio?artist=Pink%20Floyd&album=The%20Wall'],
        ['Books', 'Search by author or title. Use cat=3030 to browse audiobooks.', 'books?author=Asimov&title=Foundation'],
        ['Anime', 'Search by title, AniDB ID or AniList ID.', 'anime?anilistid=21'],
        ['Details', 'Replace the sample ID with the guid from a search result to see release information.', 'details?id='.$sampleGuid.'&include=media'],
        ['Get NZB', 'Replace the sample ID with a release guid. Each successful download uses one grab.', 'getnzb?id='.$sampleGuid],
        ['Upload NZB', 'Accounts with posting permission can submit an NZB and an optional NFO for import.', 'POST nzbadd'],
    ];
@endphp

<div class="surface-panel mb-6 min-w-0 rounded-xl p-4 text-sm leading-6 text-gray-700 shadow-sm sm:p-6 dark:text-gray-300">
    <p class="mb-5">Choose <strong>NNTmux API v2</strong> in an app that supports it, then enter the API URL and token below.
        If your app asks for a Newznab indexer, follow the <a class="text-link underline" href="{{ route('apihelp') }}">Newznab API help</a> instead.</p>

    @auth
        <section class="surface-panel-alt mb-6 rounded-lg border p-4 sm:p-6">
            <h2 class="mb-4 text-lg font-semibold text-gray-900 dark:text-gray-100">
                <i aria-hidden="true" class="fa-solid fa-key mr-2"></i>Your API Credentials
            </h2>
            @foreach (['api-v2-url' => ['API URL', url('/api/v2')], 'apikeyInput' => ['API token', 'api_token='.auth()->user()->api_token]] as $id => [$label, $value])
                <label for="{{ $id }}" class="mt-3 block font-medium">{{ $label }}</label>
                <div class="mt-1 flex rounded-md shadow-sm" x-data="copyToClipboard">
                    <input type="text" id="{{ $id }}" value="{{ $value }}" readonly autocomplete="off"
                           class="min-w-0 flex-1 rounded-l-md border-gray-300 font-mono text-sm dark:border-gray-600 dark:bg-gray-900">
                    <button type="button" @click="copy('{{ $id }}')" aria-label="Copy {{ $label }}{{ $id === 'apikeyInput' ? ' parameter' : '' }}" title="Copy to clipboard"
                            class="rounded-r-md border border-l-0 border-gray-300 bg-white px-4 py-2 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:hover:bg-gray-700">
                        <i aria-hidden="true" class="fa" :class="copied ? 'fa-check text-success-600' : 'fa-copy'"></i>
                    </button>
                </div>
            @endforeach
            <div class="mt-3" x-data="copyToClipboard">
                <input type="hidden" id="api-v2-token" value="{{ auth()->user()->api_token }}">
                If your app asks for the token alone, omit <code>api_token=</code>.
                <button type="button" class="text-link font-semibold" @click="copy('api-v2-token')" x-text="copied ? 'Copied' : 'Copy token only'">Copy token only</button>
            </div>
            <p class="mt-2">Keep your token private. Example links include it and may appear in your browser history.</p>
        </section>
    @endauth

    <h2 class="mb-2 text-lg font-semibold text-gray-900 dark:text-gray-100">
        <i aria-hidden="true" class="fa-solid fa-plug mr-2"></i>Available Functions
    </h2>
    <p class="mb-4">Select a search example to open the JSON response. Each search uses one API request. Capabilities are public.</p>
    <table class="block w-full md:table md:table-fixed">
        <thead class="hidden bg-gray-50 text-left text-xs uppercase tracking-wide text-gray-600 md:table-header-group dark:bg-gray-700 dark:text-gray-200">
            <tr>
                <th scope="col" class="w-1/6 px-4 py-3">Function</th>
                <th scope="col" class="w-5/12 px-4 py-3">Description</th>
                <th scope="col" class="w-5/12 px-4 py-3">Example</th>
            </tr>
        </thead>
        <tbody class="block divide-y divide-gray-200 md:table-row-group dark:divide-gray-700">
            @foreach ($functions as [$name, $description, $example])
                <tr class="block py-3 align-top hover:bg-gray-50 md:table-row dark:hover:bg-gray-700/40">
                    <th scope="row" class="block text-left font-semibold text-gray-900 md:table-cell md:p-4 dark:text-gray-100">{{ $name }}</th>
                    <td class="block py-1 md:table-cell md:p-4">{{ $description }}</td>
                    <td class="block md:table-cell md:p-4">
                        @if ($example === 'POST nzbadd')
                            <code class="wrap-anywhere text-xs">{{ $example }}</code>
                        @else
                            @include('api.example')
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <section class="mt-6">
        <h2 class="mb-3 text-lg font-semibold text-gray-900 dark:text-gray-100">
            <i aria-hidden="true" class="fa-solid fa-sliders mr-2"></i>Filter and sort results
        </h2>
        <dl class="grid gap-x-6 gap-y-2 sm:grid-cols-[auto_1fr]">
            <dt class="font-semibold">Category and group</dt>
            <dd>Use <code>cat=2000,5000</code> for movies and TV. Search, music and books also accept a Usenet group name in <code>group</code>.</dd>
            <dt class="font-semibold">Age</dt>
            <dd><code>minage=1&amp;maxage=30</code> finds posts between one and 30 days old.</dd>
            <dt class="font-semibold">Size</dt>
            <dd><code>minsize=1048576&amp;maxsize=1073741824</code> selects releases from 1 MiB to 1 GiB. Sizes use bytes.</dd>
            <dt class="font-semibold">Order</dt>
            <dd>Newest posts appear first. Try <code>sort=size_desc</code> for largest first or <code>sort=name_asc</code> for alphabetical order.</dd>
            <dt class="font-semibold">Pages</dt>
            <dd>The default is {{ $parameters->defaultLimit() }} results per page, up to {{ $parameters->maxLimit() }}. Use <code>limit=25&amp;offset=25</code> for the second page of 25.</dd>
            <dt class="font-semibold">Extra information</dt>
            <dd>Use <code class="wrap-anywhere">include=media,artwork,availability</code> for titles, cover images and information about previews, NFOs and passwords.</dd>
        </dl>
        <h3 class="mb-2 mt-4 font-semibold">Sort request examples</h3>
        <div class="flex flex-col items-start gap-2">
            @foreach (['posted_desc', 'name_asc', 'size_desc'] as $sort)
                @include('api.example', ['example' => 'search?query=ubuntu&sort='.$sort])
            @endforeach
        </div>
    </section>

    <section class="mt-6">
        <h2 class="mb-2 text-lg font-semibold text-gray-900 dark:text-gray-100">
            <i aria-hidden="true" class="fa-solid fa-circle-question mr-2"></i>Results and limits
        </h2>
        <p>Searches and release details use JSON. Downloads return an NZB file. If a search returns no matches, try fewer filters or a shorter title.</p>
        <p class="mt-2">Search results show your remaining requests and downloads under <code>usage</code>. Allowances cover the last 24 hours.
            If you see <strong>429</strong>, pause requests and check your remaining allowance. For <strong>401</strong>, copy your token again and check that your email is verified.
            For <strong>403</strong>, check your account permissions.</p>
    </section>
</div>
@endsection
