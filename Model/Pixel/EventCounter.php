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

namespace Ebizmarts\MailChimp\Model\Pixel;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Psr\Log\LoggerInterface;

/**
 * Daily counts of the Pixel events this store prepared, per store view.
 *
 * Pixel events go from the shopper's browser straight to Mailchimp, so the
 * store never sees whether they arrived. These counts are what the server
 * prepared, sent once a day with the status report, so they can be compared
 * with what Mailchimp received and a silent gap shows up.
 *
 * Each event is counted where it happens, before anything decides whether it
 * is sent: a count kept behind those checks reads 0 exactly on the stores
 * where they go wrong. The report sends nothing for a store view with the
 * Pixel off, so counting there costs one small write and changes nothing.
 *
 * The day is the store view's own, from its configured time zone.
 *
 * Write outside any open transaction: inside one, the day's row stays locked
 * until that transaction commits, and every other count for the store view
 * waits behind it. A cart add is counted from a commit callback for that
 * reason ({@see AfterCommit}).
 */
class EventCounter
{
    const TABLE = 'mailchimp_pixel_event_daily';

    const ADD_TO_CART      = 'add_to_cart';
    const CHECKOUT_STARTED = 'checkout_started';
    const PURCHASED        = 'purchased';

    const EVENTS = [self::ADD_TO_CART, self::CHECKOUT_STARTED, self::PURCHASED];

    /**
     * @var ResourceConnection
     */
    private $resource;

    /**
     * @var TimezoneInterface
     */
    private $timezone;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * Page events already counted in this request, by event and store view.
     *
     * @var array
     */
    private $countedThisRequest = [];

    /**
     * @param ResourceConnection $resource
     * @param TimezoneInterface  $timezone
     * @param LoggerInterface    $logger
     */
    public function __construct(
        ResourceConnection $resource,
        TimezoneInterface $timezone,
        LoggerInterface $logger
    ) {
        $this->resource = $resource;
        $this->timezone = $timezone;
        $this->logger = $logger;
    }

    /**
     * Adds one to today's count of an event for a store view.
     *
     * @param  string $event   one of self::EVENTS
     * @param  int    $storeId
     * @return void
     */
    public function count($event, $storeId)
    {
        if (!in_array($event, self::EVENTS, true)) {
            return;
        }
        try {
            $connection = $this->resource->getConnection();
            $connection->insertOnDuplicate(
                $this->resource->getTableName(self::TABLE),
                ['store_id' => (int)$storeId, 'day' => $this->today($storeId), $event => 1],
                [$event => new \Zend_Db_Expr($connection->quoteIdentifier($event) . ' + 1')]
            );
        } catch (\Throwable $e) {
            // Never break a page or a cart write over a count.
            $this->logger->warning('Mailchimp Pixel: could not count ' . $event, ['exception' => $e]);
        }
    }

    /**
     * Counts a page event once per request. The checkout and the success page
     * each have a Luma layout and a Hyvä twin, and both can render the block
     * on one page; that is still one checkout or one purchase.
     *
     * @param  string $event
     * @param  int    $storeId
     * @return void
     */
    public function countOncePerRequest($event, $storeId)
    {
        $key = $event . ':' . (int)$storeId;
        if (isset($this->countedThisRequest[$key])) {
            return;
        }
        $this->countedThisRequest[$key] = true;
        $this->count($event, $storeId);
    }

    /**
     * The counts of one day, zero for an event with no row.
     *
     * @param  int    $storeId
     * @param  string $day     Y-m-d
     * @return array  event => count
     */
    public function read($storeId, $day)
    {
        $counts = array_fill_keys(self::EVENTS, 0);
        $connection = $this->resource->getConnection();
        $row = $connection->fetchRow(
            $connection->select()
                ->from($this->resource->getTableName(self::TABLE), self::EVENTS)
                ->where('store_id = ?', (int)$storeId)
                ->where('day = ?', $day)
        );
        if (is_array($row)) {
            foreach (self::EVENTS as $event) {
                $counts[$event] = (int)$row[$event];
            }
        }

        return $counts;
    }

    /**
     * Drops the days before the given one, for every store view.
     *
     * @param  string $day Y-m-d
     * @return void
     */
    public function purgeBefore($day)
    {
        $connection = $this->resource->getConnection();
        $connection->delete($this->resource->getTableName(self::TABLE), ['day < ?' => $day]);
    }

    /**
     * @param  int $storeId
     * @return string Y-m-d in the store view's time zone
     */
    public function today($storeId)
    {
        return $this->timezone->scopeDate((int)$storeId, null, true)->format('Y-m-d');
    }
}
