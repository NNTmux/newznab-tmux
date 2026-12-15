/**
 * Alpine.data('dismissible') - Dismissible alert/flash message
 * Alpine.data('periodFilter') - Date period filter with custom range toggle
 */
import Alpine from '@alpinejs/csp';

// Period filter with custom date range toggle
Alpine.data('periodFilter', (initialShowCustom) => ({
    showCustom: initialShowCustom || false,

    onPeriodChange() {
        var select = this.$refs.periodForm ? this.$refs.periodForm.querySelector('select[name="period"]') : null;
        if (!select) return;
        if (select.value === 'custom') {
            this.showCustom = true;
        } else {
            this.showCustom = false;
            // Exclude custom dates before submitting a preset. Explicit dates take precedence.
            this.$nextTick(() => this.$refs.periodForm.submit());
        }
    }
}));

