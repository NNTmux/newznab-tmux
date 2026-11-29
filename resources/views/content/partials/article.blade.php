{{-- One content block as the site prints it. Shared by the front page, single content pages and the admin preview. --}}
<article class="surface-panel rounded-lg shadow-sm p-6 border transition-shadow duration-200 hover:shadow-md">
    <div class="surface-prose">
        @if(filled($item->title))
            <h2 class="mb-4 text-3xl font-bold">{{ $item->title }}</h2>
        @endif

        @if(filled($item->body))
            <div class="leading-relaxed">
                {!! $item->renderedBody() !!}
            </div>
        @endif

        @if(filled($item->metaDescriptionText()))
            <p class="mt-4 text-gray-600 dark:text-gray-400 italic">{{ $item->metaDescriptionText() }}</p>
        @endif
    </div>
</article>
