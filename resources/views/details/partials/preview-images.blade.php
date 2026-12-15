{{-- Only offer previews with an available image. --}}
@php
    $galleryImages = array_filter([
        'Preview' => (int) ($release->haspreview ?? 0) === 1 ? getImageAssetUrl('preview', $release->guid.'_thumb') : null,
        'Sample' => (int) ($release->jpgstatus ?? 0) === 1 ? getImageAssetUrl('sample', $release->guid.'_thumb') : null,
    ]);
@endphp

@if($galleryImages !== [])
    <section class="detail-gallery mt-4" aria-label="Preview and sample images">
        <div class="flex gap-3">
            @foreach($galleryImages as $label => $imageUrl)
                <figure class="m-0 min-w-0 max-w-56 flex-1">
                    <button type="button"
                            class="block w-full overflow-hidden rounded-lg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
                            data-image-url="{{ $imageUrl }}"
                            data-viewer-tool="{{ strtolower($label) }}" aria-haspopup="dialog"
                            aria-label="Open {{ strtolower($label) }} image">
                        <img width="224" height="126" src="{{ $imageUrl }}"
                             alt="{{ $label }}"
                             class="detail-gallery-image aspect-video w-full object-cover transition hover:opacity-90"
                             loading="lazy"
                             decoding="async">
                    </button>
                    <figcaption class="mt-1 text-xs text-gray-600 dark:text-gray-400">{{ $label }}</figcaption>
                </figure>
            @endforeach
        </div>
    </section>
@endif
