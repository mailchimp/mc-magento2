/**
 * Ebizmarts_MailChimp — Mailchimp Pixel consent loader
 *
 * WHY this exists (FPC-neutrality problem):
 *   If we gate the <script id="mcjs"> server-side inside a FPC-cacheable block,
 *   FPC freezes the consent/no-consent decision at cache-prime time. Visitors
 *   who accept cookies mid-session hit a cache HIT with the old (no-pixel)
 *   HTML — the script never loads for them.
 *
 * The solution (this file):
 *   1. PHP renders ONE consent-NEUTRAL page for all visitors.
 *      FPC stores a single copy — no bucket poisoning.
 *   2. This script reads runtime config from the JSON island
 *      <script id="mc-pixel-config" type="application/json">.
 *   3. Consent is evaluated HERE, in the browser, against the real cookie.
 *   4. If allowed: inject <script id="mcjs" src="…" async> into <head>
 *      (idempotent — won't double-inject).
 *   5. If not yet allowed: poll every ~1 s (up to ~30 min / 1800 tries)
 *      for late-consent (covers CMPs whose banners set the cookie without
 *      reloading the page).
 *
 * Consent logic mirrors Magento\Cookie\Helper\Cookie::isUserNotAllowSaveCookie():
 *   • restrictionMode === false  → banner OFF → consent not required → ALLOWED
 *   • otherwise: read cookie "user_allowed_save_cookie" (JSON keyed by website
 *     id, e.g. {"1":1}).
 *     ALLOWED only if the key for this website id EXISTS AND is truthy
 *     (mirrors PHP empty(): 0, "0", "", false, null = NOT consented).
 *     Cookie absent or parse error → NOT allowed (fail-safe).
 *
 * Loaded via <script src="…/js/pixel/consent-loader.js"> from script.phtml —
 * served from our own domain, always CSP-whitelisted.
 *
 * Starting the SDK where inline scripts are refused:
 *   Mailchimp's loader starts the SDK with an inline <script type="module">
 *   that imports it and assigns it to $mcSite.pixel.api. Where the page's
 *   Content Security Policy is enforced (the Magento 2.4.7+ checkout) that
 *   inline script is refused unless its exact hash is allow-listed, and the
 *   hash changes with every SDK version. Then $mcSite.pixel.installed never
 *   becomes true and no event is sent from that page. startSdk() does the same
 *   two steps from this file, which the policy allows:
 *   • it waits (bounded) for the setter Mailchimp's loader defines on
 *     $mcSite.pixel.api. That setter is only defined inside Mailchimp's own
 *     consent gate: no setter, no consent, nothing imported;
 *   • it gives Mailchimp's inline script a few seconds first, and checks again
 *     before importing and before assigning, so the SDK never starts twice;
 *   • it only imports from Mailchimp's SDK host and a plain x.y.z version;
 *   • it fails silently.
 *
 * Without the Pixel (off, or no script saved for it), the connected site
 * script still waits for consent where cookie restriction mode is on: the
 * `mailchimp.block.mcjs` block then prints its own island,
 * <script id="mc-connected-site-config">, and this file. That island only adds
 * the script; nothing here starts the SDK for it. On a store view set to No
 * it carries `autotrack: false`, and the flag Mailchimp's script reads when it
 * starts the Pixel is set first (see no-autotrack.js).
 *
 * Mailchimp's site script can run twice on one page: the
 * `mailchimp.block.mcjs` block prints it, and injectPixel() adds it again.
 * Every run replaces $mcSite.pixel with a new object, defines the setter on
 * that one and appends its own inline script. So startSdk() never keeps an
 * object: it reads the live one again on every check and assigns to whatever
 * is live at that moment. Assigning to an object that has since been
 * replaced starts the SDK where no script looks, and the page sends nothing
 * but Mailchimp's own page views.
 */
