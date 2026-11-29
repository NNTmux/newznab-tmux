{{-- One Useful Link as the sidebar prints it. Shared by the sidebar and the admin preview. --}}
<div class="px-2 py-2">
    @if($link->url)
        <a href="{{ $link->resolved_url }}"
           class="block text-white/75 transition hover:text-white"
           @if($link->is_external_url) target="_blank" rel="noopener noreferrer" @endif>
            <div class="mb-1 font-medium">{{ $link->title }}</div>
            @if($link->body)
                <div class="useful-link-content text-sm text-white/65">
                    {!! $link->renderedBody() !!}
                </div>
            @endif
        </a>
    @else
        <div class="text-white/75">
            <div class="mb-1 font-medium">{{ $link->title }}</div>
            @if($link->body)
                <div class="useful-link-content text-sm text-white/65">
                    {!! $link->renderedBody() !!}
                </div>
            @endif
        </div>
    @endif
</div>
