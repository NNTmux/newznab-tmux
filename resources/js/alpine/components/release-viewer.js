import Alpine from '@alpinejs/csp';

const titles = { preview: 'Preview', sample: 'Sample', nfo: 'NFO file', media: 'Media information' };

function value(input, suffix = '') {
    const text = String(input ?? '').trim();
    if (!text || text === '0') return '';
    return suffix && !/[a-z]/i.test(text) ? text + ' ' + suffix : text;
}

function duration(milliseconds) {
    const seconds = Math.round(Number(milliseconds) / 1000);
    if (!Number.isFinite(seconds) || seconds <= 0) return '';
    const parts = [Math.floor(seconds / 60) % 60, seconds % 60];
    if (seconds >= 3600) parts.unshift(Math.floor(seconds / 3600));
    return parts.map(part => String(part).padStart(2, '0')).join(':');
}

function mediaSections(data) {
    const sections = [];
    function add(title, icon, entries, audio = false) {
        const fields = Object.entries(entries)
            .filter(([, text]) => text)
            .map(([label, text]) => ({ label, value: text }));
        if (fields.length) sections.push({ title, icon, fields, audio });
    }

    const video = data.video;
    if (video) {
        const width = value(video.videowidth);
        const height = value(video.videoheight);
        add('Video', 'fa-video text-link', {
            Resolution: width && height ? width + ' × ' + height : '',
            Codec: value(video.videocodec),
            Duration: duration(video.videoduration),
            Container: value(video.containerformat),
            Format: value(video.videoformat),
            'Frame rate': value(video.videoframerate, 'fps'),
            'Aspect ratio': value(video.videoaspect),
            'Bit rate': value(video.overallbitrate),
            Encoder: value(video.videolibrary),
        });
    }

    for (const [index, track] of (data.audio || []).entries()) {
        add('Audio ' + (index + 1), 'fa-volume-high text-success-500', {
            Language: value(track.audiolanguage),
            Format: value(track.audioformat),
            Channels: value(track.audiochannels),
            Codec: value(track.audiocodec),
            'Bit rate': value(track.audiobitrate),
            'Sample rate': value(track.audiosamplerate, 'Hz'),
        }, true);
    }
    return sections;
}

