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
use Magento\Store\Model\StoreManagerInterface;

/**
 * Tells Mailchimp about a store view whose Pixel was set to No.
 *
 * Mailchimp turns the Pixel on per connected site, and the store views that
 * share a Mailchimp store share the site bound to it. So:
 *
 *   - the store view's saved Pixel script is cleared, so that a later Yes
 *     provisions again and calls enable-pixel
 *     (ConfigObserver::provisionPixelIfNeeded() skips a store view with a
 *     script saved);
 *   - the store view is marked off in the cron job's table, so the job that
 *     turns the Pixel on by default does not turn it on again. Without the
 *     script, PixelDecision cannot tell this No from a value nobody chose.
 *     A later Yes drops the mark (ConfigObserver::provisionPixelIfNeeded());
 *   - disable-pixel is called on the bound site only when none of the store
 *     views sharing the Mailchimp store says Yes. Where one does, Mailchimp's
 *     side stays on for it, and the store view set to No sends nothing because
 *     of the flag its pages load (Block\Mailchimpjs::isPixelOff()).
 *
 * The connected site script itself stays on the page either way, so
 * Mailchimp's popups keep showing.
 */
class TurnOff
{
    public const DISABLED      = 'disabled';
    public const KEPT_FOR      = 'kept_for_others';
    public const NO_SITE       = 'no_site';
    public const NOT_CONNECTED = 'not_connected';
    public const FAILED        = 'failed';

    /**
     * @var MailChimpHelper
     */
    private $helper;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var PixelStateWriter
     */
    private $pixelStateWriter;

    /**
     * @var ProvisionMarks
     */
    private $marks;

    /**
     * @param MailChimpHelper       $helper
     * @param StoreManagerInterface $storeManager
     * @param PixelStateWriter      $pixelStateWriter
     * @param ProvisionMarks        $marks
     */
    public function __construct(
        MailChimpHelper $helper,
        StoreManagerInterface $storeManager,
        PixelStateWriter $pixelStateWriter,
        ProvisionMarks $marks
    ) {
        $this->helper           = $helper;
        $this->storeManager     = $storeManager;
        $this->pixelStateWriter = $pixelStateWriter;
        $this->marks            = $marks;
    }

    /**
     * @param  int $storeId  a store view just set to No
     * @return array{0: string, 1: int[]}  one of the constants, and for
     *                                     KEPT_FOR the store views saying Yes
     */
    public function turnOff(int $storeId): array
    {
        $this->pixelStateWriter->disable($storeId);
        $this->markOff($storeId);

        $mailchimpStoreId = (string)$this->helper->getConfigValue(MailChimpHelper::XML_MAILCHIMP_STORE, $storeId);
        if ($mailchimpStoreId === '') {
            return [self::NOT_CONNECTED, []];
        }

        $sayingYes = $this->storeViewsSayingYes($mailchimpStoreId, $storeId);
        if ($sayingYes) {
            $this->log(
                $storeId,
                'Mailchimp Pixel: store view ' . $storeId . ' set to No. Mailchimp keeps it on for store view(s) '
                . implode(', ', $sayingYes) . ', which share Mailchimp store ' . $mailchimpStoreId
                . '; store view ' . $storeId . ' sends nothing.',
                false
            );
            return [self::KEPT_FOR, $sayingYes];
        }

        try {
            $api = $this->helper->getApi($storeId);
            $store = $api->ecommerce->stores->get($mailchimpStoreId);
            $siteId = $store['connected_site']['site_foreign_id'] ?? null;
            if (!$siteId) {
                return [self::NO_SITE, []];
            }
            $api->call('/connected-sites/' . $siteId . '/actions/disable-pixel', [], \Mailchimp::POST);
        } catch (\Mailchimp_Error | \Mailchimp_HttpError $e) {
            $this->log(
                $storeId,
                'Mailchimp Pixel: could not turn it off in Mailchimp for store view ' . $storeId . ': '
                . $e->getMessage() . '. Its pages send nothing.',
                true
            );
            return [self::FAILED, []];
        }

        $this->log(
            $storeId,
            'Mailchimp Pixel: turned off in Mailchimp for Mailchimp store ' . $mailchimpStoreId
            . ', after store view ' . $storeId . ' was set to No.',
            false
        );

        return [self::DISABLED, []];
    }

    /**
     * Whatever Mailchimp answers: the No is the merchant's, and the job must
     * not undo it. The attempts the job already made are kept.
     *
     * @param  int $storeId
     * @return void
     */
    private function markOff(int $storeId): void
    {
        $attempts = (int)($this->marks->load([$storeId])[$storeId]['attempts'] ?? 0);
        $this->marks->markOff($storeId, ProvisionResult::TURNED_OFF, $attempts);
    }

    /**
     * The other store views connected to the same Mailchimp store whose Pixel
     * is on.
     *
     * @param  string $mailchimpStoreId
     * @param  int    $exceptStoreId
     * @return int[]
     */
    private function storeViewsSayingYes(string $mailchimpStoreId, int $exceptStoreId): array
    {
        $ids = [];
        foreach ($this->storeManager->getStores() as $id => $store) {
            $id = (int)$id;
            if ($id === $exceptStoreId) {
                continue;
            }
            if ((string)$this->helper->getConfigValue(MailChimpHelper::XML_MAILCHIMP_STORE, $id) !== $mailchimpStoreId) {
                continue;
            }
            if (!$this->helper->isStoreConnected($id)) {
                continue;
            }
            if ($this->helper->getConfigValue(MailChimpHelper::XML_PIXEL_ENABLED_FOR_STORE, $id)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * The module's log is off by default, so a failure also goes to Magento's
     * system log.
     *
     * @param int    $storeId
     * @param string $message
     * @param bool   $warning
     * @return void
     */
    private function log(int $storeId, string $message, bool $warning): void
    {
        $this->helper->log($message, $storeId);

        if ($warning) {
            $logger = $this->helper->getLogger();
            if ($logger) {
                $logger->warning($message);
            }
        }
    }
}
