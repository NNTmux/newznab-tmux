{{--
    Standalone preview document for one content row, shown inside a sandboxed <iframe>.

    It prints the same partials as the public site, with the site stylesheet and nothing else:
    no scripts, and no `app-shell` class (that class sets overflow: hidden, so the frame could
    not scroll). `$dark` and `$colorScheme` mirror the admin page, because the theme script
    cannot run here. <base target="_blank"> keeps a clicked link from navigating the frame.
--}}
@use('App\Models\Content')
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['dark' => $dark]) data-color-scheme="{{ $colorScheme }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <base target="_blank">
    <title>Content preview</title>
    @vite(['resources/css/app.css'])
</head>
<body class="bg-canvas p-4 font-sans text-fg antialiased">
    @if(blank($content->title) && blank($content->body))
        <p class="text-sm text-fg-muted">Nothing to preview yet. Add a title or some body text.</p>
    @elseif($content->contenttype === Content::TYPE_INDEX)
        @include('content.partials.article', ['item' => $content])
    @else
        <p class="mb-3 text-xs text-fg-muted">
            Shown in the sidebar under &ldquo;Useful Links&rdquo;.
            @if(filled($content->url))
                Links to <span class="font-mono">{{ $content->resolved_url }}</span>{{ $content->is_external_url ? ', opening in a new tab.' : '.' }}
            @else
                Text only, no link.
            @endif
        </p>
        <div class="layout-sidebar w-64 rounded-xl py-2 text-white">
            @include('partials.useful-link', ['link' => $content])
        </div>
    @endif
</body>
</html>
