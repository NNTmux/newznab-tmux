@if ($example === 'capabilities' || auth()->check())
    @php
        $url = url('/api/v2/'.$example);
        if ($example !== 'capabilities') {
            $url .= '&api_token='.rawurlencode(auth()->user()->api_token);
        }
    @endphp
    <a href="{{ $url }}" rel="nofollow noreferrer" class="text-link inline-flex max-w-full items-center gap-2 rounded-md border border-primary-300 px-3 py-1.5 text-xs hover:bg-primary-50 dark:border-primary-600 dark:hover:bg-gray-700">
        <i aria-hidden="true" class="fa-solid fa-external-link-alt"></i>
        <code class="wrap-anywhere">{{ $example }}</code>
    </a>
@else
    <code class="wrap-anywhere text-xs">{{ $example }}</code>
@endif
