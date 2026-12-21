/**
 * Ebizmarts_MailChimp — PRODUCT_ADDED_TO_CART sender.
 *
 * The server records each cart add when the cart line is saved and queues it
 * in the shopper's session (Observer/Pixel/QuoteItemSave). This script only
 * collects the queue from mailchimp/pixel/atc and sends each add once. It no
 * longer compares cart snapshots, which re-sent the whole cart on page loads.
 *
 * It asks the server only when the server said something is waiting: a queued
 * add sets the `mailchimp_pixel_pending` cookie, and the drain clears it once
 * no add is left waiting.
 *   - On page load, for an add that redirected (the add-to-cart form, the cart
 *     page's update).
 *   - After any AJAX or fetch request on the page, for adds made without a
 *     reload (Luma's AJAX add, the mini cart).
 *
 * Plain script, no RequireJS, so it works the same on Luma and Hyvä.
 * Loaded with <script src defer> from pixel/script.phtml; no inline code.
 */
(function () {
    'use strict';

    var CONFIG_ISLAND_ID = 'mc-pixel-config';
    var PENDING_COOKIE = 'mailchimp_pixel_pending';
    // Ids of adds already sent, shared by the shopper's tabs. Without session
    // locking two tabs can drain the same adds; the second one skips them.
    var SENT_KEY = 'mailchimp_pixel_sent_adds';
    var SENT_MAX = 100;
    var DEBOUNCE_MS = 600;
    // A track() made before the SDK is ready is dropped silently, so wait as
    // long as the consent loader may still start it (~30 min, bounded).
    var READY_POLL_MS = 500;
    var READY_POLL_MAX_ATTEMPTS = 3600;
    // The SDK reports `installed` slightly before its track service is ready.
    var POST_READY_GRACE_MS = 1000;

    var config = readConfig();
    if (!config || !config.atcUrl) {
        return;
    }

    var timer = null;
    var busy = false;
    var ready = false;

    function readConfig() {
        var el = document.getElementById(CONFIG_ISLAND_ID);
        if (!el) {
            return null;
        }
        try {
            return JSON.parse(el.textContent || el.innerHTML);
        } catch (e) {
            return null;
        }
    }

    function isPixelReady() {
        return !!(window.$mcSite && window.$mcSite.pixel && window.$mcSite.pixel.installed === true
            && window.$mcSite.pixel.api && typeof window.$mcSite.pixel.api.track === 'function');
    }

    function whenPixelReady(callback, onGiveUp) {
        if (ready) {
            callback();
            return;
        }
        var fire = function () {
            setTimeout(function () {
                ready = true;
                callback();
            }, POST_READY_GRACE_MS);
        };
        if (isPixelReady()) {
            fire();
            return;
        }
        var attempts = 0;
        var iv = setInterval(function () {
            attempts++;
            if (isPixelReady()) {
                clearInterval(iv);
                fire();
            } else if (attempts >= READY_POLL_MAX_ATTEMPTS) {
                clearInterval(iv);
                onGiveUp();
            }
        }, READY_POLL_MS);
    }

    function hasPending() {
        try {
            return ('; ' + document.cookie).indexOf('; ' + PENDING_COOKIE + '=') !== -1;
        } catch (e) {
            return false;
        }
    }

    // The checkout itself, not the cart page or the success page that share
    // its front name. Nothing is added there, and a drain would compete with
    // the checkout's own requests for the session.
    function isCheckoutPage() {
        var path = (window.location && window.location.pathname) || '';
        var match = /^\/(?:[^/]+\/)?checkout(?:\/(.*))?$/.exec(path);
        if (!match) {
            return false;
        }
        return !/^(?:cart|onepage\/success)(?:\/|$)/.test(match[1] || '');
    }

    function readSent() {
        try {
            var list = JSON.parse(window.localStorage.getItem(SENT_KEY) || '[]');
            return Array.isArray(list) ? list : [];
        } catch (e) {
            return [];
        }
    }

    function writeSent(list) {
        try {
            window.localStorage.setItem(SENT_KEY, JSON.stringify(list.slice(-SENT_MAX)));
        } catch (e) {}
    }

    // Each entry is {id, add}: `add` is the event payload, `id` the queue
    // entry's id, remembered so the same add is never sent twice.
    function send(entries) {
        if (!Array.isArray(entries)) {
            return;
        }
        for (var i = 0; i < entries.length; i++) {
            var entry = entries[i];
            // Read again per entry: another tab may have just sent it.
            var sent = readSent();
            if (!entry || typeof entry.id !== 'string' || !entry.add || sent.indexOf(entry.id) !== -1) {
                continue;
            }
            sent.push(entry.id);
            writeSent(sent);
            try {
                window.$mcSite.pixel.api.track('PRODUCT_ADDED_TO_CART', entry.add);
            } catch (e) {}
        }
    }

    // Only fetches once the SDK is ready: the drain empties the queue, so
    // adds fetched before the SDK could take them would be lost. If the SDK
    // never starts, the queue and the cookie stay for the next page.
    function drain() {
        if (busy) {
            return;
        }
        busy = true;
        whenPixelReady(function () {
            fetch(config.atcUrl, {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { 'Accept': 'application/json' }
            }).then(function (response) {
                return response && response.ok ? response.json() : null;
            }).then(send).catch(function () {
            }).then(function () {
                busy = false;
            });
        }, function () {
            busy = false;
        });
    }

    function scheduleDrain() {
        if (isCheckoutPage() || !hasPending()) {
            return;
        }
        if (timer !== null) {
            clearTimeout(timer);
        }
        timer = setTimeout(function () {
            timer = null;
            drain();
        }, DEBOUNCE_MS);
    }

    function isDrainUrl(url) {
        return typeof url === 'string' && url.indexOf('mailchimp/pixel/atc') !== -1;
    }

    // After any request the page makes: the response that recorded an add
    // also set the cookie, so checking it is enough. No list of cart URLs to
    // keep in step with each theme or checkout.
    function watchFetch() {
        if (typeof window.fetch !== 'function') {
            return;
        }
        var originalFetch = window.fetch;
        window.fetch = function (input) {
            var promise = originalFetch.apply(this, arguments);
            try {
                var url = typeof input === 'string' ? input : (input && input.url) || '';
                if (!isDrainUrl(url)) {
                    promise.then(scheduleDrain, function () {});
                }
            } catch (e) {}
            return promise;
        };
    }

    function watchXhr() {
        if (typeof window.XMLHttpRequest !== 'function') {
            return;
        }
        var proto = window.XMLHttpRequest.prototype;
        var originalOpen = proto.open;
        proto.open = function (method, url) {
            try {
                if (!isDrainUrl(String(url || ''))) {
                    this.addEventListener('loadend', scheduleDrain);
                }
            } catch (e) {}
            return originalOpen.apply(this, arguments);
        };
    }

    try {
        watchFetch();
        watchXhr();
        scheduleDrain();
    } catch (e) {
        // Never break the storefront.
    }
}());