(function () {
    'use strict';

    var POLL_INTERVAL_MS  = 1000;
    var POLL_MAX_ATTEMPTS = 1800; // ~30 minutes
    var MCJS_SCRIPT_ID    = 'mcjs';
    var CONFIG_ISLAND_ID  = 'mc-pixel-config';
    var SITE_ISLAND_ID    = 'mc-connected-site-config';

    var SDK_HOST                 = 'mcjs.prd.a.intuit.com';
    var SDK_VERSION_RE           = /^(0|[1-9][0-9]{0,3})\.(0|[1-9][0-9]{0,3})\.(0|[1-9][0-9]{0,3})$/;
    var SETTER_POLL_INTERVAL_MS  = 500;
    var SETTER_POLL_MAX_ATTEMPTS = 3600; // ~30 minutes, like the consent poll
    var INLINE_GRACE_MS          = 3000;

    // -------------------------------------------------------------------------
    // Config island
    // -------------------------------------------------------------------------

    function readConfig(id) {
        var el = document.getElementById(id);
        if (!el) {
            return null;
        }
        try {
            return JSON.parse(el.textContent || el.innerHTML);
        } catch (e) {
            return null;
        }
    }

    // -------------------------------------------------------------------------
    // Consent check
    // Mirrors Magento\Cookie\Helper\Cookie::isUserNotAllowSaveCookie()
    // -------------------------------------------------------------------------

    function isConsentGranted(config) {
        // restrictionMode OFF → opt-out model → always allowed
        if (!config.restrictionMode) {
            return true;
        }

        var raw = getCookieValue('user_allowed_save_cookie');
        if (!raw) {
            return false; // cookie absent → fail-safe
        }

        var parsed;
        try {
            parsed = JSON.parse(decodeURIComponent(raw));
        } catch (e) {
            return false; // parse error → fail-safe
        }

        if (typeof parsed !== 'object' || parsed === null) {
            return false;
        }

        var websiteId = String(config.websiteId);

        // Key must exist AND be truthy (mirrors PHP empty())
        if (!Object.prototype.hasOwnProperty.call(parsed, websiteId)) {
            return false; // key absent → not consented
        }

        var val = parsed[websiteId];
        // PHP empty(): 0, "0", "", false, null, [] → falsy
        return !!val && val !== '0' && val !== '';
    }

    // -------------------------------------------------------------------------
    // Cookie reader
    // -------------------------------------------------------------------------

    function getCookieValue(name) {
        var match = document.cookie.match(
            new RegExp('(?:^|;\\s*)' + name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '=([^;]*)')
        );
        return match ? match[1] : null;
    }

    // -------------------------------------------------------------------------
    // Pixel injector (idempotent)
    // -------------------------------------------------------------------------

    function injectPixel(scriptUrl) {
        if (document.getElementById(MCJS_SCRIPT_ID)) {
            return; // already injected
        }
        var s = document.createElement('script');
        s.id    = MCJS_SCRIPT_ID;
        s.src   = scriptUrl;
        s.async = true;
        (document.head || document.documentElement).appendChild(s);
    }

    // -------------------------------------------------------------------------
    // SDK start without Mailchimp's inline script (see the header)
    // -------------------------------------------------------------------------

    function getPixel() {
        return (window.$mcSite && window.$mcSite.pixel) || null;
    }

    // Started, or at least assigned, by Mailchimp's own script or anyone else.
    // A getter that throws counts as assigned, so we stay out of the way.
    function isStartedOrAssigned(pixel) {
        if (pixel.installed === true) {
            return true;
        }
        try {
            return !!pixel.api;
        } catch (e) {
            return true;
        }
    }

    function hasApiSetter(pixel) {
        try {
            var d = Object.getOwnPropertyDescriptor(pixel, 'api');
            return !!(d && typeof d.set === 'function');
        } catch (e) {
            return false;
        }
    }

    // Only from values that pass strict validation; '' means import nothing.
    function buildSdkUrl(settings) {
        if (!settings || settings.domain !== SDK_HOST) {
            return '';
        }
        if (typeof settings.version !== 'string' || !SDK_VERSION_RE.test(settings.version)) {
            return '';
        }
        return 'https://' + SDK_HOST + '/assets/pixel-reporting-sdk/' + settings.version + '/pixel-reporting-sdk.js';
    }

    // The SDK, already started on an object that has since been replaced, is
    // handed to the live object without starting it a second time: the same
    // end state the setter leaves (api set, installed true).
    function adoptSdk(pixel, startedOn) {
        var sdk;
        try {
            sdk = startedOn.api;
        } catch (e) {
            return;
        }
        if (!sdk) {
            return;
        }
        try {
            Object.defineProperty(pixel, 'api', { value: sdk, writable: true, configurable: true });
            pixel.installed = true;
        } catch (e) {}
    }

    function startSdk() {
        var attempts = 0;
        var timer = null;
        var watched = null;      // the live object whose setter is being timed
        var setterSeenAt = 0;
        var startedOn = null;    // the last object seen started: its api is the SDK
        var importing = false;
        var importFailed = false;

        var importSdk = function (url) {
            var pending;
            importing = true;
            try {
                // A dynamic import is allowed in a classic script, and the
                // policy allows the SDK host.
                pending = import(url);
            } catch (e) {
                importing = false;
                importFailed = true;
                return;
            }
            Promise.resolve(pending).then(function (module) {
                importing = false;
                // Whatever is live now, not the object that started the import.
                var live = getPixel();
                if (!module || !module.default || !live || isStartedOrAssigned(live) || !hasApiSetter(live)) {
                    return;
                }
                live.api = module.default;
            }).catch(function () {
                importing = false;
                importFailed = true;
            });
        };

        // Keeps watching for the whole bounded window, even once started: a
        // later run of the site script would replace the started object, and
        // the new one is then given the same SDK. Each check is a few property
        // reads. True only when there is nothing this page can start.
        var check = function () {
            var pixel = getPixel();
            if (!pixel) {
                return false;
            }
            if (isStartedOrAssigned(pixel)) {
                if (pixel.installed === true) {
                    startedOn = pixel;
                }
                return false;
            }
            if (!hasApiSetter(pixel)) {
                return false; // no consent yet, or a new object not set up yet
            }
            if (pixel !== watched) {
                // A new object: Mailchimp's inline script gets its grace period.
                watched = pixel;
                setterSeenAt = Date.now();
                return false;
            }
            if (Date.now() - setterSeenAt < INLINE_GRACE_MS) {
                return false;
            }
            if (startedOn && startedOn !== pixel) {
                adoptSdk(pixel, startedOn);
                return false;
            }
            if (!importing && !importFailed) {
                var url = buildSdkUrl(pixel.settings);
                if (url === '') {
                    return true;
                }
                importSdk(url);
            }
            return false;
        };

        try {
            if (check()) {
                return;
            }
        } catch (e) {
            return;
        }
        timer = setInterval(function () {
            attempts++;
            try {
                if (check() || attempts >= SETTER_POLL_MAX_ATTEMPTS) {
                    clearInterval(timer);
                }
            } catch (e) {
                clearInterval(timer);
            }
        }, SETTER_POLL_INTERVAL_MS);
    }

    // The loader file can render twice on one page (a Luma layout and its
    // Hyvä twin); only the first copy starts anything.
    function claimForPage(key) {
        try {
            var ns = window.EbizmartsMcPixel = window.EbizmartsMcPixel || {};
            ns.pageClaims = ns.pageClaims || {};
            if (ns.pageClaims[key]) {
                return false;
            }
            ns.pageClaims[key] = true;
            return true;
        } catch (e) {
            return true;
        }
    }

    function injectAndStart(scriptUrl) {
        if (config.autotrack === false) {
            window.disable_mailchimp_pixel_autotrack = true;
        }
        injectPixel(scriptUrl);
        if (startsSdk && claimForPage('sdk-start')) {
            startSdk();
        }
    }

    // -------------------------------------------------------------------------
    // Main
    // -------------------------------------------------------------------------

    var config = readConfig(CONFIG_ISLAND_ID);
    var startsSdk = !!config;
    if (!config) {
        config = readConfig(SITE_ISLAND_ID);
    }
    if (!config || !config.scriptUrl) {
        return; // neither the Pixel nor the connected site script waits here
    }

    if (isConsentGranted(config)) {
        injectAndStart(config.scriptUrl);
        return;
    }

    // Late-consent poll: covers CMPs that set the cookie without a page reload
    var attempts  = 0;
    var pollTimer = setInterval(function () {
        attempts++;
        if (isConsentGranted(config)) {
            clearInterval(pollTimer);
            injectAndStart(config.scriptUrl);
        } else if (attempts >= POLL_MAX_ATTEMPTS) {
            clearInterval(pollTimer);
        }
    }, POLL_INTERVAL_MS);

}());
