<?php
/**
 * mc-magento2 Magento Component
 *
 * @category Ebizmarts
 * @package mc-magento2
 * @author Ebizmarts Team <info@ebizmarts.com>
 * @copyright Ebizmarts (http://ebizmarts.com)
 * @license     http://opensource.org/licenses/osl-3.0.php  Open Software License (OSL 3.0)
 * @date: 5/23/17 12:22 PM
 * @file: ConfigObserver.php
 */

namespace Ebizmarts\MailChimp\Observer;

use Ebizmarts\MailChimp\Model\Service\Admin\ConnectedSiteProvisioner;
use Ebizmarts\MailChimp\Model\Service\Pixel\NewConnectionQueue;
use Ebizmarts\MailChimp\Model\Service\Pixel\ProvisionMarks;
use Ebizmarts\MailChimp\Model\Service\Pixel\ProvisionResult;
use Ebizmarts\MailChimp\Model\Service\Pixel\TurnedOffQueue;
use Ebizmarts\MailChimp\Model\Service\Pixel\TurnOff;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Event\Observer as EventObserver;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\UrlInterface;

class ConfigObserver implements ObserverInterface
{
    /**
     * @var \Magento\Store\Model\StoreManager
     */
    protected $_storeManager;
    /**
     * @var \Ebizmarts\MailChimp\Helper\Data
     */
    protected $_helper;
    /**
     * @var \Magento\Framework\Registry
     */
    protected $_registry;
    /**
     * @var ConnectedSiteProvisioner
     */
    private $connectedSiteProvisioner;
    /**
     * @var ReinitableConfigInterface
     */
    private $reinitableConfig;
    /**
     * @var NewConnectionQueue
     */
    private $newConnectionQueue;
    /**
     * @var ManagerInterface|null
     */
    private $messageManager;
    /**
     * @var TurnedOffQueue|null
     */
    private $turnedOffQueue;
    /**
     * @var TurnOff|null
     */
    private $turnOff;
    /**
     * @var ProvisionMarks|null
     */
    private $provisionMarks;

    /**
     * ConfigObserver constructor.
     * @param \Magento\Store\Model\StoreManager $storeManager
     * @param \Magento\Framework\Registry $registry
     * @param \Ebizmarts\MailChimp\Helper\Data $helper
     * @param ConnectedSiteProvisioner $connectedSiteProvisioner
     * @param ReinitableConfigInterface $reinitableConfig
     * @param NewConnectionQueue $newConnectionQueue
     * @param ManagerInterface|null $messageManager
     * @param TurnedOffQueue|null $turnedOffQueue
     * @param TurnOff|null $turnOff
     * @param ProvisionMarks|null $provisionMarks
     */
    public function __construct(
        \Magento\Store\Model\StoreManager $storeManager,
        \Magento\Framework\Registry $registry,
        \Ebizmarts\MailChimp\Helper\Data $helper,
        ConnectedSiteProvisioner $connectedSiteProvisioner,
        ReinitableConfigInterface $reinitableConfig,
        NewConnectionQueue $newConnectionQueue,
        ?ManagerInterface $messageManager = null,
        ?TurnedOffQueue $turnedOffQueue = null,
        ?TurnOff $turnOff = null,
        ?ProvisionMarks $provisionMarks = null
    ) {
        $this->_helper                  = $helper;
        $this->_storeManager            = $storeManager;
        $this->_registry                = $registry;
        $this->connectedSiteProvisioner = $connectedSiteProvisioner;
        $this->reinitableConfig         = $reinitableConfig;
        $this->newConnectionQueue       = $newConnectionQueue;
        $this->messageManager           = $messageManager;
        $this->turnedOffQueue           = $turnedOffQueue;
        $this->turnOff                  = $turnOff;
        $this->provisionMarks           = $provisionMarks;
    }

    public function execute(EventObserver $observer)
    {
        $oldListId  = $this->_registry->registry('oldListId');
        $apiKey     = $this->_registry->registry('apiKey');
        $mustDelete = true;

        foreach ($this->_storeManager->getStores() as $storeId => $val) {
            $listId = $this->_helper->getConfigValue(\Ebizmarts\MailChimp\Helper\Data::XML_PATH_LIST, $storeId);
            if ($listId == $oldListId) {
                $mustDelete = false;
            }
        }
        if ($mustDelete) {
            $this->_helper->deleteWebHook($apiKey, $oldListId);
        }

        $this->_registry->unregister('oldListId');
        $this->_registry->unregister('apiKey');

        $this->provisionPixelIfNeeded();
        // After the pass above, not before it. That pass re-reads the config,
        // so a store view enabled here first would be in front of it in this
        // same request -- and if Mailchimp returned no fragment, provisioned a
        // second time, without the bound-site-only rule.
        $this->provisionNewConnections();
        $this->turnOffInMailchimp();
    }

