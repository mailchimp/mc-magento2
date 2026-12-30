<?php
/**
 * Ebizmarts_MailChimp Magento Component
 *
 * @category    Ebizmarts
 * @package     Ebizmarts_MailChimp
 * @author      Ebizmarts Team <info@ebizmarts.com>
 * @copyright   Ebizmarts (http://ebizmarts.com)
 * @license     http://opensource.org/licenses/osl-3.0.php  Open Software License (OSL 3.0)
 */

namespace Ebizmarts\MailChimp\Model\Service\Admin;

use Ebizmarts\MailChimp\Helper\Data as MailChimpHelper;
use Ebizmarts\MailChimp\Model\Service\Pixel\PixelStateWriter;
use Ebizmarts\MailChimp\Model\Service\Pixel\ProvisionResult;
use Magento\Framework\Exception\LocalizedException;

/**
 * Provisions the Mailchimp Pixel for a Magento store.
 *
 * Strategy (revised):
 *   The Mailchimp ecommerce store already has a connected site bound to it
 *   (visible via GET /ecommerce/stores/{id} → connected_site).  That site's
 *   script URL is what the browser loads (saved in mailchimp/general/mailchimpjsurl)
 *   and its ID is what the Pixel SDK reports in every tracking event.
 *   We must call enable-pixel on THAT site, not on a new one we create.
 *
 *   Flow:
 *   1. GET /ecommerce/stores/{mailchimpStoreId}
 *      → read connected_site.site_foreign_id, site_script.url, site_script.fragment
 *      If the store already has a bound connected site → use it (preferred path).
 *
 *   2. POST /connected-sites { foreign_id, domain }  (only when no bound site)
 *      → parse foreign_id + site_script.url from response.
 *      "Already exists" error → fall back to GET /connected-sites/{foreign_id}.
 *
 *   3. POST /connected-sites/{foreignId}/actions/enable-pixel
 *      Always called as long as foreignId is known.
 *
 *   4. Persist via PixelStateWriter (url → fragment → enabled_for_store=1).
 *      Skipped when no new scriptUrl was retrieved (keeps existing DB value),
 *      and when step 3 failed.
 *
 * Binding semantics (learned in production):
 *   A connected-site binds to a store only via the auto-nest on creation when
 *   the host is free. A standalone POST cannot bind store_id afterwards.
 *   => 1 host = 1 attributing pixel. A second store on the same host gets a
 *      dead pixel (storeId:0 / CUSTOM). Per-store attribution requires
 *      per-store hostnames.
 *
 * NOTE on API client:
 *   The ebizmarts/mailchimp-lib does not have a connectedSites sub-client.
 *   All calls go through $api->call($path, $params, $method) directly.
 */
class ConnectedSiteProvisioner
{
    /**
     * @var MailChimpHelper
     */
    private $helper;

    /**
     * @var PixelStateWriter
     */
    private $pixelStateWriter;

    /**
     * @param MailChimpHelper  $helper
     * @param PixelStateWriter $pixelStateWriter
     */
    public function __construct(
        MailChimpHelper $helper,
        PixelStateWriter $pixelStateWriter
    ) {
        $this->helper           = $helper;
        $this->pixelStateWriter = $pixelStateWriter;
    }

