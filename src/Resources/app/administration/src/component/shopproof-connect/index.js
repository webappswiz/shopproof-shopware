import template from './shopproof-connect.html.twig';
import './shopproof-connect.scss';

/**
 * The approval page an AI app's sign-in opens (decision 0060). The owner is already signed in to
 * the Shopware admin; this page names the app and where it sends them back, lets them choose
 * whether it may make changes or read customer details, and sends the browser back with Allow or
 * Do not allow. The connection must already be on (security review S2); Allow never turns it on.
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    inject: ['shopproofRulesService'],

    props: {
        requestId: {
            type: String,
            required: true,
        },
    },

    data() {
        return {
            request: null,
            failed: '',
            changes: true,
            details: false,
            sending: false,
            leaving: false,
        };
    },

    created() {
        this.load();
    },

    methods: {
        load() {
            if (!/^[0-9a-f]{32}$/.test(this.requestId)) {
                this.failed = 'expired';
                return Promise.resolve();
            }
            return this.shopproofRulesService.getOAuthRequest(this.requestId).then((request) => {
                this.request = request;
                // As the switches are now, as on Shopify.
                this.changes = !!request.changes;
                this.details = !!request.details;
            }).catch(() => {
                this.failed = 'expired';
            });
        },

        answer(allow) {
            this.sending = true;
            this.failed = '';
            return this.shopproofRulesService.answerOAuthRequest(this.requestId, {
                allow,
                changes: allow && this.changes,
                details: allow && this.details,
            }).then((done) => {
                if (!done || typeof done.redirect !== 'string' || done.redirect === '') {
                    this.failed = 'send';
                    return;
                }
                this.leaving = true;
                window.location.href = done.redirect;
            }).catch(() => {
                this.failed = 'send';
            }).finally(() => {
                this.sending = false;
            });
        },
    },
});
