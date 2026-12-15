/**
 * Admin feature components: TinyMCE, user edit, verify modal, scroll sync, etc.
 */
import Alpine from '@alpinejs/csp';

function escapeHtml(text) {
    const map = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' };
    return String(text).replace(/[&<>"']/g, m => map[m]);
}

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

// TinyMCE editor (loads from CDN, remains imperative)
Alpine.data('tinyMceEditor', () => ({
    init() {
        if (!document.getElementById('body') && !document.querySelector('.tinymce-editor')) return;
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
        tinymce.init({
            selector: '#body, .tinymce-editor', height: 500, menubar: true,
            skin: dark ? 'oxide-dark' : 'oxide', content_css: dark ? 'dark' : 'default',
            plugins: ['advlist','autolink','lists','link','image','charmap','preview','anchor','searchreplace','visualblocks','code','fullscreen','insertdatetime','media','table','help','wordcount','emoticons'],
            toolbar: 'undo redo | blocks fontfamily fontsize | bold italic underline strikethrough | forecolor backcolor | alignleft aligncenter alignright alignjustify | bullist numlist outdent indent | link image media table emoticons | removeformat code fullscreen | help',
            toolbar_mode: 'sliding', content_style: 'body { font-family: Helvetica, Arial, sans-serif; font-size: 14px; line-height: 1.6; }',
            branding: false, promotion: false, resize: true, statusbar: true, valid_elements: '*[*]', extended_valid_elements: '*[*]',
            setup: syncEditorToTextarea
        });

        // Watch dark mode changes to reinit TinyMCE
        new MutationObserver(() => {
            if (!tinymce.editors.length) return;
            const contents = {};
            tinymce.editors.forEach(e => { contents[e.id] = e.getContent(); });
            tinymce.remove();
            const d = document.documentElement.classList.contains('dark');
            tinymce.init({
                selector: '#body, .tinymce-editor', height: 500, menubar: true,
                skin: d ? 'oxide-dark' : 'oxide', content_css: d ? 'dark' : 'default',
                plugins: ['advlist','autolink','lists','link','image','charmap','preview','anchor','searchreplace','visualblocks','code','fullscreen','insertdatetime','media','table','help','wordcount','emoticons'],
                toolbar: 'undo redo | blocks fontfamily fontsize | bold italic underline strikethrough | forecolor backcolor | alignleft aligncenter alignright alignjustify | bullist numlist outdent indent | link image media table emoticons | removeformat code fullscreen | help',
                toolbar_mode: 'sliding', branding: false, promotion: false, valid_elements: '*[*]', extended_valid_elements: '*[*]',
                setup: syncEditorToTextarea
            }).then(eds => { eds.forEach(e => { if (contents[e.id]) e.setContent(contents[e.id]); }); });
        }).observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
    }
}));

// Invitations select all
Alpine.data('adminInvitations', () => ({
    toggleAll() {
        const selectAll = this.$refs.selectAll;
        this.$root.querySelectorAll('.invitation-checkbox').forEach(cb => { cb.checked = selectAll.checked; });
        selectAll.indeterminate = false;
    },
    onCheckboxChange() {
        const all = this.$root.querySelectorAll('.invitation-checkbox');
        const checked = this.$root.querySelectorAll('.invitation-checkbox:checked');
        const selectAll = this.$refs.selectAll;
        selectAll.checked = all.length > 0 && checked.length === all.length;
        selectAll.indeterminate = checked.length > 0 && checked.length < all.length;
    }
}));

/**
 * Document-level delegation for admin and global UI handlers.
 * Replaces event-bridge.js; keeps delegation for elements that may not have x-data.
 */
(function() {
    // --- Click delegation ---
    document.addEventListener('click', function(e) {
        // Admin menu submenu toggle
        var menuToggle = e.target.closest('[data-toggle-submenu]');
        if (menuToggle) {
            var menuId = menuToggle.getAttribute('data-toggle-submenu');
            if (menuId) {
                var submenu = document.getElementById(menuId);
                var icon = document.getElementById(menuId + '-icon');
                if (submenu) submenu.classList.toggle('hidden');
                if (icon) icon.classList.toggle('rotate-180');
            }
            return;
        }

        // Admin groups data-action delegation
        var actionTarget = e.target.closest('[data-action]');
        if (actionTarget) {
            var action = actionTarget.dataset.action;
            var groupId = actionTarget.dataset.groupId;
            var status = actionTarget.dataset.status;
            switch (action) {
                case 'show-reset-modal': if (typeof showResetAllModal === 'function') showResetAllModal(); break;
                case 'hide-reset-modal': if (typeof hideResetAllModal === 'function') hideResetAllModal(); break;
                case 'show-purge-modal': if (typeof showPurgeAllModal === 'function') showPurgeAllModal(); break;
                case 'hide-purge-modal': if (typeof hidePurgeAllModal === 'function') hidePurgeAllModal(); break;
                case 'show-reset-selected-modal': if (typeof showResetSelectedModal === 'function') showResetSelectedModal(); break;
                case 'hide-reset-selected-modal': if (typeof hideResetSelectedModal === 'function') hideResetSelectedModal(); break;
                case 'select-all-groups': if (typeof toggleSelectAllGroups === 'function') toggleSelectAllGroups(actionTarget); break;
                case 'toggle-group-status': if (typeof ajax_group_status === 'function') ajax_group_status(groupId, status); break;
                case 'toggle-backfill': if (typeof ajax_backfill_status === 'function') ajax_backfill_status(groupId, status); break;
                case 'reset-group': if (typeof ajax_group_reset === 'function') ajax_group_reset(groupId); break;
                case 'delete-group': if (typeof confirmGroupDelete === 'function') confirmGroupDelete(groupId); break;
                case 'purge-group': if (typeof confirmGroupPurge === 'function') confirmGroupPurge(groupId); break;
                case 'reset-all': if (typeof ajax_group_reset_all === 'function') ajax_group_reset_all(); break;
                case 'purge-all': if (typeof ajax_group_purge_all === 'function') ajax_group_purge_all(); break;
                case 'reset-selected': if (typeof ajax_group_reset_selected === 'function') ajax_group_reset_selected(); break;
            }
            return;
        }

        // Verify user modal
        var verifyBtn = e.target.closest('[data-show-verify-modal]');
        if (verifyBtn) { var form = verifyBtn.closest('form'); if (form && typeof showVerifyModal === 'function') showVerifyModal(e, form); return; }
        if (e.target.closest('[data-close-verify-modal]')) { e.preventDefault(); if (typeof hideVerifyModal === 'function') hideVerifyModal(); return; }
        if (e.target.closest('[data-submit-verify-form]')) { e.preventDefault(); if (typeof submitVerifyForm === 'function') submitVerifyForm(); return; }

        // Restore/delete user buttons
        var restoreBtn = e.target.closest('.restore-user-btn');
        if (restoreBtn) {
            e.preventDefault();
            var userId = restoreBtn.getAttribute('data-user-id');
            var username = restoreBtn.getAttribute('data-username') || 'this user';
            showConfirm({ title: 'Restore User', message: 'Are you sure you want to restore user "' + username + '"?', type: 'success', confirmText: 'Restore', onConfirm: function() {
                var form = document.getElementById('individualActionForm');
                if (form) { form.action = '/admin/deleted-users/restore/' + userId; form.method = 'POST'; form.submit(); }
            }});
            return;
        }

        var deleteUserBtn = e.target.closest('.delete-user-btn');
        if (deleteUserBtn) {
            e.preventDefault();
            var userId = deleteUserBtn.getAttribute('data-user-id');
            var username = deleteUserBtn.getAttribute('data-username') || 'this user';
            showConfirm({ title: 'Permanently Delete User', message: 'Are you sure you want to permanently delete user "' + username + '"? This action cannot be undone.', type: 'danger', confirmText: 'Delete Permanently', onConfirm: function() {
                var form = document.getElementById('individualActionForm');
                if (form) { form.action = '/admin/deleted-users/permanent-delete/' + userId; form.method = 'POST'; form.submit(); }
            }});
            return;
        }

        // Promotion toggle/delete
        var promoToggle = e.target.closest('.promotion-toggle-btn');
        if (promoToggle) {
            e.preventDefault();
            var name = promoToggle.getAttribute('data-promotion-name');
            var active = promoToggle.getAttribute('data-promotion-active') === '1';
            var action = active ? 'deactivate' : 'activate';
            showConfirm({
                title: action.charAt(0).toUpperCase() + action.slice(1) + ' Promotion',
                message: 'Are you sure you want to ' + action + ' the promotion "' + name + '"?',
                type: active ? 'warning' : 'success',
                confirmText: action.charAt(0).toUpperCase() + action.slice(1),
                onConfirm: function() { window.location.href = promoToggle.href; }
            });
            return;
        }

        // Season tab
        var seasonTab = e.target.closest('.season-tab');
        if (seasonTab) {
            e.preventDefault();
            var num = seasonTab.getAttribute('data-season');
            if (num && typeof switchSeason === 'function') switchSeason(num);
            return;
        }

        // My Movies confirm
        var confirmAction = e.target.closest('.confirm_action');
        if (confirmAction) {
            if (!confirm('Are you sure you want to remove this movie from your watchlist?')) e.preventDefault();
            return;
        }
    });

    // --- Change event delegation ---
    document.addEventListener('change', function(e) {
        if (e.target.hasAttribute('data-redirect-on-change')) {
            var url = e.target.value;
            if (url && url !== '#') window.location.href = url;
        }
        if (e.target.classList.contains('group-checkbox')) {
            if (typeof updateSelectionUI === 'function') updateSelectionUI();
        }
    });

    // --- Admin select-alls and bulk forms ---
    // Deleted users select-all
    var selectAllUsers = document.getElementById('selectAll');
    if (selectAllUsers) {
        var userBoxes = document.querySelectorAll('.user-checkbox');
        selectAllUsers.addEventListener('change', function() { userBoxes.forEach(function(cb) { cb.checked = selectAllUsers.checked; }); });
        userBoxes.forEach(function(cb) { cb.addEventListener('change', function() {
            var all = Array.from(userBoxes).every(function(c) { return c.checked; });
            var some = Array.from(userBoxes).some(function(c) { return c.checked; });
            selectAllUsers.checked = all; selectAllUsers.indeterminate = some && !all;
        }); });
    }

    // Bulk action form
    var bulkForm = document.getElementById('bulkActionForm');
    if (bulkForm) {
        bulkForm.addEventListener('submit', function(ev) {
            ev.preventDefault();
            var action = document.getElementById('bulkAction')?.value;
            var checked = document.querySelectorAll('.user-checkbox:checked');
            var errEl = document.getElementById('validationError'), errMsg = document.getElementById('validationErrorMessage');
            if (errEl) errEl.classList.add('hidden');
            if (!action) { if (errEl && errMsg) { errMsg.textContent = 'Please select an action.'; errEl.classList.remove('hidden'); } return; }
            if (!checked.length) { if (errEl && errMsg) { errMsg.textContent = 'Please select at least one user.'; errEl.classList.remove('hidden'); } return; }
            var text = action === 'restore' ? 'restore' : 'permanently delete';
            showConfirm({ title: action === 'restore' ? 'Restore Users' : 'Delete Users', message: 'Are you sure you want to ' + text + ' ' + checked.length + ' user(s)?', type: action === 'restore' ? 'success' : 'danger', confirmText: action === 'restore' ? 'Restore' : 'Delete', onConfirm: function() { bulkForm.submit(); } });
        });
    }

    // Tmux crap types toggle
    var checkedRadio = document.querySelector('input[name="fix_crap_opt"]:checked');
    var crapContainer = document.getElementById('crap_types_container');
    if (crapContainer) {
        if (checkedRadio) crapContainer.style.display = checkedRadio.value === 'Custom' ? 'block' : 'none';
        document.querySelectorAll('input[name="fix_crap_opt"]').forEach(function(r) { r.addEventListener('change', function() { crapContainer.style.display = this.value === 'Custom' ? 'block' : 'none'; }); });
    }
})();