    /**
     * Tell Mailchimp about the store views this save set to No.
     *
     * PixelEnabled::afterSave() queues them, for the reason given on
     * provisionNewConnections(). TurnOff turns Mailchimp's side off only when
     * no store view sharing the Mailchimp store says Yes; the admin is told
     * when it stays on for others, or when Mailchimp could not be reached. In
     * both cases the store view's own pages send nothing.
     *
     * A failure never fails the save.
     *
     * @return void
     */
    private function turnOffInMailchimp(): void
    {
        $queue = $this->turnedOffQueue ?? ObjectManager::getInstance()->get(TurnedOffQueue::class);
        $storeIds = $queue->drain();
        if (!$storeIds) {
            return;
        }
        $turnOff = $this->turnOff ?? ObjectManager::getInstance()->get(TurnOff::class);

        foreach ($storeIds as $storeId) {
            try {
                [$result, $sayingYes] = $turnOff->turnOff((int)$storeId);
            } catch (\Throwable $e) {
                $this->logProvisioningFailure(
                    (int)$storeId,
                    'ConfigObserver: could not turn the Pixel off for store ' . $storeId . ': ' . $e->getMessage()
                );
                continue;
            }

            if ($result === TurnOff::KEPT_FOR) {
                $this->messageManager()->addNoticeMessage(__(
                    // phpcs:ignore Generic.Files.LineLength.TooLong
                    'The Pixel is off for the store view %1, which sends no Pixel events. Mailchimp keeps it on for the store views that share its Mailchimp store and say Yes: %2.',
                    $this->storeViewName((int)$storeId),
                    implode(', ', array_map([$this, 'storeViewName'], $sayingYes))
                ));
            } elseif ($result === TurnOff::FAILED) {
                $this->messageManager()->addWarningMessage(__(
                    'Mailchimp could not turn the Pixel off for the store view %1. Its pages send no Pixel events.',
                    $this->storeViewName((int)$storeId)
                ));
            }
        }
    }

    /**
     * @param  int $storeId
     * @return string
     */
    private function storeViewName(int $storeId): string
    {
        try {
            return (string)$this->_storeManager->getStore($storeId)->getName();
        } catch (\Exception $e) {
            return (string)$storeId;
        }
    }

    /**
     * Turn the Pixel on for the store views this save connected.
     *
     * MonkeyStore::afterSave() decides which store views qualify -- covered by
     * the scope the Mailchimp store was saved at, not connected before the
     * save, with no Pixel value chosen yet -- and queues them, because it runs
     * before the configuration is re-initialised and would provision with the
     * values from before the save. This runs on
     * the event Magento dispatches after the commit and the re-init, so the API
     * key, the Mailchimp store and the active flag read here are the ones the
     * merchant just saved.
     *
     * Only the connected site bound to the Mailchimp store is used: a
     * standalone one cannot attribute to the store, so on a host that already
     * has an attributing site the Pixel stays off and the provisioner logs why.
     *
     * A failure is logged and never fails the save. The merchant can still
     * turn the Pixel on by hand, which provisions again.
     *
     * @return void
     */
    private function provisionNewConnections(): void
    {
        foreach ($this->newConnectionQueue->drain() as $storeId) {
            try {
                // Checked again against the committed configuration. The queue
                // was filled before the save was known to have stuck, and a
                // save at default or website scope queues every store view it
                // covers -- including any that keep their own store or their
                // own active flag, and so are still not connected.
                if (!$this->_helper->isStoreConnected($storeId)) {
                    continue;
                }

                $mailchimpStoreId = (string)$this->_helper->getConfigValue(
                    \Ebizmarts\MailChimp\Helper\Data::XML_MAILCHIMP_STORE,
                    $storeId
                );
                $baseUrl = $this->_storeManager->getStore($storeId)->getBaseUrl(UrlInterface::URL_TYPE_WEB);

                $this->connectedSiteProvisioner->provision(
                    (int)$storeId,
                    $mailchimpStoreId,
                    (string)parse_url($baseUrl, PHP_URL_HOST),
                    true
                );
            } catch (\Throwable $e) {
                // Deliberately \Throwable and deliberately swallowed: the
                // store is connected by now, and a Mailchimp outage, a revoked
                // key or an error anywhere in the provisioner must not turn
                // that save into an error page.
                $message = 'ConfigObserver: could not provision the Pixel for newly connected store '
                    . $storeId . ': ' . $e->getMessage();
                $this->logProvisioningFailure((int)$storeId, $message);
            }
        }
    }

