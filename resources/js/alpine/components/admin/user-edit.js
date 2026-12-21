import Alpine from '@alpinejs/csp';
import { tokenActions } from './user-tokens.js';

// datetime-local represents wall time in the application zone, independent of the browser zone.
function localTime(zone) {
    const formatter = new Intl.DateTimeFormat('sv-SE', {
        timeZone: zone, dateStyle: 'short', timeStyle: 'medium', hourCycle: 'h23',
    });
    return formatter.format(new Date()).replace(' ', 'T');
}

Alpine.data('adminUserEdit', () => ({
    ...tokenActions(),
    passwordLabel: 'Show',
    editedInvites: false,
    changing: false,
    summary: '',

    init() {
        this.$nextTick(() => this.preview());
    },

    togglePassword() {
        const password = this.$root.querySelector('#password');
        password.type = password.type === 'password' ? 'text' : 'password';
        this.passwordLabel = password.type === 'password' ? 'Show' : 'Hide';
    },

    changeRole() {
        if (!this.$refs.stack && !this.editedInvites) {
            this.$refs.invites.value = this.$refs.role.selectedOptions[0].dataset.invites;
        }
        this.preview();
    },

    setExpiry(event) {
        const hours = event.target.dataset.hours;
        if (!hours) return;
        const expiry = this.$refs.expiry;
        const now = localTime(this.$root.dataset.zone);
        if (hours === 'clear') expiry.value = '';
        else if (hours === 'end') expiry.value = now.slice(0, 10) + 'T23:59:59';
        else {
            // Use UTC arithmetic so the browser's DST rules cannot shift the input.
            const date = new Date((expiry.value || now) + 'Z');
            date.setUTCHours(date.getUTCHours() + Number(hours));
            expiry.value = date.toISOString().slice(0, 19);
        }
        this.preview();
    },

    preview() {
        const { role, stack, expiry } = this.$refs;
        if (!stack) return;
        this.changing = role.value !== role.dataset.current;
        if (!this.changing) {
            this.summary = expiry.value ? 'This expiry applies to the current role.' : 'The current role will have no expiry.';
            return;
        }
        const name = role.selectedOptions[0].text;
        const queued = stack.checked && expiry.value > localTime(this.$root.dataset.zone);
        this.summary = queued
            ? name + ' will join the queue. The current role ends on ' + expiry.value.replace('T', ' ') + '.'
            : name + ' will start immediately. ' + (expiry.value && Date.parse(expiry.value + 'Z') !== Date.parse(expiry.defaultValue + 'Z')
                ? 'The edited expiry will apply.' : 'The role duration and promotions apply.');
    },
}));
