@component('mail::message')
# Your API token has changed

An administrator at {{ $site }} regenerated your API token. Your previous token has stopped working.

Sign in and copy your new token from your profile. Update any API clients, RSS feeds and NZB download links that use it.

@component('mail::button', ['url' => $url])
View my profile
@endcomponent

Keep your token private. If you have questions, contact the {{ $site }} team.
@endcomponent