    /**
     * Provision the Pixel for the given Magento store.
     *
     * @param int    $storeId          Magento store ID
     * @param string $mailchimpStoreId Mailchimp ecommerce store ID
     * @param string $domain           Store domain (e.g. "example.com")
     * @param bool   $boundSiteOnly    The connection hook's mode: use only the
     *                                 site bound to the Mailchimp store.
     *                                 A merchant's own Yes passes false.
     * @param bool   $cleanCache       Clean the config cache after saving. The
     *                                 cron job passes false and cleans it once
     *                                 for the whole batch.
     * @return string  one of ProvisionResult: ENABLED when the script and the
     *                 toggle were saved, otherwise why they were not
     * @throws LocalizedException
     */
    public function provision(
        int $storeId,
        string $mailchimpStoreId,
        string $domain,
        bool $boundSiteOnly = false,
        bool $cleanCache = true
    ): string {
        $api = $this->helper->getApi($storeId);

        // ── Step 1: resolve foreignId, scriptUrl, fragment ───────────────────
        //
        // Preferred: use the connected site already bound to the ecommerce store.
        // Its foreign_id is what the Pixel SDK will report as mailchimpConnectedSiteId,
        // so enable-pixel MUST be called on that same site.

        $foreignId      = null;
        $scriptUrl      = null;
        $scriptFragment = '';

        [$foreignId, $scriptUrl, $scriptFragment, $lookupFailed] =
            $this->resolveFromEcommerceStore($api, $mailchimpStoreId, $storeId);

        // Fallback: create (or retrieve) a connected site manually.
        //
        // Not taken when the caller asked for the bound site only, and the
        // connection hook asks for exactly that. Per the binding semantics
        // above, a standalone site cannot bind store_id afterwards, so on a host
        // that already has an attributing site this fallback produces a pixel
        // that attributes to nothing. Reaching that by a merchant's own click is
        // one thing; reaching it automatically, for every second store view
        // connected on a shared host, is another.
        if (!$foreignId && !$boundSiteOnly) {
            [$foreignId, $scriptUrl] = $this->resolveFromConnectedSites($api, $mailchimpStoreId, $domain, $storeId);
        }

        if (!$foreignId) {
            if ($boundSiteOnly && $lookupFailed) {
                // The lookup itself failed, so whether the store has a site of
                // its own is unknown: not the shared-host case below. The error
                // was logged where it was caught. Nothing is written.
                $this->logWhyThePixelStaysOff(
                    $storeId,
                    'The API request to Mailchimp Store ' . $mailchimpStoreId
                    . ' failed in Magento Store View ' . $storeId
                    . '. Turning Pixel on manually on the configuration page will attempt the request again'
                );
                return ProvisionResult::LOOKUP_FAILED;
            }

            if ($boundSiteOnly) {
                // An expected outcome rather than a failure: the host already
                // has an attributing site. The Pixel stays off and nothing is
                // written, which leaves the toggle free of a value nobody chose.
                $this->logWhyThePixelStaysOff(
                    $storeId,
                    'ConnectedSiteProvisioner: no connected site bound to Mailchimp store '
                    . $mailchimpStoreId . ' for store ' . $storeId
                    . ' — leaving the Pixel off. One host attributes through one site.'
                );
                return ProvisionResult::NO_BOUND_SITE;
            }

            throw new LocalizedException(
                __('Unable to determine connected site for store %1.', $storeId)
            );
        }

        // ── Step 2: enable pixel ──────────────────────────────────────────────
        //
        // Must be called on the SAME foreignId the SDK reports, otherwise the
        // /pixel/v1/track endpoint returns 400 Invalid request data.
        try {
            $api->call('/connected-sites/' . $foreignId . '/actions/enable-pixel', [], \Mailchimp::POST);
        } catch (\Mailchimp_Error | \Mailchimp_HttpError $e) {
            $this->helper->log('ConnectedSiteProvisioner: enable-pixel failed: ' . $e->getMessage(), $storeId);

            // Save nothing, whoever asked. Saving the script would leave a
            // Pixel Mailchimp never turned on looking on, and nothing would
            // retry it: a later save provisions only a store view with no
            // script saved (ConfigObserver::provisionPixelIfNeeded()).
            //
            // On the connection hook the toggle then stays No, and the
            // merchant's own Yes calls enable-pixel again. After the merchant's
            // own Yes the toggle keeps that Yes with no script, so every later
            // save of the Mailchimp section calls it again.
            $this->logWhyThePixelStaysOff(
                $storeId,
                'ConnectedSiteProvisioner: leaving the Pixel off for store ' . $storeId
                . ' because enable-pixel failed. '
                . ($boundSiteOnly
                    ? 'Turning it on in the admin will try again.'
                    : 'Saving the Mailchimp configuration again will try again.')
            );
            return ProvisionResult::ENABLE_FAILED;
        }

        // ── Step 3: persist ───────────────────────────────────────────────────
        // If the API did not return a URL directly, try to extract it from the
        // fragment (e.g. src="https://chimpstatic.com/...").
        if (!$scriptUrl && $scriptFragment) {
            if (preg_match('/src=["\']([^"\']+)["\']/', $scriptFragment, $m)) {
                $scriptUrl = $m[1];
                $this->helper->log('ConnectedSiteProvisioner: script_url extracted from fragment: ' . $scriptUrl, $storeId);
            }
        }

        if (!$scriptUrl) {
            $this->logWhyThePixelStaysOff(
                $storeId,
                'ConnectedSiteProvisioner: no script_url for store ' . $storeId .
                ' — keeping existing DB value. enable-pixel was still called.'
            );
            return ProvisionResult::NO_SCRIPT_URL;
        }

        // If fragment was not obtained from the ecommerce store, try the connected site directly.
        if (!$scriptFragment) {
            try {
                $site           = $api->call('/connected-sites/' . $foreignId, [], \Mailchimp::GET);
                $scriptFragment = $site['site_script']['fragment'] ?? '';
            } catch (\Mailchimp_Error | \Mailchimp_HttpError $e) {
                $this->helper->log(
                    'ConnectedSiteProvisioner: GET /connected-sites fragment fallback failed: ' . $e->getMessage(),
                    $storeId
                );
            }
        }

        $this->pixelStateWriter->enable($storeId, $scriptUrl, $scriptFragment, $cleanCache);

        return ProvisionResult::ENABLED;
    }

