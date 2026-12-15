<dialog x-data="releaseViewer" x-modal="open" x-cloak
        @click.document="handleTrigger" @cancel.prevent="close()" @click.self="close()"
        class="app-modal release-viewer fixed inset-0" aria-labelledby="release-viewer-title"
        aria-describedby="release-viewer-name" data-base-url="{{ url('/') }}">
    <section class="viewer-panel" :class="{ 'viewer-expanded': expanded }">
        <header class="viewer-header">
            <div class="min-w-0 flex-1">
                <h2 class="text-lg font-bold" id="release-viewer-title" x-text="title"></h2>
                <p class="truncate text-sm text-fg-muted" id="release-viewer-name" x-text="releaseName" :title="releaseName"></p>
            </div>
            <button type="button" @click="expanded = !expanded" :aria-label="expanded ? 'Restore size' : 'Expand viewer'"
                    :title="expanded ? 'Restore size' : 'Expand viewer'">
                <i class="fas" :class="expanded ? 'fa-compress' : 'fa-expand'" aria-hidden="true"></i>
            </button>
            <button type="button" @click="close()" aria-label="Close viewer" title="Close (Esc)" autofocus>
                <i class="fas fa-xmark text-lg" aria-hidden="true"></i>
            </button>
        </header>
        <div class="viewer-tools flex-wrap" role="group" aria-label="Available release tools" x-show="multiple">
            @foreach(['preview' => ['fa-image', 'Preview'], 'sample' => ['fa-images', 'Sample'], 'nfo' => ['fa-file-lines', 'NFO'], 'media' => ['fa-circle-info', 'Media Info'], 'rar' => ['fa-file-zipper', 'RAR']] as $tool => [$icon, $label])
                <button type="button" class="release-inspection-actions__{{ $tool }}" x-show="sources.{{ $tool }}"
                        :aria-pressed="active === '{{ $tool }}'" @click="select('{{ $tool }}')">
                    <i class="fas {{ $icon }}" aria-hidden="true"></i>{{ $label }}
                </button>
            @endforeach
        </div>

        <div class="viewer-body" x-ref="body" tabindex="0" role="region" :aria-label="title" :aria-busy="loading">
            <div x-show="loading" class="viewer-message" role="status">
                <i class="fas fa-spinner motion-safe:animate-spin text-link" aria-hidden="true"></i> Loading…
            </div>
            <div x-show="error" class="viewer-message" role="alert">
                <i class="fas fa-circle-exclamation text-amber-500" aria-hidden="true"></i>
                <p x-text="error"></p>
                <button type="button" @click="load()"><i class="fas fa-rotate-right" aria-hidden="true"></i> Try again</button>
            </div>
            <div x-show="ready && isImage" x-ref="image" class="viewer-image" :data-zoom="zoom"></div>
            <pre x-show="ready && active === 'nfo'" x-text="nfo" class="viewer-nfo" :class="{ 'viewer-wrap': wrap }"></pre>
            @if(!empty($rarFiles))
                <div x-show="ready && active === 'rar'" class="p-4">
                    <table class="w-full text-left text-sm" aria-label="RAR contents">
                        <thead class="text-fg-muted">
                            <tr>
                                <th scope="col" class="pb-2">File name</th>
                                <th scope="col" class="pb-2 text-right">Size</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($rarFiles as $file)
                                <tr class="border-t border-line">
                                    <td class="py-2 pr-3 wrap-anywhere font-mono">{{ $file->name }}</td>
                                    <td class="py-2 text-right whitespace-nowrap tabular-nums">{{ formatBytes((int) $file->size) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    <p class="mt-3 text-xs text-fg-muted">Only files identified during archive inspection are listed.</p>
                </div>
            @endif
            <div x-show="ready && active === 'media'" class="viewer-media">
                <template x-for="section in sections" :key="section.title">
                    <section :class="{ 'viewer-audio': section.audio }">
                        <h3><i class="fas" :class="section.icon" aria-hidden="true"></i><span x-text="section.title"></span></h3>
                        <dl>
                            <template x-for="field in section.fields" :key="field.label">
                                <div>
                                    <dt x-text="field.label"></dt>
                                    <dd x-text="field.value"></dd>
                                </div>
                            </template>
                        </dl>
                    </section>
                </template>
                <section x-show="subtitles.length">
                    <h3><i class="fas fa-closed-captioning text-purple-500" aria-hidden="true"></i> Subtitles</h3>
                    <ul class="flex flex-wrap gap-2">
                        <template x-for="language in subtitles" :key="language">
                            <li class="rounded-md bg-surface px-2 py-1 text-sm" x-text="language"></li>
                        </template>
                    </ul>
                </section>
            </div>
        </div>

        <div class="viewer-footer" x-show="ready && summary">
            <span class="mr-auto text-xs tabular-nums text-fg-muted" x-text="summary"></span>
            <div x-show="isImage" class="flex items-center gap-1">
                <button type="button" @click="zoomOut()" :disabled="zoom === 1" aria-label="Zoom out"><i class="fas fa-minus" aria-hidden="true"></i></button>
                <button type="button" @click="resetZoom()" title="Fit image" aria-label="Fit image" x-text="zoom === 1 ? 'Fit' : zoom * 100 + '%'"></button>
                <button type="button" @click="zoomIn()" :disabled="zoom === 4" aria-label="Zoom in"><i class="fas fa-plus" aria-hidden="true"></i></button>
                <a :href="imageUrl" target="_blank" rel="noopener noreferrer" title="Open image in new tab" aria-label="Open image in new tab">
                    <i class="fas fa-arrow-up-right-from-square" aria-hidden="true"></i>
                </a>
            </div>
            <button type="button" x-show="active === 'nfo'" @click="wrap = !wrap" :aria-pressed="wrap">
                <i class="fas fa-align-left" aria-hidden="true"></i> Wrap
            </button>
        </div>
    </section>
</dialog>
