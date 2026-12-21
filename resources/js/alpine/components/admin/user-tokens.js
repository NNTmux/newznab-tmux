// Shared by the list and editor. The dialog submits only the confirmed accounts,
// independently of the filters, selected bulk action and any unsaved profile edits.
export function tokenActions() {
    return {
        tokenIds: [],
        tokenAll: false,
        tokenCount: 0,
        tokenTitle: '',
        tokenConfirm: '',
        tokenPhrase: '',
        tokenBusy: false,
        tokenError: '',
        tokenMessage: '',
        tokenRunActive: false,
        tokenProgress: '',
        tokenStarted: '',
        tokenDone: 0,
        tokenTotal: 1,
        tokenTimer: null,
        tokenPollError: false,

        initTokens() {
            const status = this.$refs.tokenStatus;
            if (status) this.updateTokenRun(JSON.parse(status.dataset.run));
        },

        destroy() {
            clearTimeout(this.tokenTimer);
        },

        updateTokenRun(run) {
            if (!run) return;
            this.tokenRunActive = run.active;
            this.tokenStarted = 'Started ' + run.started;
            this.tokenDone = run.regenerated + run.failed + run.skipped;
            this.tokenTotal = run.total;
            this.tokenProgress = run.status + ' · ' + run.regenerated + ' of ' + run.total + ' regenerated'
                + (run.skipped ? ' · ' + run.skipped + ' skipped' : '')
                + (run.failed ? ' · ' + run.failed + ' failed' : '')
                + (run.notice_failures ? ' · ' + run.notice_failures + ' email dispatch failures' : '');
            this.tokenPollError = false;
            clearTimeout(this.tokenTimer);
            if (run.active) this.tokenTimer = setTimeout(() => this.refreshTokenRun(), 5000);
        },

        async refreshTokenRun(preview = false) {
            const url = new URL(this.$refs.tokenStatus.dataset.status);
            if (preview) url.searchParams.set('preview', '1');
            try {
                const response = await fetch(url, { headers: { Accept: 'application/json' }, cache: 'no-store' });
                if (!response.ok) throw new Error();
                const data = await response.json();
                this.updateTokenRun(data.run);
                return data.eligible;
            } catch {
                if (preview) this.tokenMessage = 'Could not count eligible users. Try again.';
                else {
                    this.tokenPollError = true;
                    this.tokenTimer = setTimeout(() => this.refreshTokenRun(), 10000);
                }
                return null;
            }
        },

        async previewAllTokens() {
            if (this.tokenBusy || this.tokenRunActive) return;
            this.tokenBusy = true;
            const count = await this.refreshTokenRun(true);
            this.tokenBusy = false;
            if (count === null || this.tokenRunActive) return;
            if (!count) {
                this.tokenMessage = 'There are no eligible users.';
                return;
            }
            this.showTokens([], count, 'Regenerate API tokens for all ' + count + ' eligible accounts?');
        },

        openSingleToken(event) {
            const button = event.currentTarget;
            const menu = button.closest('details');
            if (menu) menu.open = false;
            this.showTokens([button.dataset.id], 1, 'Regenerate the API token for ' + button.dataset.username + '?');
        },

        openSelectedTokens(ids) {
            if (!ids.length) return;
            this.showTokens(ids, ids.length, 'Regenerate API tokens for ' + ids.length + ' selected account' + (ids.length === 1 ? '?' : 's?'));
        },

        showTokens(ids, count, title) {
            if (this.tokenBusy) return;
            this.tokenIds = ids;
            this.tokenAll = ids.length === 0;
            this.tokenCount = count;
            this.tokenTitle = title;
            this.tokenConfirm = this.tokenAll ? 'Start regeneration' : (count === 1 ? 'Regenerate token' : 'Regenerate tokens');
            this.tokenMessage = this.tokenError = this.tokenPhrase = '';
            this.$refs.tokenForm.reset();
            this.$nextTick(() => this.$refs.tokenDialog.showModal());
        },

        tokenSubmitDisabled() {
            return this.tokenBusy || (this.tokenAll && this.tokenPhrase !== 'REGENERATE ALL');
        },

        cancelTokens() {
            this.$refs.tokenDialog.close();
        },

        async submitTokens() {
            if (this.tokenSubmitDisabled()) return;
            this.tokenBusy = true;
            this.tokenError = '';
            const form = this.$refs.tokenForm;
            const body = new FormData(form);
            if (this.tokenAll) {
                body.set('total', this.tokenCount);
            } else {
                body.set('action', 'regenerate_api_tokens');
                body.set('confirmed', '1');
                for (const id of this.tokenIds) body.append('user_ids[]', id);
            }
            try {
                const response = await fetch(this.tokenAll ? form.dataset.all : form.action, {
                    method: 'POST', headers: { Accept: 'application/json' }, body,
                });
                const result = await response.json();
                if (!response.ok) {
                    this.tokenError = result.errors ? Object.values(result.errors).flat()[0] : 'Could not regenerate tokens. Refresh the page to check the status.';
                    return;
                }
                if (this.tokenAll) this.updateTokenRun(result.run);
                else {
                    this.tokenMessage = result.regenerated + ' API token' + (result.regenerated === 1 ? '' : 's') + ' regenerated.'
                        + (result.skipped ? ' ' + result.skipped + ' skipped.' : '')
                        + (result.failed ? ' ' + result.failed + ' failed.' : '')
                        + (result.notice_failures ? ' ' + result.notice_failures + ' email notifications could not be sent.' : '');
                }
                this.$refs.tokenDialog.close();
                this.$nextTick(() => {
                    const result = this.tokenAll ? this.$refs.tokenStatus : this.$refs.tokenResult;
                    result.scrollIntoView({ block: 'nearest' });
                });
            } catch {
                this.tokenError = 'Could not confirm the result. Check the status before retrying.';
            } finally {
                this.tokenBusy = false;
            }
        },
    };
}
