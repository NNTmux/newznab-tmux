/**
 * Alpine.data('contentToggle') - the admin content list: drag-and-drop ordering and the
 * preview modal.
 * Alpine.data('contentEditor') - the admin content form: fields that follow the content
 * type, a live preview and an unsaved-changes warning.
 *
 * Both live in this file because they share fetchPreviewDocument(), and the Node harness in
 * tests/Fixtures/frontend-standards.mjs loads one file at a time without resolving imports.
 *
 * Each [data-content-group] holds one content type; rows are dragged by [data-drag-handle]
 * within their own group and the new order is posted to the root's data-reorder-url.
 * Enabling, disabling and trashing rows are plain forms in the Blade view.
 *
 * Previews are HTML documents rendered by the server (admin.content.preview routes) and
 * written into a sandboxed <iframe> from here: Alpine's CSP build refuses directives on an
 * iframe, and the frame must never be given `allow-scripts`.
 */
import Alpine from '@alpinejs/csp';

/**
 * Fetch a preview document. `url` is a saved row's preview URL; pass `body` (FormData)
 * to preview unsaved form values instead. The page's theme is sent along because the
 * sandboxed frame cannot run the theme script itself.
 */
async function fetchPreviewDocument(url, { body = null, signal } = {}) {
    const root = document.documentElement;
    const theme = {
        dark: root.classList.contains('dark') ? '1' : '0',
        scheme: root.dataset.colorScheme || '',
    };
    const options = {
        headers: {
            'Accept': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
            'X-Requested-With': 'XMLHttpRequest',
        },
        signal,
    };
    let target = url;

    if (body) {
        body.set('dark', theme.dark);
        body.set('scheme', theme.scheme);
        options.method = 'POST';
        options.body = body;
    } else {
        target += (url.includes('?') ? '&' : '?') + new URLSearchParams(theme).toString();
    }

    const response = await fetch(target, options);
    const data = await response.json().catch(() => ({}));

    if (!response.ok || typeof data.html !== 'string') {
        throw new Error(data.message || 'The preview could not be loaded.');
    }

    return data.html;
}

