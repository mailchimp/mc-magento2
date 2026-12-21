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

namespace Ebizmarts\MailChimp\Model\Edge;

use Ebizmarts\MailChimp\Helper\Data as MailChimpHelper;
use Ebizmarts\MailChimp\Model\ServiceStatus;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Hourly status report to the ebizmarts service: register once, then ping forever.
 *
 * Additive by design. Nothing here touches the existing registration to
 * users-mc4mage.
 */
class Beacon
{
    /**
     * The account block rides two pings a day, twelve hours apart. The slot is
     * derived from the store identity rather than persisted, so there is no
     * "last refresh" timestamp to write on every tick.
     */
    const ACCOUNT_BLOCK_PERIOD_HOURS = 12;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var MailChimpHelper
     */
    private $helper;

    /**
     * @var Client
     */
    private $client;

    /**
     * @var LivenessSignals
     */
    private $signals;

    /**
     * @var ConfigSnapshot
     */
    private $config;

    /**
     * @var NotificationDelivery
     */
    private $notifications;

    /**
     * @var ProductMetadataInterface
     */
    private $productMetadata;

    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @var ServiceStatus
     */
    private $serviceStatus;

    /**
     * @var PixelEventReport
     */
    private $pixelEvents;

    /**
     * @var bool the cron slot has been settled for this process
     */
    private $slotClaimed = false;

    /**
     * @var bool a config value was written and the cache still shows the old one
     */
    private $configDirty = false;

    /**
     * @param StoreManagerInterface    $storeManager
     * @param MailChimpHelper          $helper
     * @param Client                   $client
     * @param LivenessSignals          $signals
     * @param NotificationDelivery     $notifications
     * @param ProductMetadataInterface $productMetadata
     * @param ScopeConfigInterface     $scopeConfig
     * @param ServiceStatus|null       $serviceStatus
     * @param PixelEventReport|null    $pixelEvents
     */
    public function __construct(
        StoreManagerInterface $storeManager,
        MailChimpHelper $helper,
        Client $client,
        LivenessSignals $signals,
        ConfigSnapshot $config,
        NotificationDelivery $notifications,
        ProductMetadataInterface $productMetadata,
        ScopeConfigInterface $scopeConfig,
        ?ServiceStatus $serviceStatus = null,
        ?PixelEventReport $pixelEvents = null
    ) {
        $this->storeManager    = $storeManager;
        $this->helper          = $helper;
        $this->client          = $client;
        $this->signals         = $signals;
        $this->config          = $config;
        $this->notifications   = $notifications;
        $this->productMetadata = $productMetadata;
        $this->scopeConfig     = $scopeConfig;
        $this->serviceStatus   = $serviceStatus
            ?: \Magento\Framework\App\ObjectManager::getInstance()->get(ServiceStatus::class);
        $this->pixelEvents     = $pixelEvents
            ?: \Magento\Framework\App\ObjectManager::getInstance()->get(PixelEventReport::class);
    }

    /**
     * One tick: every store view that has an API key and an active extension.
     *
     * A failure on one store view never aborts the loop.
     *
     * @return void
     */
    public function execute()
    {
        try {
            $this->purgePixelEvents();
            foreach ($this->storeManager->getStores() as $store) {
                $storeId = (int)$store->getId();

                try {
                    if (!$this->helper->isMailChimpEnabled($storeId) || !$this->helper->getApiKey($storeId)) {
                        continue;
                    }

                    $this->processStore($storeId, (string)$store->getBaseUrl());
                } catch (\Throwable $e) {
                    $this->helper->log('Edge beacon failed for store ' . $storeId . ': ' . $e->getMessage());
                }
            }
        } finally {
            // One refresh for the whole run rather than one per value written.
            // A flush re-reads the entire config and then serialises and
            // encrypts every scope under a lock, so its cost grows with the
            // number of store views; flushing per write would make a token
            // expiry across N views pay that N times over. Nothing above reads
            // back what it wrote, so deferring to here changes no behaviour.
            //
            // In `finally` because the deferred writes are already in the
            // database. Anything that leaves this method without flushing —
            // and something reaching here uncaught is exactly that case —
            // would leave a cleared token stored while the config cache keeps
            // serving the old one, until something unrelated happens to flush.
            if ($this->configDirty) {
                $this->helper->flushConfigCache();
                $this->configDirty = false;
            }
        }
    }

