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

namespace Ebizmarts\MailChimp\Model\Service\Pixel;

use Ebizmarts\MailChimp\Helper\Data as MailChimpHelper;
use Ebizmarts\MailChimp\Model\Service\Admin\ConnectedSiteProvisioner;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\Notification\NotifierInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Turns the Pixel on for every connected store view, once, unless someone
 * chose No.
 *
 * Run by cron rather than by setup:upgrade, so a problem at Mailchimp can
 * never hold up a deploy. Each run takes a small batch of the connected store
 * views that are due:
 *
 *   - already on: marked, nothing else;
 *   - must stay off (PixelDecision): marked off with the reason, final;
 *   - otherwise provisioned from the connected site bound to the Mailchimp
 *     store, the same way a new connection is. When Mailchimp does not let
 *     it, the reason is kept and the store view is tried again on
 *     RetryPolicy's schedule, then left off with that reason.
 *
 * A store view with a mark in state on or off is never looked at again, so
 * the Pixel is turned on once and a later No stays. Store views connected
 * after the update, including those the connection hook does not reach (a
 * store view that inherits its Mailchimp store, one created later under a
 * connected scope), get the same treatment on the next run.
 *
 * Disabled store views are skipped and get no mark, so they are handled once
 * they are enabled.
 *
 * The config cache is cleaned once per run, and only when something was
 * written. The page cache is marked as outdated rather than cleaned, so the
 * admin gets Magento's usual notice and a large store's page cache is not
 * emptied at once.
 */
class DefaultOn
{
    /** Store views handled per run. Each one costs up to three calls to Mailchimp. */
    const BATCH_SIZE = 20;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var MailChimpHelper
     */
    private $helper;

    /**
     * @var PixelDecision
     */
    private $decision;

    /**
     * @var ProvisionMarks
     */
    private $marks;

    /**
     * @var RetryPolicy
     */
    private $retryPolicy;

    /**
     * @var ConnectedSiteProvisioner
     */
    private $provisioner;

    /**
     * @var TypeListInterface
     */
    private $cacheTypeList;

    /**
     * @var NotifierInterface
     */
    private $notifier;

    /**
     * @param StoreManagerInterface    $storeManager
     * @param MailChimpHelper          $helper
     * @param PixelDecision            $decision
     * @param ProvisionMarks           $marks
     * @param RetryPolicy              $retryPolicy
     * @param ConnectedSiteProvisioner $provisioner
     * @param TypeListInterface        $cacheTypeList
     * @param NotifierInterface        $notifier
     */
    public function __construct(
        StoreManagerInterface $storeManager,
        MailChimpHelper $helper,
        PixelDecision $decision,
        ProvisionMarks $marks,
        RetryPolicy $retryPolicy,
        ConnectedSiteProvisioner $provisioner,
        TypeListInterface $cacheTypeList,
        NotifierInterface $notifier
    ) {
        $this->storeManager  = $storeManager;
        $this->helper        = $helper;
        $this->decision      = $decision;
        $this->marks         = $marks;
        $this->retryPolicy   = $retryPolicy;
        $this->provisioner   = $provisioner;
        $this->cacheTypeList = $cacheTypeList;
        $this->notifier      = $notifier;
    }

