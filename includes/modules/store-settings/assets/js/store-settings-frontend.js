(function () {
    'use strict';

    // =============================
    // SINGLETON
    // =============================
    if (window.SMTTOOL_Analytics_Loader_Initialized) return;
    window.SMTTOOL_Analytics_Loader_Initialized = true;

    const config = window.SMTTOOL_ANALYTICS_CONFIG;

    if (!config || typeof config !== 'object') return;

    let triggered = false;

    // =============================
    // QUEUE SAFE ENV (CRITICAL)
    // =============================
    window.dataLayer = window.dataLayer || [];
    window.gtag = window.gtag || function(){ dataLayer.push(arguments); };

    window.fbq = window.fbq || function() {
        (window.fbq.q = window.fbq.q || []).push(arguments);
    };

    // =============================
    // GOOGLE
    // =============================
    function loadGoogle() {
        if (!config.google_enabled) return;
        if (!config.google_measurement_id && !config.google_ads_id) return;

        const id = config.google_measurement_id || config.google_ads_id;

        // Consent default (EU safe)
        gtag('consent', 'default', {
            analytics_storage: 'denied',
            ad_storage: 'denied',
            ad_user_data: 'denied',
            ad_personalization: 'denied'
        });

        const script = document.createElement('script');
        script.async = true;
        script.src = 'https://www.googletagmanager.com/gtag/js?id=' + id;

        script.onload = function () {

            gtag('js', new Date());

            if (config.google_measurement_id) {
                gtag('config', config.google_measurement_id, {
                    send_page_view: false
                });
            }

            if (config.google_ads_id) {
                gtag('config', config.google_ads_id);
            }

            // manual pageview (GLA compatible)
            gtag('event', 'page_view', { send_to: 'GLA' });

            // run Woo events
            runGlaEvents();
        };

        document.head.appendChild(script);
    }

    // =============================
    // GOOGLE GLA EVENTS (Woo)
    // =============================
    function runGlaEvents() {
        if (!window.glaGtagData) return;

        try {
            const hooks = window.wp?.hooks;
            if (!hooks) return;

            const formatProduct = (p, qty) => {
                const data = {
                    id: "gla_" + p.id,
                    quantity: qty,
                    google_business_vertical: "retail"
                };

                if (p.name) data.name = p.name;

                if (p?.prices?.price) {
                    data.price = parseInt(p.prices.price, 10) /
                        Math.pow(10, p.prices.currency_minor_unit);
                }

                return data;
            };

            const fireAddToCart = (product, qty = 1) => {
                gtag('event', 'add_to_cart', {
                    send_to: 'GLA',
                    items: [formatProduct(product, qty)]
                });
            };

            hooks.addAction(
                'experimental__woocommerce_blocks-cart-add-item',
                'smt',
                ({ product, quantity = 1 }) => {
                    fireAddToCart(product, quantity);
                }
            );

        } catch (e) {
            console.warn('[SMT] GLA events failed', e);
        }
    }

    // =============================
    // FACEBOOK
    // =============================
    function loadFacebook() {
        if (!config.facebook_enabled) return;
        if (!config.facebook_pixel_id) return;

        !(function(f,b,e,v,n,t,s){
            if(f.fbq.loaded) return;
            n=f.fbq;
            n.loaded=!0;
            n.version='2.0';
            t=b.createElement(e);t.async=!0;
            t.src=v;
            s=b.getElementsByTagName(e)[0];
            s.parentNode.insertBefore(t,s);
        })(window, document,'script','https://connect.facebook.net/en_US/fbevents.js');

        fbq('init', config.facebook_pixel_id, {}, {
            agent: 'woocommerce_smt'
        });

        fbq('set', 'agent', 'woocommerce_smt', config.facebook_pixel_id);

        fbq('track', 'PageView');

        runFacebookEvents();
    }

    // =============================
    // FACEBOOK EVENTS (Woo)
    // =============================
    function runFacebookEvents() {
        if (typeof wc_facebook_pixel_data === 'undefined') return;

        try {
            let fired = {};

            function fire(event) {
                if (!event) return;

                if (event.eventId && fired[event.eventId]) return;

                if (typeof fbq !== 'function') return;

                try {
                    if (event.eventId) {
                        fbq(event.method || 'track', event.name, event.params || {}, {
                            eventID: event.eventId
                        });
                        fired[event.eventId] = true;
                    } else {
                        fbq(event.method || 'track', event.name, event.params || {});
                    }
                } catch (e) {
                    console.warn('[SMT] FB event error', e);
                }
            }

            function flushQueue() {
                const queue = wc_facebook_pixel_data?.eventQueue;
                if (!Array.isArray(queue)) return;

                queue.forEach(fire);
                wc_facebook_pixel_data.eventQueue = [];
            }

            if (document.readyState === 'complete') {
                flushQueue();
            } else {
                window.addEventListener('load', flushQueue);
            }

        } catch (e) {
            console.warn('[SMT] FB events failed', e);
        }
    }

    // =============================
    // RUNNER
    // =============================
    function run() {
        if (triggered) return;
        triggered = true;

        loadGoogle();
        loadFacebook();

        removeListeners();
    }

    // =============================
    // TRIGGERS
    // =============================
    function addListeners() {
        ['scroll', 'mousemove', 'touchstart', 'keydown', 'click'].forEach(evt => {
            window.addEventListener(evt, run, { passive: true, once: true });
        });
    }

    function removeListeners() {
        ['scroll', 'mousemove', 'touchstart', 'keydown', 'click'].forEach(evt => {
            window.removeEventListener(evt, run);
        });
    }

    function init() {
        if (config.trigger === 'delay') {
            setTimeout(run, config.delay || 3000);
        } else {
            addListeners();
            setTimeout(run, config.delay || 3000); // fallback
        }
    }

    init();

})();
