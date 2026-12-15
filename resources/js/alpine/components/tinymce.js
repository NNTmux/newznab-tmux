import Alpine from '@alpinejs/csp';

/**
 * TinyMCE `setup` callback: keeps the <textarea> in step with the editor and tells the page
 * about it through two bubbling events on the textarea, so a form can react without knowing
 * TinyMCE. `editor-ready` fires once the editor has loaded its content (the textarea then
 * holds the editor's own normalised HTML); `editor-sync` fires after each change.
 */
function syncEditorToTextarea(editor) {
    const announce = name => {
        const textarea = editor.getElement();
        if (textarea) textarea.dispatchEvent(new CustomEvent(name, { bubbles: true }));
    };

    editor.on('init', function() { editor.save(); announce('editor-ready'); });
    editor.on('change blur keyup submit', function() { editor.save(); announce('editor-sync'); });
}

// One CDN load per page, even when settings contain several rich-text fields.
let loading = false;
Alpine.data('tinyMceEditor', () => ({
    init() {
        if (!document.getElementById('body') && !document.querySelector('.tinymce-editor')) return;
        if (loading) return;
        loading = true;
        this._loadAndInit();
    },

    _loadAndInit() {
        if (typeof tinymce !== 'undefined') { this._doInit(); return; }
        const body = document.getElementById('body');
        const editors = document.querySelectorAll('.tinymce-editor');
        let apiKey = 'no-api-key';
        const meta = document.querySelector('meta[name="tinymce-api-key"]');
        if (meta) { apiKey = meta.content; }
        else if (window.NNTmuxConfig?.tinymceApiKey) apiKey = window.NNTmuxConfig.tinymceApiKey;
        else if (body?.dataset.tinymceApiKey) apiKey = body.dataset.tinymceApiKey;
        else { for (let e of editors) { if (e.dataset.tinymceApiKey) { apiKey = e.dataset.tinymceApiKey; break; } } }

        if (document.querySelector('[data-forum-editor]') && (!apiKey || apiKey === 'no-api-key')) return;
        const script = document.createElement('script');
        script.src = 'https://cdn.tiny.cloud/1/' + apiKey + '/tinymce/8/tinymce.min.js';
        script.referrerPolicy = 'origin';
        // Add CSP nonce for Content Security Policy compliance
        const nonceMeta = document.querySelector('meta[name="csp-nonce"]');
        if (nonceMeta) {
            script.nonce = nonceMeta.content;
        }
        script.onload = () => this._doInit();
        script.onerror = () => {
            document.querySelectorAll('#body, .tinymce-editor').forEach(ta => {
                if (ta.parentElement) {
                    const err = document.createElement('div');
                    err.className = 'mt-2 p-3 bg-danger-50 dark:bg-danger-900 border border-danger-200 dark:border-danger-700 text-danger-800 dark:text-danger-200 rounded';
                    err.innerHTML = '<i aria-hidden="true" class="fas fa-exclamation-triangle mr-2"></i>TinyMCE editor failed to load.';
                    ta.parentElement.insertBefore(err, ta.nextSibling);
                }
            });
        };
        document.head.appendChild(script);
    },

    _doInit() {
        const dark = document.documentElement.classList.contains('dark');
        const field = document.querySelector('[data-forum-editor]');
        const original = field?.value;
        if (field?.dataset.format === 'plain') {
            // Never let the editor parse a legacy plain-text post as markup.
            const text = document.createElement('div');
            text.textContent = original;
            field.value = text.innerHTML.replace(/\r?\n/g, '<br>');
        }
        const options = field ? {
            target: field, height: 320, menubar: false,
            plugins: ['lists', 'link'],
            toolbar: 'undo redo | bold italic underline | bullist numlist | blockquote preformatted | link removeformat',
            valid_elements: 'p,br,strong/b,em/i,u,ul,ol,li,blockquote,code,pre,a[href|title]',
            formats: { underline: { inline: 'u', exact: true } },
            convert_urls: false,
            paste_data_images: false,
            setup(editor) {
                editor.ui.registry.addButton('preformatted', {
                    text: 'Code',
                    onAction: () => editor.execCommand('FormatBlock', false, 'pre'),
                });
                editor.on('init', () => {
                    field.form.elements.namedItem('format').value = 'html';
                    field.dataset.format = 'html';
                });
                syncEditorToTextarea(editor);
            },
        } : {
            selector: '#body, .tinymce-editor', height: 500, menubar: true,
            plugins: ['advlist','autolink','lists','link','image','charmap','preview','anchor','searchreplace','visualblocks','code','fullscreen','insertdatetime','media','table','help','wordcount','emoticons'],
            toolbar: 'undo redo | blocks fontfamily fontsize | bold italic underline strikethrough | forecolor backcolor | alignleft aligncenter alignright alignjustify | bullist numlist outdent indent | link image media table emoticons | removeformat code fullscreen | help',
            valid_elements: '*[*]', extended_valid_elements: '*[*]',
            setup: syncEditorToTextarea,
        };
        const mount = isDark => tinymce.init({
            ...options,
            skin: isDark ? 'oxide-dark' : 'oxide', content_css: isDark ? 'dark' : 'default',
            toolbar_mode: 'sliding', content_style: 'body { font-family: Helvetica, Arial, sans-serif; font-size: 14px; line-height: 1.6; }',
            branding: false, promotion: false, resize: true, statusbar: true,
        });
        mount(dark).catch(() => {
            if (field) {
                field.value = original;
                field.hidden = false;
            }
        });

        let previous = dark;
        new MutationObserver(() => {
            const current = document.documentElement.classList.contains('dark');
            if (previous === current || !tinymce.get().length) return;
            previous = current;
            tinymce.get().forEach(editor => editor.save());
            tinymce.remove();
            mount(current);
        }).observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
    }
}));