    /**
     * Register when there is no token, then ping regardless.
     *
     * @param  int    $storeId
     * @param  string $storeUrl
     * @return void
     */
    /**
     * Yesterday's Pixel event counts, or nothing. A failure to read them must
     * never cost the store view its status report.
     *
     * @param  int $storeId
     * @return array
     */
    private function pixelEventFields($storeId)
    {
        try {
            $fields = $this->pixelEvents->forStore($storeId);

            return is_array($fields) ? $fields : [];
        } catch (\Throwable $e) {
            $this->helper->log('Edge beacon could not read the Pixel event counts for store ' . $storeId
                . ': ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Once per run, for every store view.
     *
     * @return void
     */
    private function purgePixelEvents()
    {
        try {
            $this->pixelEvents->purge();
        } catch (\Throwable $e) {
            $this->helper->log('Edge beacon could not purge old Pixel event counts: ' . $e->getMessage());
        }
    }

    private function processStore($storeId, $storeUrl)
    {
        $token = (string)$this->helper->getConfigValue(MailChimpHelper::XML_EDGE_TOKEN, $storeId);

        if ($token === '') {
            if ($this->serviceStatus->isPaused($storeId)) {
                // Registering needs the account, and a paused store cannot ask
                // Mailchimp for it. The library's own status check still
                // reaches the service (see Cron\Ecommerce).
                return;
            }
            $token = $this->register($storeId, $storeUrl);
            if ($token === null) {
                // Nothing written. The remote upsert is idempotent, so the next
                // hourly tick simply tries again.
                return;
            }
        }

        $this->ping($storeId, $storeUrl, $token);
    }

    /**
     * Register the store view and store the token it returns.
     *
     * The account fields cost one GET / against Mailchimp, and only here.
     *
     * @param  int    $storeId
     * @param  string $storeUrl
     * @return string|null
     */
    private function register($storeId, $storeUrl)
    {
        $account = $this->accountBlock($storeId);
        if ($account === null) {
            // Without the account we have no identity to register under.
            return null;
        }

        $body = array_merge(
            ['store_url' => $storeUrl],
            $account,
            $this->versionBlock()
        );

        $response = $this->client->register($body);
        if (!$response->isOk()) {
            return null;
        }

        $data  = $response->getData();
        $token = isset($data['token']) ? (string)$data['token'] : '';
        if ($token === '') {
            $this->helper->log('Edge beacon registered store ' . $storeId . ' but no token came back');
            return null;
        }

        $this->helper->saveConfigValueWithoutCacheFlush(
            MailChimpHelper::XML_EDGE_TOKEN,
            $token,
            $storeId,
            ScopeInterface::SCOPE_STORES
        );
        $this->configDirty = true;

        $this->claimBeaconSlot(isset($account['account_id']) ? (string)$account['account_id'] : '', $storeUrl);

        return $token;
    }

    /**
     * Send the status report and act on the reply.
     *
     * @param  int    $storeId
     * @param  string $storeUrl
     * @param  string $token
     * @return void
     */
    private function ping($storeId, $storeUrl, $token)
    {
        $body = array_merge(
            ['store_url' => $storeUrl],
            $this->versionBlock(),
            $this->statusIdentity($storeId),
            $this->signals->forStore($storeId),
            $this->config->forStore($storeId),
            $this->pixelEventFields($storeId)
        );

        // Two-step ack, opportunistic: the service acknowledges each uid
        // included in the ping. `read[]` is deliberately
        // never sent - we can prove a message reached the inbox, not that the
        // merchant opened it.
        $pendingAcks = $this->pendingAcks($storeId);
        if (!empty($pendingAcks)) {
            $body['received'] = $pendingAcks;
        }

        if ($this->shouldSendAccountBlock($storeId, $storeUrl) && !$this->serviceStatus->isPaused($storeId)) {
            // Deliberately outside any try that wraps the ping itself: a
            // Mailchimp outage must not make every installation look dead.
            $account = $this->accountBlock($storeId);
            if ($account !== null) {
                // Top level, not nested: the receiving side reads these as
                // first-class keys and drops anything it does not recognise, so
                // an `account` wrapper would be accepted with a 200 and thrown
                // away. Same shape the register already sends.
                $body = array_merge($body, $account);
            }
        }

        $response = $this->client->ping($token, $body);

        if ($response->isUnauthorized()) {
            // The only condition that clears the token. Next tick re-registers.
            $this->helper->saveConfigValueWithoutCacheFlush(
                MailChimpHelper::XML_EDGE_TOKEN,
                '',
                $storeId,
                ScopeInterface::SCOPE_STORES
            );
            $this->configDirty = true;
            return;
        }

        if ($response->isRateLimited() || !$response->isOk()) {
            // Token untouched, and the acks stay queued: a ping that never
            // landed has not confirmed anything.
            return;
        }

        // Cleared only once the service has actually seen them, and before the
        // pull below can queue a fresh batch.
        if (!empty($pendingAcks)) {
            $this->helper->saveConfigValueWithoutCacheFlush(
                MailChimpHelper::XML_EDGE_DELIVERY_UID,
                '',
                $storeId,
                ScopeInterface::SCOPE_STORES
            );
            $this->configDirty = true;
        }

        $this->applyControl($storeId, $response->getData());

        // The acks just sent are gone as far as the service is concerned, so
        // nothing is still pending. Passed in rather than re-read: see
        // NotificationDelivery::rememberForAck.
        $this->notifications->handle($storeId, $token, $response->getData(), []);
    }

    /**
     * What the service needs to return a service status for this store's API
     * key, and the status the library has stored for it now.
     *
     * The ping's own identity is a hash of account and store, which the service
     * cannot map to the library's installation id (a hash of the API key), so
     * a ping that does not send it gets no status. Sent only when the library
     * can act on one.
     *
     * @param  int $storeId
     * @return array install_id, lib_version, dc, and svc_state, svc_ref,
     *               svc_code, svc_since when the library can honour a status
     */
    private function statusIdentity($storeId)
    {
        if (!method_exists(\Mailchimp::class, 'applyControl')
            || !method_exists(\Mailchimp_Telemetry::class, 'installId')
        ) {
            return [];
        }

        try {
            $apiKey = (string)$this->helper->getApiKey($storeId);
        } catch (\Throwable $e) {
            return [];
        }
        if ($apiKey === '') {
            return [];
        }

        $identity = ['install_id' => \Mailchimp_Telemetry::installId($apiKey)];

        if (method_exists(\Mailchimp_Telemetry::class, 'libVersion')) {
            $libVersion = (string)\Mailchimp_Telemetry::libVersion();
            if ($libVersion !== '') {
                $identity['lib_version'] = $libVersion;
            }
        }

        $dash = strrpos($apiKey, '-');
        if ($dash !== false && method_exists(\Mailchimp_Telemetry::class, 'validDc')) {
            $dc = \Mailchimp_Telemetry::validDc(substr($apiKey, $dash + 1));
            if ($dc !== null) {
                $identity['dc'] = $dc;
            }
        }

        $report = $this->serviceStatus->report($storeId);

        return is_array($report) ? array_merge($identity, $report) : $identity;
    }

    /**
     * Hand a service status from the ping reply to the library, which
     * verifies it. The module never verifies or stores it itself.
     *
     * @param  int   $storeId
     * @param  array $data the ping reply
     * @return void
     */
    private function applyControl($storeId, array $data)
    {
        if (!isset($data['control']) || !is_array($data['control'])) {
            return;
        }

        try {
            $api = $this->helper->getApi($storeId);
            if (method_exists($api, 'applyControl')) {
                $api->applyControl($data['control']);
            }
        } catch (\Throwable $e) {
            $this->helper->log(
                'Could not hand the service status to the library for store ' . $storeId . ': ' . $e->getMessage()
            );
        }
        // Later store views with the same key in this run must see what was
        // just applied, not what was read before it.
        $this->serviceStatus->reset();
    }

    /**
     * Whether the account owner's name and address may travel with a report.
     *
     * Only an explicit no counts as a refusal. An absent value means the
     * question has never been answered on this installation — which is what an
     * upgrade from a version that predates the switch looks like — and that is
     * not the same as declining. config.xml supplies the default, so in
     * practice the absent case only arises if configuration cannot be read at
     * all, and failing open there matches how the API library reads the very
     * same path.
     *
     * @param  int $storeId
     * @return bool
     */
    private function contactAllowed($storeId)
    {
        $value = $this->helper->getConfigValue(MailChimpHelper::XML_TELEMETRY_SHARE_CONTACT, $storeId);

        if ($value === null || $value === '') {
            return true;
        }

        return (bool)$value;
    }

    /**
     * Delivery uids waiting to be acknowledged, queued by the last pull.
     *
     * @param  int $storeId
     * @return array
     */
    private function pendingAcks($storeId)
    {
        $pending = (string)$this->helper->getConfigValue(MailChimpHelper::XML_EDGE_DELIVERY_UID, $storeId);
        if ($pending === '') {
            return [];
        }

        return array_values(array_filter(explode(',', $pending)));
    }

    /**
     * The Mailchimp account block, or null when the call fails.
     *
     * @param  int $storeId
     * @return array|null
     */
    private function accountBlock($storeId)
    {
        try {
            $api  = $this->helper->getApi($storeId);
            $root = $api->root->info();
        } catch (\Throwable $e) {
            $this->helper->log('Edge beacon could not read the Mailchimp account: ' . $e->getMessage());
            return null;
        }

        if (!is_array($root)) {
            return null;
        }

        $fields = ['account_id', 'pricing_plan_type', 'total_subscribers'];

        // Everything that names or reaches the person behind the account is
        // sent only while the merchant allows it. The admin switch says it
        // leaves the owner's name and address out of these reports, and a
        // switch that is not obeyed is worse than no switch at all.
        //
        // account_name is in that list even though it is the account's name
        // rather than a field about a person. Accounts opened by a business
        // carry a company there, but accounts opened by an individual commonly
        // carry their name — and a field that may or may not name someone has
        // to be treated as though it does once they have asked us not to. The
        // API library reads the same switch and withholds the same value, so
        // gating it here is also what keeps one switch from meaning two things.
        //
        // account_id still travels, so reports remain countable and joinable
        // with the account opted out. What is lost is a human-readable name on
        // a dashboard, which is precisely what was declined.
        if ($this->contactAllowed($storeId)) {
            $fields = array_merge(
                $fields,
                ['account_name', 'email', 'first_name', 'last_name', 'username']
            );
        }

        $block = [];
        foreach ($fields as $field) {
            if (isset($root[$field])) {
                $block[$field] = $root[$field];
            }
        }

        return $block;
    }

    /**
     * Whether this tick is one of the store's two daily account slots.
     *
     * Derived from the store identity, so it needs no persisted state and a
     * given store always refreshes at the same two hours.
     *
     * @param  int    $storeId
     * @param  string $storeUrl
     * @return bool
     */
    private function shouldSendAccountBlock($storeId, $storeUrl)
    {
        // Sign-masked: crc32() returns a NEGATIVE int on 32-bit PHP builds, and a
        // negative slot can never equal an hour, so those installs would never
        // refresh their account data. Silent, and 32-bit builds still exist on
        // older shared hosting.
        $slot = (crc32($storeId . $storeUrl) & 0x7fffffff) % self::ACCOUNT_BLOCK_PERIOD_HOURS;
        $hour = (int)$this->helper->getGmtDate('G');

        return $hour % self::ACCOUNT_BLOCK_PERIOD_HOURS === $slot;
    }

    /**
     * Write the install's beacon minute, once.
     *
     * The stagger is per installation: one install, one slot, one write. The first
     * store view to register successfully claims it and later ones leave it
     * alone, so the value never flaps.
     *
     * It has to live in DEFAULT scope: Magento's scheduler reads config_path
     * with no store id (ProcessCronQueueObserver::getConfigSchedule), so a
     * value written per store view would never be seen and the job would sit
     * on its bootstrap minute forever, looking configured.
     *
     * @param  string $accountId
     * @param  string $storeUrl
     * @return void
     */
    private function claimBeaconSlot($accountId, $storeUrl)
    {
        // The read below cannot be trusted to see a write made earlier in this
        // same process: within one request the config a scope has already
        // loaded is refreshed only as a side effect of the cache-warming path,
        // which is skipped when the config cache type is disabled. On a fresh
        // multi-store-view install every view registers on the first tick, each
        // read returns empty, and each writes a different minute — the last one
        // winning, after N full config-cache flushes. This flag makes the claim
        // once per process regardless.
        if ($this->slotClaimed) {
            return;
        }

        $existing = $this->scopeConfig->getValue(MailChimpHelper::XML_EDGE_BEACON_CRON);
        if ($existing) {
            $this->slotClaimed = true;
            return;
        }

        // Concatenation, not addition: on PHP 8 "abc" + "def" is a TypeError,
        // and for all-numeric ids it would silently produce a different slot.
        // Sign-masked for the same reason as the slot above: a negative minute
        // writes an invalid cron expression, and the job then never runs at all.
        $minute = (crc32($accountId . $storeUrl) & 0x7fffffff) % 60;

        $this->helper->saveConfigValueWithoutCacheFlush(
            MailChimpHelper::XML_EDGE_BEACON_CRON,
            $minute . ' * * * *',
            0,
            'default'
        );

        $this->slotClaimed = true;
        $this->configDirty = true;
    }

    /**
     * Version facts, on both register and ping.
     *
     * @return array
     */
    private function versionBlock()
    {
        try {
            $moduleVersion = (string)$this->helper->getModuleVersion();
        } catch (\Throwable $e) {
            $moduleVersion = '';
        }

        // The key names are the service's, not ours: it projects the body onto a
        // closed whitelist and silently drops anything outside it. `module_version`
        // and `magento_version` are also the two it promotes to their own columns
        // and writes on EVERY ping, so a merchant upgrading mid-day shows up on the
        // next beacon rather than waiting for a profile change.
        return [
            'module_version'  => $moduleVersion,
            'magento_version' => (string)$this->productMetadata->getVersion(),
            'php_version'     => PHP_VERSION,
        ];
    }
}
