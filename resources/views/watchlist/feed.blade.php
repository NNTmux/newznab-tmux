@php($feedUrl = route('rss.watchlist', ['dl' => 1, 'api_token' => auth()->user()?->api_token]))
<div class="flex flex-wrap items-center gap-2" x-data="copyToClipboard">
    <a href="{{ $feedUrl }}" class="inline-flex min-h-9 items-center gap-2 text-sm font-semibold text-link hover:underline" target="_blank" rel="noopener noreferrer">
        <i aria-hidden="true" class="fas fa-rss"></i>Watchlist RSS
    </a>
    <input type="text" id="watchlistFeedUrl" aria-label="Personal Watchlist RSS URL" value="{{ $feedUrl }}" readonly
           class="max-sm:sr-only min-w-0 flex-1 rounded-lg border-line bg-transparent font-mono text-xs text-fg sm:w-52" />
    <button type="button" class="inline-flex min-h-9 items-center gap-1.5 rounded-lg border border-line px-3 text-sm text-fg hover:bg-surface-hover"
            @click="copy('watchlistFeedUrl')" aria-label="Copy Watchlist RSS URL">
        <i aria-hidden="true" class="fa-solid" :class="copied ? 'fa-check' : 'fa-copy'"></i>
        <span x-text="copied ? 'Copied' : 'Copy'">Copy</span>
    </button>
</div>
