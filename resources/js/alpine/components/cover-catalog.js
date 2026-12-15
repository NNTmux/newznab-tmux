import Alpine from '@alpinejs/csp';

Alpine.data('coverCatalog', () => ({
    layout: 2,

    layoutUrl: '',
    storageKey: '',

    init() {
        const { catalog, layout, layoutUrl } = this.$el.dataset;
        this.layout = Number(layout) === 1 ? 1 : 2;
        this.layoutUrl = layoutUrl;
        if (!layoutUrl) {
            this.storageKey = 'catalog-layout:' + catalog;
            try {
                if (localStorage.getItem(this.storageKey) === '1') this.layout = 1;
            } catch { /* Storage may be disabled. */ }
        }
    },

    get layoutLabel() {
        return this.layout === 1 ? 'Comfortable list' : 'Compact grid';
    },

    get layoutIcon() {
        return this.layout === 1 ? 'fas fa-list' : 'fas fa-table-cells-large';
    },

    applyFilters(event) {
        event.target.form.requestSubmit();
    },

    toggleLayout() {
        this.layout = this.layout === 1 ? 2 : 1;

        if (!this.layoutUrl) {
            try {
                localStorage.setItem(this.storageKey, String(this.layout));
            } catch { /* The layout still works for this visit. */ }
            return;
        }

        const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
        if (csrf) {
            fetch(this.layoutUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                    'Accept': 'application/json',
                },
                body: JSON.stringify({ layout: this.layout }),
            }).catch(() => {});
        }
    },
}));