    /**
     * For each store where the pixel toggle was just enabled but the script
     * fragment has not yet been saved, call the provisioner to retrieve the
     * script URL/fragment from Mailchimp and persist them.
     */
    private function provisionPixelIfNeeded(): void
    {
        // Reinitialize config so we read the values the admin just saved.
        $this->reinitableConfig->reinit();

        foreach ($this->_storeManager->getStores() as $storeId => $store) {
            $mailchimpStoreId = $this->_helper->getConfigValue(
                \Ebizmarts\MailChimp\Helper\Data::XML_MAILCHIMP_STORE,
                $storeId
            );

            if (!$mailchimpStoreId) {
                continue;
            }

            $pixelEnabled = $this->_helper->getConfigValue(
                \Ebizmarts\MailChimp\Helper\Data::XML_PIXEL_ENABLED_FOR_STORE,
                $storeId
            );

            if (!$pixelEnabled) {
                continue;
            }

            $scriptFragment = $this->_helper->getConfigValue(
                \Ebizmarts\MailChimp\Helper\Data::XML_PIXEL_SCRIPT_FRAGMENT,
                $storeId
            );
            $scriptUrl = $this->_helper->getConfigValue(
                \Ebizmarts\MailChimp\Helper\Data::XML_PIXEL_SCRIPT_URL,
                $storeId
            );

            // Skip only when fully provisioned (both fragment and URL are saved).
            if ($scriptFragment && $scriptUrl) {
                continue;
            }

            $baseUrl = $store->getBaseUrl(UrlInterface::URL_TYPE_WEB);
            $domain  = parse_url($baseUrl, PHP_URL_HOST);

            try {
                // A Yes with no script saved is usually a Yes after a No, which
                // cleared the script and marked the store view off for the
                // default-on job. Without that mark, the job tries again if
                // this attempt fails.
                $this->provisionMarks()->clearTurnedOff((int)$storeId);
                $result = $this->connectedSiteProvisioner->provision((int)$storeId, $mailchimpStoreId, $domain);
                if ($result === ProvisionResult::ENABLE_FAILED) {
                    // Nothing was saved, and the Yes stays: the next save of
                    // this section tries again. Said here, on the page the
                    // merchant just saved, because the log is off by default.
                    $this->messageManager()->addErrorMessage(__(
                        'Mailchimp could not turn the Pixel on for the store view %1. Save the configuration again to retry.',
                        $store->getName()
                    ));
                }
            } catch (\Exception $e) {
                $message = 'ConfigObserver: pixel provisioning failed for store ' . $storeId . ': ' . $e->getMessage();
                $this->logProvisioningFailure((int)$storeId, $message);
            }
        }
    }

    /**
     * @return ProvisionMarks
     */
    private function provisionMarks(): ProvisionMarks
    {
        if ($this->provisionMarks === null) {
            $this->provisionMarks = ObjectManager::getInstance()->get(ProvisionMarks::class);
        }

        return $this->provisionMarks;
    }

    /**
     * @return ManagerInterface
     */
    private function messageManager(): ManagerInterface
    {
        if ($this->messageManager === null) {
            $this->messageManager = ObjectManager::getInstance()->get(ManagerInterface::class);
        }

        return $this->messageManager;
    }

    /**
     * The module's log is off by default, so a failure is also written to
     * Magento's system log; and the store view is passed so the module's flag
     * is read for the store view concerned.
     *
     * @param int    $storeId
     * @param string $message
     * @return void
     */
    private function logProvisioningFailure(int $storeId, string $message): void
    {
        $this->_helper->log($message, $storeId);

        $logger = $this->_helper->getLogger();
        if ($logger) {
            $logger->warning($message);
        }
    }
}