    /**
     * @param  int|null $now  unix time; the current time when null
     * @return void
     */
    public function run(?int $now = null): void
    {
        $now = $now ?? time();

        $connected = [];
        foreach ($this->storeManager->getStores() as $storeId => $store) {
            if (!$store->getIsActive()) {
                continue;
            }
            if ($this->helper->isStoreConnected((int)$storeId)) {
                $connected[(int)$storeId] = $store;
            }
        }

        if (!$connected) {
            return;
        }

        $marks = $this->marks->load(array_keys($connected));

        $due = [];
        foreach ($connected as $storeId => $store) {
            $mark = $marks[$storeId] ?? null;
            if ($mark !== null && $mark['state'] !== ProvisionMarks::STATE_RETRY) {
                continue;
            }
            if ($mark !== null && (int)$mark['next_attempt_at'] > $now) {
                continue;
            }
            $due[$storeId] = $store;
            if (count($due) >= self::BATCH_SIZE) {
                break;
            }
        }

        $written  = false;
        $turnedOn = [];

        foreach ($due as $storeId => $store) {
            $attempts = (int)($marks[$storeId]['attempts'] ?? 0);

            try {
                if ($this->decision->isOn($storeId)) {
                    $this->marks->markOn($storeId, $attempts);
                    continue;
                }

                $why = $this->decision->whyItStaysOff($storeId);
                if ($why !== null) {
                    $this->marks->markOff($storeId, $why, $attempts);
                    $this->logInfo($storeId, 'Mailchimp Pixel left off for store view ' . $storeId . ': ' . $why);
                    continue;
                }

                $result = $this->provisioner->provision(
                    $storeId,
                    (string)$this->helper->getConfigValue(MailChimpHelper::XML_MAILCHIMP_STORE, $storeId),
                    (string)parse_url($store->getBaseUrl(UrlInterface::URL_TYPE_WEB), PHP_URL_HOST),
                    true,
                    false
                );
            } catch (\Throwable $e) {
                // Deliberately \Throwable: one store view's problem must not
                // stop the others, nor fail the cron run.
                $this->logWarning(
                    $storeId,
                    'Mailchimp Pixel: could not turn it on for store view ' . $storeId . ': ' . $e->getMessage()
                );
                $result = ProvisionResult::ERROR;
            }

            $attempts++;

            if ($result === ProvisionResult::ENABLED) {
                $this->marks->markOn($storeId, $attempts);
                $written    = true;
                $turnedOn[] = $store;
                continue;
            }

            $next = $this->retryPolicy->nextAttemptAt($result, $attempts, $now);
            if ($next === null) {
                $this->marks->markOff($storeId, $result, $attempts);
                $this->logWarning(
                    $storeId,
                    'Mailchimp Pixel left off for store view ' . $storeId . ' after ' . $attempts
                    . ' attempts: ' . $result
                );
            } else {
                $this->marks->markRetry($storeId, $result, $attempts, $next);
                $this->logWarning(
                    $storeId,
                    'Mailchimp Pixel not turned on yet for store view ' . $storeId . ': ' . $result
                    . '. Trying again at ' . gmdate('Y-m-d H:i', $next) . ' UTC'
                );
            }
        }

        if ($written) {
            $this->cacheTypeList->cleanType('config');
            $this->cacheTypeList->invalidate('full_page');
        }

        if ($turnedOn) {
            $this->notify($turnedOn);
        }
    }

    /**
     * One admin notification for the store views this run turned on.
     *
     * @param  StoreInterface[] $stores
     * @return void
     */
    private function notify(array $stores): void
    {
        $names = array_map(function ($store) {
            return (string)$store->getName();
        }, $stores);

        $this->notifier->addNotice(
            (string)__('The Mailchimp Pixel is now on'),
            (string)__(
                'The Mailchimp Pixel is now on for these store views: %1. It follows Magento\'s cookie '
                . 'restriction mode (Stores > Configuration > General > Web > Default Cookie Settings). '
                . 'To turn it off for a store view, choose that store view in Stores > Configuration > '
                . 'Mailchimp > Mailchimp > Mailchimp Pixel and set Pixel Enabled to No.',
                implode(', ', $names)
            ),
            ''
        );
    }

    /**
     * Written to the module's log for the store view, and to Magento's system
     * log, because the module's log is off by default.
     *
     * @param  int    $storeId
     * @param  string $message
     * @return void
     */
    private function logWarning(int $storeId, string $message): void
    {
        $this->helper->log($message, $storeId);

        $logger = $this->helper->getLogger();
        if ($logger) {
            $logger->warning($message);
        }
    }

    /**
     * @param  int    $storeId
     * @param  string $message
     * @return void
     */
    private function logInfo(int $storeId, string $message): void
    {
        $this->helper->log($message, $storeId);

        $logger = $this->helper->getLogger();
        if ($logger) {
            $logger->info($message);
        }
    }
}
