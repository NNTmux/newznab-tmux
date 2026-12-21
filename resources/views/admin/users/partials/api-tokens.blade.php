<div class="my-3" x-cloak x-show="tokenMessage" x-ref="tokenResult" role="status">
    <p class="rounded-control border border-line bg-surface-sunken px-4 py-3" x-text="tokenMessage"></p>
</div>
@if(isset($userlist))
    <section class="user-panel mb-4" x-cloak x-show="tokenProgress" x-ref="tokenStatus"
             data-status="{{ route('admin.user-tokens.status') }}" data-run="{{ json_encode($tokenRun) }}" aria-label="Site-wide token regeneration">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <strong>Site-wide API token regeneration</strong>
            <span class="text-xs text-fg-muted" x-text="tokenStarted"></span>
        </div>
        <progress class="my-2 h-2 w-full overflow-hidden rounded-full bg-line accent-primary-600 [&::-webkit-progress-bar]:bg-line [&::-webkit-progress-value]:bg-accent [&::-moz-progress-bar]:bg-accent" aria-label="Accounts processed" :value="tokenDone" :max="tokenTotal"></progress>
        <p role="status" x-text="tokenProgress"></p>
        <p class="mt-1 text-fg-muted" x-show="tokenRunActive">You can close this page. Processing continues in the background.</p>
        <p class="mt-1 text-warning-700 dark:text-warning-300" x-show="tokenPollError">Unable to refresh progress. Retrying…</p>
    </section>
@endif

<dialog x-ref="tokenDialog" aria-labelledby="token-title" aria-describedby="token-warning"
        class="m-auto w-[calc(100%-2rem)] max-w-lg rounded-2xl border border-line bg-surface p-5 text-fg shadow-xl backdrop:bg-black/60">
    <form method="post" x-ref="tokenForm" @submit.prevent="submitTokens"
          action="{{ route('admin.user-list.bulk') }}" data-all="{{ route('admin.user-tokens.all') }}" class="space-y-4">
        @csrf
        <h2 class="text-lg font-semibold" id="token-title" x-text="tokenTitle"></h2>
        <p id="token-warning">Old tokens stop working as soon as they are replaced. Users will need to update API clients, RSS feeds and NZB download links.</p>
        <div x-show="tokenAll" class="space-y-3">
            <p class="font-medium text-danger-700 dark:text-danger-300">This includes every eligible account across all pages. Filters and selections are ignored.</p>
            <p>Admins, your own account, deleted accounts and the internal sharing account are excluded. Disabled and unverified users are included.</p>
            <label class="block">Type <strong>REGENERATE ALL</strong> to confirm
                <input name="confirmation" type="text" autocomplete="off" spellcheck="false" x-model="tokenPhrase" x-bind:disabled="!tokenAll" x-bind:required="tokenAll" pattern="REGENERATE ALL">
            </label>
        </div>
        <label class="flex items-center gap-2"><input type="checkbox" name="notify_users" value="1"> Email affected users</label>
        <p class="text-sm text-fg-muted">The email links to the user’s profile and never includes a token.</p>
        <p role="alert" x-show="tokenError" x-text="tokenError" class="text-danger-700 dark:text-danger-300"></p>
        <div class="flex flex-wrap justify-end gap-2">
            <x-admin.button tone="gray" @click="cancelTokens" x-bind:disabled="tokenBusy">Cancel</x-admin.button>
            <x-admin.button type="submit" tone="danger" x-bind:disabled="tokenSubmitDisabled"><span x-text="tokenConfirm"></span></x-admin.button>
        </div>
    </form>
</dialog>