    /**
     * Try to read the connected site already bound to the Mailchimp ecommerce store.
     *
     * Returns [foreignId, scriptUrl, fragment, false] when the store has one,
     * [null, null, '', false] when the store has none, and [null, null, '', true]
     * when the request failed, so the caller can tell the two apart.
     *
     * @param object $api
     * @param string $mailchimpStoreId
     * @param int    $storeId          Magento store view, for the log
     * @return array{0: string|null, 1: string|null, 2: string, 3: bool}
     */
    private function resolveFromEcommerceStore($api, string $mailchimpStoreId, int $storeId): array
    {
        try {
            $storeData = $api->ecommerce->stores->get($mailchimpStoreId);
            $foreignId = $storeData['connected_site']['site_foreign_id'] ?? null;
            $scriptUrl = $storeData['connected_site']['site_script']['url'] ?? null;
            $fragment  = $storeData['connected_site']['site_script']['fragment'] ?? '';

            if ($foreignId) {
                return [$foreignId, $scriptUrl, $fragment, false];
            }
        } catch (\Mailchimp_Error | \Mailchimp_HttpError $e) {
            $this->helper->log('ConnectedSiteProvisioner: GET /ecommerce/stores failed: ' . $e->getMessage(), $storeId);

            return [null, null, '', true];
        }

        return [null, null, '', false];
    }

    /**
     * Create (or retrieve) a connected site via the /connected-sites endpoint.
     *
     * Returns [foreignId, scriptUrl] or [null, null] when unavailable.
     *
     * @param object $api
     * @param string $mailchimpStoreId
     * @param string $domain
     * @param int    $storeId          Magento store view, for the log
     * @return array{0: string|null, 1: string|null}
     */
    private function resolveFromConnectedSites($api, string $mailchimpStoreId, string $domain, int $storeId): array
    {
        $foreignId = null;
        $scriptUrl = null;

        try {
            $response  = $api->call('/connected-sites', [
                'foreign_id' => $mailchimpStoreId,
                'domain'     => $domain,
            ], \Mailchimp::POST);
            $foreignId = $response['foreign_id'] ?? null;
            $scriptUrl = $response['site_script']['url'] ?? null;
        } catch (\Mailchimp_Error | \Mailchimp_HttpError $e) {
            $this->helper->log('ConnectedSiteProvisioner: POST /connected-sites failed: ' . $e->getMessage(), $storeId);
        }

        // POST failed (e.g. "already exists") — use mailchimpStoreId as foreign_id
        // since that is what we passed on creation.
        if (!$foreignId) {
            $foreignId = $mailchimpStoreId;
        }

        if (!$scriptUrl) {
            try {
                $site      = $api->call('/connected-sites/' . $foreignId, [], \Mailchimp::GET);
                $scriptUrl = $site['site_script']['url'] ?? null;
            } catch (\Mailchimp_Error | \Mailchimp_HttpError $e) {
                $this->helper->log(
                    'ConnectedSiteProvisioner: GET /connected-sites/' . $foreignId . ' failed: ' . $e->getMessage(),
                    $storeId
                );
            }
        }

        return [$foreignId ?: null, $scriptUrl];
    }

    /**
     * Log why a store view is left with the Pixel off, where it will be read.
     *
     * The module's own log is off by default ("Enable log"), so on most
     * installs it alone records nothing. These lines also go to Magento's
     * system log, which is always written, and carry the store view so the
     * module's flag is read for the store view concerned rather than for the
     * admin request's own scope.
     *
     * @param int    $storeId
     * @param string $message
     * @return void
     */
    private function logWhyThePixelStaysOff(int $storeId, string $message): void
    {
        $this->helper->log($message, $storeId);

        $logger = $this->helper->getLogger();
        if ($logger) {
            $logger->warning($message);
        }
    }
}
