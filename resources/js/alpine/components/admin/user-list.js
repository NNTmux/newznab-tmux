import Alpine from '@alpinejs/csp';
import { tokenActions } from './user-tokens.js';

Alpine.data('adminUserList', () => ({
    ...tokenActions(),
    selected: 0,
    eligible: 0,
    skipped: '',

    init() {
        this.$root.addEventListener('change', event => {
            if (event.target.name === 'user_ids[]') this.updateSelection();
        });
        this.$nextTick(() => {
            this.updateSelection();
            this.initTokens();
        });
    },

    applyFilters(event) {
        event.target.form.requestSubmit();
    },

    boxes() {
        return [...this.$root.querySelectorAll('input[name="user_ids[]"]:enabled')];
    },

    selectAll(event) {
        for (const box of this.boxes()) box.checked = event.target.checked;
        this.updateSelection();
    },

    updateSelection() {
        const all = this.$refs.all;
        if (!all) return;
        const boxes = this.boxes();
        const checked = boxes.filter(box => box.checked);
        const action = all.form.elements.namedItem('action').value;
        this.selected = checked.length;
        all.disabled = !boxes.length;
        all.checked = boxes.length > 0 && checked.length === boxes.length;
        all.indeterminate = checked.length > 0 && !all.checked;
        this.eligible = checked.filter(box => {
            if (action === 'restore') return true;
            if (action === 'delete' || action === 'regenerate_api_tokens') return !box.hasAttribute('data-protected');
            return box.hasAttribute('data-unverified');
        }).length;
        const skips = checked.length - this.eligible;
        this.skipped = action && skips ? skips + ' ineligible accounts will be skipped.' : '';
    },

    confirmBulk(event) {
        const form = event.target;
        const option = form.elements.namedItem('action').selectedOptions[0];
        if (!this.eligible || !option.value) return;
        if (option.value === 'regenerate_api_tokens') {
            this.openSelectedTokens(this.boxes().filter(box => box.checked).map(box => box.value));
            return;
        }
        window.showConfirm({
            title: option.text,
            message: option.text + ' for ' + this.eligible + (this.eligible === 1 ? ' selected account?' : ' selected accounts?'),
            details: option.hasAttribute('data-permanent') ? 'GDPR cleanup is permanent and cannot be undone.' : this.skipped,
            type: option.value === 'delete' ? 'danger' : 'info',
            confirmText: option.text,
            onConfirm: () => form.submit(),
        });
    },

    confirmSingle(event) {
        const button = event.submitter;
        const label = button.title || button.textContent.trim();
        const name = button.closest('tbody').dataset.name;
        this.closeMenu();
        window.showConfirm({
            title: label,
            message: label + ' for ' + name + '?',
            details: button.title ? 'GDPR cleanup is permanent and cannot be undone.' : '',
            type: button.hasAttribute('data-danger') ? 'danger' : 'info',
            confirmText: label,
            onConfirm: () => {
                const form = button.form;
                form.action = button.formAction;
                form.elements.namedItem('id').value = button.value;
                form.submit();
            },
        });
    },

    closeMenu(except) {
        const open = this.$root.querySelector('.user-more[open]');
        if (open && open !== except) open.open = false;
    },

    async handleClick(event) {
        this.closeMenu(event.target.closest('.user-more'));
        const button = event.target.closest('[data-details]');
        if (!button) return;
        const row = document.getElementById(button.getAttribute('aria-controls'));
        row.hidden = !row.hidden;
        button.setAttribute('aria-expanded', String(!row.hidden));
        const list = row.querySelector('dl');
        if (row.hidden || list.childElementCount) return;
        const { id, host, registered, login, grabs, country: url } = list.dataset;
        const entry = (label, value) => {
            const group = document.createElement('div');
            const term = document.createElement('dt');
            const description = document.createElement('dd');
            term.textContent = label;
            description.textContent = value;
            group.append(term, description);
            list.append(group);
            return description;
        };
        entry('User ID', id);
        entry('Host', host || 'Unknown');
        const country = entry('Country', 'Unavailable');
        entry('Registered', registered);
        entry('Last login', login);
        entry('Total grabs', grabs);
        if (!host) return;
        country.setAttribute('aria-live', 'polite');
        country.textContent = 'Loading…';
        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' } });
            const data = response.ok ? await response.json() : {};
            country.textContent = data.country || data.countryCode || 'Unavailable';
        } catch {
            country.textContent = 'Unavailable';
        }
    },
}));
