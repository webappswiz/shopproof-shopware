import template from './shopproof-config-start.html.twig';

/**
 * The first card of the plugin settings ("Configure" in My extensions): most merchants land here
 * first, so it points to the Shopproof page with the guided setup and the one-press switch
 * (stranger walkthrough, 27 Nov 2026). It holds no setting of its own.
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        value: { type: null, required: false, default: null },
    },
});
