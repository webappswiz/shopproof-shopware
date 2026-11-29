import template from './shopproof-sales-tactics.html.twig';

/**
 * The "Sales apps" card on the Shopproof page, as in the WooCommerce plugin and the Shopify app
 * (decision 0055): active plugins and apps whose main job is a countdown, a stock claim, a recent
 * sales pop up or imported reviews, listed as worth checking, never as a breach. The shop's
 * server reads its own plugin list; nothing leaves the shop.
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    inject: ['shopproofRulesService'],

    data() {
        return {
            loading: true,
            failed: false,
            result: null,
        };
    },

    created() {
        this.load();
    },

    methods: {
        load() {
            this.loading = true;
            this.failed = false;
            return this.shopproofRulesService
                .getSalesTactics()
                .then((result) => {
                    this.result = result;
                    this.failed = !result || result.ready !== true;
                })
                .catch(() => {
                    this.failed = true;
                })
                .finally(() => {
                    this.loading = false;
                });
        },

        line(found) {
            return this.$t('shopproof.salesTactics.line', {
                name: found.name,
                kind: this.$t(`shopproof.salesTactics.kind.${found.kind}`),
            });
        },
    },
});
