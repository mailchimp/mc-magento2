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

/**
 * Store views whose Pixel was set to No during this request.
 *
 * The save knows it, but cannot tell Mailchimp from there, for the reason
 * NewConnectionQueue gives: backend models run before Magento re-initialises
 * the configuration, so every read still answers with the values from before
 * the save. `Observer\ConfigObserver` drains this after the save, through
 * TurnOff.
 *
 * Shared by default in the object manager, so the backend model and the
 * observer see the same instance within one request.
 */
class TurnedOffQueue
{
    /**
     * @var int[]  store view ids, keyed by themselves so a repeat is a no-op
     */
    private $storeIds = [];

    /**
     * @param  int $storeId
     * @return void
     */
    public function add(int $storeId): void
    {
        $this->storeIds[$storeId] = $storeId;
    }

    /**
     * Return the queued store view ids and empty the queue.
     *
     * @return int[]
     */
    public function drain(): array
    {
        $storeIds = array_values($this->storeIds);
        $this->storeIds = [];

        return $storeIds;
    }
}