Alpine.data('releaseViewer', () => ({
    open: false,
    expanded: false,
    releaseName: '',
    sources: {},
    active: '',
    loading: false,
    error: '',
    summary: '',
    copyLabel: 'Copy',
    zoom: 1,
    wrap: false,
    nfo: '',
    sections: [],
    subtitles: [],
    request: null,

    get title() { return titles[this.active] || 'Release viewer'; },
    get multiple() { return Object.keys(this.sources).length > 1; },
    get isImage() { return this.active === 'preview' || this.active === 'sample'; },
    get imageUrl() { return this.isImage ? this.sources[this.active] : null; },
    get ready() { return this.open && !this.loading && !this.error; },

    handleTrigger(event) {
        const trigger = event.target.closest('[data-viewer-tool]');
        if (!trigger) return;
        const group = trigger.closest('[data-viewer-release]');
        if (!group) return;

        event.preventDefault();
        const sources = {};
        const base = this.$el.dataset.baseUrl;
        for (const button of group.querySelectorAll('[data-viewer-tool]')) {
            const { viewerTool: tool, guid, imageUrl, releaseId } = button.dataset;
            if (tool === 'nfo') sources.nfo = base + '/nfo/' + encodeURIComponent(guid) + '?modal=1';
            if (tool === 'media') sources.media = base + '/api/release/' + encodeURIComponent(releaseId) + '/mediainfo';
            if (tool === 'preview' || tool === 'sample') {
                sources[tool] = imageUrl || base + '/covers/' + tool + '/' + encodeURIComponent(guid) + '_thumb.webp';
            }
        }
        this.releaseName = group.dataset.viewerRelease;
        this.sources = sources;
        this.open = true;
        this.select(trigger.dataset.viewerTool);
    },

    select(tool) {
        if (this.active === tool || !this.sources[tool]) return;
        this.active = tool;
        this.load();
    },

    async load() {
        this.request?.abort();
        const controller = new AbortController();
        this.request = controller;
        const { signal } = controller;
        const url = this.sources[this.active];
        this.loading = true;
        this.error = '';
        this.summary = '';
        this.copyLabel = 'Copy';
        this.zoom = 1;
        this.wrap = false;
        this.$refs.body.scrollTo(0, 0);
        this.$refs.image.replaceChildren();

        try {
            if (this.isImage) {
                const image = new Image();
                image.alt = this.title + ' — ' + this.releaseName;
                image.src = url;
                signal.addEventListener('abort', () => image.removeAttribute('src'), { once: true });
                await image.decode();
                if (signal.aborted) return;
                this.$refs.image.replaceChildren(image);
                this.summary = image.naturalWidth + ' × ' + image.naturalHeight;
            } else if (this.active === 'nfo' && !this.nfo) {
                const response = await fetch(url, { signal });
                if (!response.ok || response.redirected) throw new Error();
                const html = await response.text();
                if (signal.aborted) return;
                const doc = new DOMParser().parseFromString(html, 'text/html');
                const text = doc.querySelector('pre.nfo-content')?.textContent;
                if (!text?.trim()) throw new Error();
                this.nfo = text;
            } else if (this.active === 'media' && !this.sections.length && !this.subtitles.length) {
                const response = await fetch(url, { signal });
                if (!response.ok) throw new Error();
                const data = await response.json();
                if (signal.aborted) return;
                this.sections = mediaSections(data);
                this.subtitles = [...new Set((data.subs || '').split(',').map(item => item.trim()).filter(Boolean))];
                if (!this.sections.length && !this.subtitles.length) throw new Error();
            }
            if (this.active === 'nfo') {
                const lines = this.nfo.trimEnd().split('\n').length;
                this.summary = lines.toLocaleString() + (lines === 1 ? ' line' : ' lines');
            }
        } catch {
            if (!signal.aborted) this.error = this.title + ' is unavailable.';
        } finally {
            if (!signal.aborted) this.loading = false;
        }
    },

    zoomIn() { this.setZoom(Math.min(4, this.zoom + 1)); },
    zoomOut() { this.setZoom(Math.max(1, this.zoom - 1)); },
    resetZoom() { this.setZoom(1); },

    setZoom(next) {
        const image = this.$refs.image.firstElementChild;
        if (!image) return;
        const body = this.$refs.body;
        const x = (body.scrollLeft + body.clientWidth / 2) / body.scrollWidth;
        const y = (body.scrollTop + body.clientHeight / 2) / body.scrollHeight;
        image.width = Math.round(image.clientWidth * next / this.zoom);
        this.zoom = next;
        this.$nextTick(() => {
            body.scrollLeft = x * body.scrollWidth - body.clientWidth / 2;
            body.scrollTop = y * body.scrollHeight - body.clientHeight / 2;
        });
    },

    async copy() {
        const { signal } = this.request;
        const text = this.active === 'nfo' ? this.nfo : this.$refs.body.innerText;
        try {
            await navigator.clipboard.writeText(text);
            if (!signal.aborted) this.copyLabel = 'Copied';
        } catch {
            if (!signal.aborted) this.copyLabel = 'Copy failed';
        }
        setTimeout(() => {
            if (!signal.aborted) this.copyLabel = 'Copy';
        }, 2000);
    },

    close() {
        this.request?.abort();
        this.open = false;
        this.expanded = false;
        this.active = '';
        this.sources = {};
        this.nfo = '';
        this.sections = [];
        this.subtitles = [];
        this.$refs.image.replaceChildren();
    },

    destroy() { this.request?.abort(); },
}));
