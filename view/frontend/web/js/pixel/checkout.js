/**
 * Ebizmarts_MailChimp — CHECKOUT_STARTED tracker.
 *
 * Self-contained IIFE. Reads the mailchimp-pixel-checkout-data island and fires
 * CHECKOUT_STARTED via the Mailchimp Pixel SDK. Deduplicates per cartId using
 * sessionStorage.
 *
 * @copyright   Ebizmarts (http://ebizmarts.com)
 * @license     http://opensource.org/licenses/osl-3.0.php  Open Software License (OSL 3.0)
 */
(function () {
    'use strict';
    var DATA_ID = 'mailchimp-pixel-checkout-data';
    var DEDUP_PREFIX = 'mc_pixel_checkout_started_';
    // A track() made before the SDK is ready is dropped silently, so wait as
    // long as the consent loader may still start it (~30 min, bounded).
    var POLL_INTERVAL_MS = 500;
    var POLL_MAX_ATTEMPTS = 3600;
    var POST_READY_GRACE_MS = 1000;

    function isPixelReady() {
        return !!(window.$mcSite && window.$mcSite.pixel && window.$mcSite.pixel.installed === true
            && window.$mcSite.pixel.api && typeof window.$mcSite.pixel.api.track === 'function');
    }

    function whenPixelReady(cb) {
        var fire = function () { setTimeout(cb, POST_READY_GRACE_MS); };
        if (isPixelReady()) { fire(); return; }
        var attempts = 0;
        var iv = setInterval(function () {
            attempts++;
            if (isPixelReady()) { clearInterval(iv); fire(); } else if (attempts > POLL_MAX_ATTEMPTS) { clearInterval(iv); }
        }, POLL_INTERVAL_MS);
    }

    // The Luma layout and its Hyvä twin can both render this block, so this
    // file can run twice on one page, and both copies would pass the
    // sessionStorage check before either writes it (it is written only once
    // the SDK took the event). Scripts run one at a time, so the first copy's
    // claim is in place before the second checks.
    function claimForPage(key) {
        try {
            var ns = window.EbizmartsMcPixel = window.EbizmartsMcPixel || {};
            ns.pageClaims = ns.pageClaims || {};
            if (ns.pageClaims[key]) { return false; }
            ns.pageClaims[key] = true;
            return true;
        } catch (e) {
            return true;
        }
    }

    function readIsland() {
        var el = document.getElementById(DATA_ID);
        if (!el) { return null; }
        try { return JSON.parse(el.textContent || el.innerHTML); } catch (e) { return null; }
    }

    var checkout = readIsland();
    if (!checkout || !checkout.id) { return; }
    var dedupKey = DEDUP_PREFIX + checkout.cartId;
    try { if (sessionStorage.getItem(dedupKey)) { return; } } catch (e) {}
    if (!claimForPage(dedupKey)) { return; }
    whenPixelReady(function () {
        try {
            window.$mcSite.pixel.api.track('CHECKOUT_STARTED', { checkout: checkout });
            try { sessionStorage.setItem(dedupKey, '1'); } catch (e) {}
        } catch (e) {}
    });
}());
