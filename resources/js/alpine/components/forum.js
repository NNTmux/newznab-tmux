import Alpine from '@alpinejs/csp';

Alpine.data('forumTools', () => {
    let pending;
    return {
        confirming: false,
        prompt: '',
        moving: false,
        purging: false,
        choose(event) {
            this.moving = event.target.value === 'move';
            this.purging = event.target.value === 'purge';
        },
        selectAll(event) {
            this.$root.querySelectorAll('input[form="forum-bulk"]').forEach(box => {
                box.checked = event.target.checked;
            });
        },
        confirmAction(event) {
            const form = event.target;
            const action = form.elements.namedItem('action')?.value;
            const message = form.dataset.confirm || (action === 'purge' ? 'Permanently remove the selected items?' :
                action === 'delete' ? 'Move the selected items to the trash?' : '');
            if (!message) return;
            event.preventDefault();
            pending = form;
            this.prompt = message;
            this.confirming = true;
        },
        cancel() {
            this.confirming = false;
            pending = null;
        },
        proceed() {
            if (pending) HTMLFormElement.prototype.submit.call(pending);
            this.cancel();
        },
        reorder(event) {
            // Keep the edited row in view after the server moves its entire branch.
            const form = event.target;
            sessionStorage.setItem('forum-reorder', form.elements.namedItem('id').value);
        },
        init() {
            const id = sessionStorage.getItem('forum-reorder');
            if (id) {
                sessionStorage.removeItem('forum-reorder');
                document.getElementById('category-' + id)?.scrollIntoView({ block: 'center' });
            }
        },
    };
});