Alpine.data('contentToggle', () => ({
    dragSourceRow: null,
    dragSourceBody: null,
    dragSourceContentType: null,
    originalOrder: [],
    dropCompleted: false,
    isSavingOrder: false,
    reorderUrl: '',
    previewOpen: false,
    previewTitle: '',
    previewLoading: false,
    previewError: '',
    previewRequest: 0,

    get previewFailed() {
        return this.previewError !== '';
    },

    get previewReady() {
        return !this.previewLoading && this.previewError === '';
    },

    init() {
        // Read from the root now: inside event handlers $el can be the element that fired.
        this.reorderUrl = this.$root.dataset.reorderUrl || '';
        this.$nextTick(() => this.initializeDragAndDrop());
    },

    getContentGroups() {
        return Array.from(this.$root.querySelectorAll('[data-content-group]'));
    },

    initializeDragAndDrop() {
        this.getContentGroups().forEach(group => {
            const tableBody = group.querySelector('tbody');

            if (!tableBody || tableBody.dataset.dragInitialized === 'true') {
                return;
            }

            tableBody.dataset.dragInitialized = 'true';
            tableBody.addEventListener('dragstart', event => this.onDragStart(event));
            tableBody.addEventListener('dragover', event => this.onDragOver(event));
            tableBody.addEventListener('dragenter', event => {
                if (this.dragSourceRow && event.currentTarget === this.dragSourceBody) {
                    event.preventDefault();
                }
            });
            tableBody.addEventListener('drop', event => this.onDrop(event));
            tableBody.addEventListener('dragend', () => this.onDragEnd());
        });
    },

    onDragStart(event) {
        const handle = event.target.closest('[data-drag-handle]');
        const row = handle?.closest('tr[data-content-id]');

        if (!handle || !row || this.isSavingOrder) {
            event.preventDefault();
            return;
        }

        const tableBody = row.closest('tbody');

        this.dragSourceRow = row;
        this.dragSourceBody = tableBody;
        this.dragSourceContentType = row.dataset.contentType || null;
        this.originalOrder = this.getOrderedIds(tableBody);
        this.dropCompleted = false;

        row.classList.add('opacity-60', 'is-dragging');
        handle.classList.remove('cursor-grab');
        handle.classList.add('cursor-grabbing');

        if (event.dataTransfer) {
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', row.dataset.contentId || '');
        }
    },

    onDragOver(event) {
        const tableBody = event.currentTarget;

        if (!this.dragSourceRow || tableBody !== this.dragSourceBody) {
            return;
        }

        event.preventDefault();

        const nextRow = this.getRowAfterCursor(tableBody, event.clientY);

        if (nextRow === null) {
            tableBody.appendChild(this.dragSourceRow);

            return;
        }

        tableBody.insertBefore(this.dragSourceRow, nextRow);
    },

    onDrop(event) {
        const tableBody = event.currentTarget;

        if (!this.dragSourceRow || tableBody !== this.dragSourceBody || !this.dragSourceContentType) {
            return;
        }

        event.preventDefault();
        this.dropCompleted = true;
        this.persistOrder(tableBody, this.dragSourceContentType, [...this.originalOrder]);
    },

    onDragEnd() {
        if (this.dragSourceRow && this.dragSourceBody && !this.dropCompleted) {
            this.restoreOrder(this.dragSourceBody, this.originalOrder);
            this.originalOrder = [];
        }

        const handle = this.dragSourceRow?.querySelector('[data-drag-handle]');
        this.dragSourceRow?.classList.remove('opacity-60', 'is-dragging');
        handle?.classList.remove('cursor-grabbing');
        handle?.classList.add('cursor-grab');

        this.dragSourceRow = null;
        this.dragSourceBody = null;
        this.dragSourceContentType = null;
        this.dropCompleted = false;
    },

    getRowAfterCursor(tableBody, clientY) {
        const rows = Array.from(tableBody?.querySelectorAll('tr[data-content-id]:not(.is-dragging)') || []);

        return rows.reduce((closestRow, row) => {
            const box = row.getBoundingClientRect();
            const offset = clientY - box.top - (box.height / 2);

            if (offset < 0 && offset > closestRow.offset) {
                return { offset, element: row };
            }

            return closestRow;
        }, { offset: Number.NEGATIVE_INFINITY, element: null }).element;
    },

    getOrderedIds(tableBody) {
        return Array.from(tableBody?.querySelectorAll('tr[data-content-id]') || [])
            .map(row => row.dataset.contentId)
            .filter(Boolean);
    },

    restoreOrder(tableBody, orderedIds) {
        if (!tableBody || orderedIds.length === 0) {
            return;
        }

        const rowsById = new Map(
            Array.from(tableBody.querySelectorAll('tr[data-content-id]')).map(row => [row.dataset.contentId, row])
        );

        orderedIds.forEach(contentId => {
            const row = rowsById.get(contentId);

            if (row) {
                tableBody.appendChild(row);
            }
        });
    },

    persistOrder(tableBody, contentType, previousOrder) {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
        const orderedIds = this.getOrderedIds(tableBody).map(Number);
        const submittedOrder = orderedIds.map(String);

        if (!csrf || !this.reorderUrl || orderedIds.length === 0) {
            this.restoreOrder(tableBody, previousOrder);
            showToast('Error: Missing required data', 'error');
            return;
        }

        this.isSavingOrder = true;

        fetch(this.reorderUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ contenttype: Number(contentType), ordered_ids: orderedIds })
        })
        .then(async response => {
            const data = await response.json().catch(() => ({}));

            if (!response.ok || !data.success) {
                throw new Error(data.message || 'Failed to reorder content');
            }

            this.originalOrder = submittedOrder;
            showToast(data.message || 'Content order updated successfully', 'success');
        })
        .catch(error => {
            this.restoreOrder(tableBody, previousOrder);
            showToast(error.message || 'An error occurred while updating content order', 'error');
        })
        .finally(() => {
            this.isSavingOrder = false;
        });
    },

    /**
     * Open the preview modal for the row whose eye button was clicked. The button carries
     * the row's preview URL and title as data attributes.
     */
    openPreview(button) {
        const url = button?.dataset?.previewUrl;

        if (!url) {
            return;
        }

        const frame = this.$root.querySelector('[data-preview-frame]');
        const request = ++this.previewRequest;

        this.previewTitle = button.dataset.previewTitle || 'Preview';
        this.previewError = '';
        this.previewLoading = true;
        this.previewOpen = true;

        if (frame) {
            frame.srcdoc = '';
        }

        fetchPreviewDocument(url)
            .then(html => {
                // A slower answer for a row opened earlier must not replace the current one.
                if (request === this.previewRequest && frame) {
                    frame.srcdoc = html;
                }
            })
            .catch(error => {
                if (request === this.previewRequest) {
                    this.previewError = error.message || 'The preview could not be loaded.';
                }
            })
            .finally(() => {
                if (request === this.previewRequest) {
                    this.previewLoading = false;
                }
            });
    },

    closePreview() {
        this.previewOpen = false;
    },
}));

/**
 * The content create/edit form. Root element: the <form>, with
 *   data-preview-url   endpoint that renders unsaved form values
 *   data-content-type  the content type selected when the page loaded
 *   data-useful-type / data-homepage-type  the two Content::TYPE_* values
 *   data-dirty         present after a failed save: the form already differs from the row
 *
 * Fields that mean nothing for the chosen type are only hidden (x-show); their values are
 * still submitted, so switching the type and back loses nothing.
 */
