{{--
    Preview modal of the admin content list, driven by the `contentToggle` component.

    The frame is filled from module code (Alpine's CSP build refuses directives on an <iframe>,
    so the x-show sits on its wrapper). `sandbox="allow-same-origin"` lets the site stylesheet
    and icon fonts load; never add `allow-scripts`, or previewed markup would run inside the
    admin session.
--}}
<x-modal open="previewOpen" close="closePreview()" labelledby="content-preview-title" size="2xl" panel-class="p-0">
    <div class="flex items-center justify-between gap-3 border-b px-5 py-3">
        <h2 id="content-preview-title" class="min-w-0 truncate text-base font-semibold text-fg" x-text="previewTitle"></h2>
        <x-icon-button label="Close preview" icon="fas fa-times" @click="closePreview()" />
    </div>
    <div class="p-4">
        <p class="py-10 text-center text-sm text-fg-muted" x-show="previewLoading" role="status">Loading preview&hellip;</p>
        <p class="py-10 text-center text-sm font-medium text-danger-600 dark:text-danger-400" x-show="previewFailed" role="alert" x-text="previewError"></p>
        <div x-show="previewReady">
            <iframe data-preview-frame sandbox="allow-same-origin" title="Content preview"
                    class="h-[65vh] w-full rounded-lg border bg-canvas"></iframe>
        </div>
    </div>
</x-modal>
