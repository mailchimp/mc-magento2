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
use Ebizmarts\MailChimp\Model\Pixel\EventCounter;

/**
 * Yesterday's Pixel event counts for one store view, as status report fields.
 *
 * Five keys or none:
 *  - `px_store_id`: the store view the set is for, an integer. Store views on
 *    one base URL and Mailchimp account share one edge identity, and each
 *    counts its own day in its own time zone, so the set has to say whose it is;
 *  - `px_day`: the last closed day, Y-m-d, in the store view's time zone;
 *  - `px_add_to_cart_recorded`, `px_checkout_started_rendered`,
 *    `px_purchased_rendered`: integers.
 *
 * Only closed days are sent, never today's running count, and the same day is
 * sent on every report of the following day, so a lost report loses nothing.
 * Nothing is sent while the Pixel is off for the store view (the same two
 * values the config snapshot reports as `cfg_pixel` and `cfg_pixel_script`);
 * with the Pixel on and no traffic, real zeros are sent.
 */
class PixelEventReport
{
    /**
     * The receiving side refuses the whole set above this.
     */
    const MAX_COUNT = 10000000;

    /**
     * Rows kept, in days. The receiving side accepts a day up to 35 days old.
     */
    const KEEP_DAYS = 40;

    /**
     * @var MailChimpHelper
     */
    private $helper;

    /**
     * @var EventCounter
     */
    private $counter;

    /**
     * @param MailChimpHelper $helper
     * @param EventCounter    $counter
     */
    public function __construct(MailChimpHelper $helper, EventCounter $counter)
    {
        $this->helper = $helper;
        $this->counter = $counter;
    }

    /**
     * @param  int $storeId
     * @return array
     */
    public function forStore($storeId)
    {
        if (!$this->helper->isPixelEnabled($storeId)
            || trim((string)$this->helper->getPixelScriptUrl($storeId)) === '') {
            return [];
        }

        $day = $this->yesterday($storeId);
        $counts = $this->counter->read($storeId, $day);

        return [
            'px_store_id'                  => (int)$storeId,
            'px_day'                       => $day,
            'px_add_to_cart_recorded'      => $this->bounded($counts[EventCounter::ADD_TO_CART]),
            'px_checkout_started_rendered' => $this->bounded($counts[EventCounter::CHECKOUT_STARTED]),
            'px_purchased_rendered'        => $this->bounded($counts[EventCounter::PURCHASED]),
        ];
    }

    /**
     * Drops rows older than the receiving side would accept, for every store
     * view. Measured from UTC, which is never more than a day off any store
     * view's own date, well inside the margin.
     *
     * @return void
     */
    public function purge()
    {
        $this->counter->purgeBefore(gmdate('Y-m-d', time() - self::KEEP_DAYS * 86400));
    }

    /**
     * @param  int $storeId
     * @return string
     */
    private function yesterday($storeId)
    {
        $today = new \DateTime($this->counter->today($storeId), new \DateTimeZone('UTC'));

        return $today->modify('-1 day')->format('Y-m-d');
    }

    /**
     * @param  int $count
     * @return int
     */
    private function bounded($count)
    {
        return max(0, min(self::MAX_COUNT, (int)$count));
    }
}