Alpine.data('contentEditor', () => ({
    contentType: '',
    usefulType: '',
    homepageType: '',
    previewUrl: '',
    previewLoading: false,
    previewError: '',
    dirty: false,

    // Plain bookkeeping, deliberately not rendered.
    form: null,
    baseline: '',
    baselineFromEditor: false,
    forcedDirty: false,
    submitting: false,
    previewTimer: null,
    previewAbort: null,
    listeners: [],

    get isUsefulLink() {
        return this.contentType === this.usefulType;
    },

    get isHomepage() {
        return this.contentType === this.homepageType;
    },

    get previewFailed() {
        return this.previewError !== '';
    },

    init() {
        // Read from the root now: inside event handlers $el can be the element that fired.
        this.form = this.$root;
        this.contentType = this.form.dataset.contentType || '';
        this.usefulType = this.form.dataset.usefulType || '';
        this.homepageType = this.form.dataset.homepageType || '';
        this.previewUrl = this.form.dataset.previewUrl || '';
        this.forcedDirty = this.form.dataset.dirty !== undefined;
        this.baseline = this.snapshot();
        this.dirty = this.forcedDirty;

        const onChange = () => this.onFormChanged();
        const onEditorReady = () => this.onEditorReady();
        const onSubmit = () => { this.submitting = true; };
        const onBeforeUnload = event => this.onBeforeUnload(event);

        // `editor-sync` is how TinyMCE reports a change (see syncEditorToTextarea); `input`
        // and `change` cover every other field, and the body too when TinyMCE fails to load.
        this.listen(this.form, 'input', onChange);
        this.listen(this.form, 'change', onChange);
        this.listen(this.form, 'editor-sync', onChange);
        this.listen(this.form, 'editor-ready', onEditorReady);
        this.listen(this.form, 'submit', onSubmit);
        this.listen(window, 'beforeunload', onBeforeUnload);

        this.refreshPreview();
    },

    destroy() {
        this.listeners.forEach(([target, type, handler]) => target.removeEventListener(type, handler));
        this.listeners = [];
        clearTimeout(this.previewTimer);
        this.previewAbort?.abort();
    },

    listen(target, type, handler) {
        target.addEventListener(type, handler);
        this.listeners.push([target, type, handler]);
    },

    /**
     * The form's values as one comparable string. The CSRF token and the method override
     * are not content, so they are left out.
     */
    snapshot() {
        const values = new FormData(this.form);
        values.delete('_token');
        values.delete('_method');

        return JSON.stringify(Array.from(values.entries()));
    },

    /**
     * TinyMCE rewrites the body into its own normalised HTML when it loads. That is not an
     * edit, so the first time it reports ready the comparison baseline is taken again.
     * Later reports (the editor is rebuilt when the theme changes) must not reset it.
     */
    onEditorReady() {
        if (!this.baselineFromEditor) {
            this.baselineFromEditor = true;
            this.baseline = this.snapshot();
            this.dirty = this.forcedDirty;
        }

        this.refreshPreview();
    },

    onFormChanged() {
        this.dirty = this.forcedDirty || this.snapshot() !== this.baseline;
        clearTimeout(this.previewTimer);
        this.previewTimer = setTimeout(() => this.refreshPreview(), 400);
    },

    onBeforeUnload(event) {
        if (this.submitting || !(this.forcedDirty || this.snapshot() !== this.baseline)) {
            return;
        }

        // Both are needed: preventDefault() for current browsers, returnValue for older ones.
        event.preventDefault();
        event.returnValue = '';
    },

    /**
     * Render the form's current values in the preview frame. A newer request cancels the one
     * in flight, so answers cannot arrive out of order.
     */
    refreshPreview() {
        const frame = this.form.querySelector('[data-preview-frame]');

        if (!frame || !this.previewUrl) {
            return;
        }

        const body = new FormData(this.form);
        // The edit form carries _method=PUT; sent along, it would turn this POST into a PUT.
        body.delete('_method');

        this.previewAbort?.abort();
        const abort = new AbortController();
        this.previewAbort = abort;
        this.previewLoading = true;

        fetchPreviewDocument(this.previewUrl, { body, signal: abort.signal })
            .then(html => {
                // Same-origin sandbox: the frame's scroll position can be carried over.
                const scrollTop = frame.contentWindow?.scrollY || 0;
                frame.addEventListener('load', () => frame.contentWindow?.scrollTo(0, scrollTop), { once: true });
                frame.srcdoc = html;
                this.previewError = '';
            })
            .catch(error => {
                if (error?.name !== 'AbortError') {
                    this.previewError = error?.message || 'The preview could not be loaded.';
                }
            })
            .finally(() => {
                if (this.previewAbort === abort) {
                    this.previewLoading = false;
                }
            });
    },
}));
