import template from './shopproof-found-ask.html.twig';
import './shopproof-found-ask.scss';

const ANSWERS = ['listing', 'agency', 'deadline-page', 'community', 'press', 'mcp', 'other'];

/**
 * "How did you find Shopproof?" Optional, shown once setup is done, as in the WooCommerce plugin
 * and the Shopify app. Nothing leaves the shop until the merchant presses Send answer; then the
 * shop's server opens one page on shopproof.app whose address holds only the answer
 * (src/Support/FoundAsk.php). "Do not ask" hides it for good.
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    inject: ['shopproofRulesService'],

    data() {
        return {
            state: null,
            answer: '',
            sending: false,
            result: '',
            answers: ANSWERS,
        };
    },

    computed: {
        shown() {
            return this.state === '' || this.result === 'sent';
        },
    },

    created() {
        this.shopproofRulesService.getFoundAsk().then((response) => {
            this.state = response && typeof response.state === 'string' ? response.state : null;
        }).catch(() => {
            this.state = null;
        });
    },

    methods: {
        label(key) {
            return this.$t(`shopproof.found.answer.${key.replace('-', '')}`);
        },

        press(choice) {
            if (this.sending || (choice === 'send' && !this.answer)) {
                return Promise.resolve();
            }
            this.sending = true;
            this.result = '';
            return this.shopproofRulesService.sendFoundAsk({ choice, answer: this.answer }).then((response) => {
                this.result = choice === 'never' ? '' : 'sent';
                this.state = response && typeof response.state === 'string' ? response.state : 'sent';
            }).catch(() => {
                // "Do not ask" sends nothing, so a failure there is a save failure, not an unreachable shopproof.app.
                this.result = choice === 'never' ? 'notSaved' : 'failed';
            }).finally(() => {
                this.sending = false;
            });
        },
    },
});
