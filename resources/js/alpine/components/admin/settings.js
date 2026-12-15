import Alpine from '@alpinejs/csp';

Alpine.data('adminSettings', () => ({
    query: '',
    result: '',
    sections: [],

    init() {
        this.sections = Array.from(this.$root.querySelectorAll('section[aria-labelledby]'), section => {
            const heading = section.querySelector('h2').textContent;
            const fields = Array.from(section.querySelectorAll('[data-setting]'), field => {
                // Search descriptions, never saved values or credentials.
                const label = field.querySelector('label, [id$="_label"]').textContent;
                const help = field.querySelector('[id$="_help"]').textContent;
                return { field, text: [heading, field.dataset.setting, label, help].join(' ').toLowerCase() };
            });
            return { section, fields };
        });
        this.$root.addEventListener('invalid', () => this.clear(), true);
    },

    filter(value) {
        this.query = value;
        const terms = this.query.trim().toLowerCase().split(/\s+/);
        let total = 0;
        for (const { section, fields } of this.sections) {
            let count = 0;
            for (const { field, text } of fields) {
                field.hidden = !terms.every(term => text.includes(term));
                if (!field.hidden) count++;
            }
            section.hidden = count === 0;
            total += count;
        }
        this.result = this.query.trim() ? total + (total === 1 ? ' matching setting' : ' matching settings') : '';
    },

    clear() {
        this.filter('');
    },

    jump(event) {
        const heading = document.getElementById(event.target.value);
        if (!heading) return;
        this.clear();
        heading.focus({ preventScroll: true });
        heading.scrollIntoView({ block: 'start' });
        event.target.value = '';
    },
}));
