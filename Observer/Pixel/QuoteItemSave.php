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

namespace Ebizmarts\MailChimp\Observer\Pixel;

use Ebizmarts\MailChimp\Helper\Data as MailChimpHelper;
use Ebizmarts\MailChimp\Model\Pixel\AddToCartPayload;
use Ebizmarts\MailChimp\Model\Pixel\AfterCommit;
use Ebizmarts\MailChimp\Model\Pixel\AddToCartQueue;
use Ebizmarts\MailChimp\Model\Pixel\EventCounter;
use Ebizmarts\MailChimp\Model\Plugin\Pixel\ReconfiguredCartLine;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Quote\Model\Quote\Item as QuoteItem;
use Psr\Log\LoggerInterface;

/**
 * Records a cart add on the server, once, when the cart line is saved.
 *
 * `sales_quote_item_save_after` fires however the add arrived: the add-to-cart
 * form or its AJAX call (Luma and Hyvä alike), the mini cart, the cart page's
 * quantity update, a reorder. What counts as an add:
 *  - a new line: its whole quantity;
 *  - an existing line whose quantity went up: the difference against the
 *    quantity loaded from the database, so 2 -> 5 reports 3. Re-adding a
 *    product already in the cart lands here, because Magento raises the
 *    existing line;
 *  - nothing for the same or a lower quantity, a deleted line, the child line
 *    of a configurable (its parent carries the product), a line flagged by
 *    {@see QuoteMerge} during a login, or a line flagged by
 *    {@see \Ebizmarts\MailChimp\Model\Plugin\Pixel\ReconfiguredCartLine}
 *    after the shopper changed its options.
 *
 * The add is worked out when the line is saved, from what was loaded, and
 * queued once the cart has committed ({@see AfterCommit}), so a cart write
 * that rolls back reports nothing.
 *
 * Magento can save one line more than once in a request; it is reported once.
 */
class QuoteItemSave implements ObserverInterface
{
    /**
     * `quote_item.qty` is decimal(12,4); a smaller difference is float noise.
     */
    const QUANTITY_EPSILON = 0.0001;

    /**
     * @var MailChimpHelper
     */
    private $helper;

    /**
     * @var AddToCartPayload
     */
    private $payload;

    /**
     * @var AddToCartQueue
     */
    private $queue;

    /**
     * @var AfterCommit
     */
    private $afterCommit;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var EventCounter
     */
    private $eventCounter;

    /**
     * Lines already reported in this request, by item id.
     *
     * @var array
     */
    private $reported = [];

    /**
     * @param MailChimpHelper  $helper
     * @param AddToCartPayload $payload
     * @param AddToCartQueue   $queue
     * @param AfterCommit      $afterCommit
     * @param LoggerInterface  $logger
     * @param EventCounter     $eventCounter
     */
    public function __construct(
        MailChimpHelper $helper,
        AddToCartPayload $payload,
        AddToCartQueue $queue,
        AfterCommit $afterCommit,
        LoggerInterface $logger,
        EventCounter $eventCounter
    ) {
        $this->helper = $helper;
        $this->payload = $payload;
        $this->queue = $queue;
        $this->afterCommit = $afterCommit;
        $this->logger = $logger;
        $this->eventCounter = $eventCounter;
    }

    /**
     * @param  Observer $observer
     * @return void
     */
    public function execute(Observer $observer)
    {
        try {
            $item = $observer->getEvent()->getData('item');
            if (!$item instanceof QuoteItem) {
                return;
            }
            $itemId = (int)$item->getId();
            if ($itemId <= 0 || isset($this->reported[$itemId])) {
                return;
            }
            if ($item->isDeleted() || $item->getParentItemId() || $item->getParentItem()
                || $item->getData(QuoteMerge::MERGED_FLAG)
                || $item->getData(ReconfiguredCartLine::RECONFIGURED_FLAG)) {
                return;
            }
            $added = $this->addedQuantity($item);
            if ($added === null) {
                return;
            }
            $this->reported[$itemId] = true;

            $storeId = (int)$item->getStoreId();
            // Counted before the Pixel check, for the daily report, and once
            // the cart has committed: the counter's row must not be locked
            // for the length of the cart's transaction.
            $this->afterCommit->run(function () use ($storeId) {
                $this->eventCounter->count(EventCounter::ADD_TO_CART, $storeId);
            });
            if (!$this->helper->isPixelEnabled($storeId) || !$this->helper->getPixelScriptUrl($storeId)) {
                return;
            }
            $quoteId = (int)$item->getQuoteId();
            if ($quoteId <= 0) {
                return;
            }
            // Built now, while the line still holds what this save wrote.
            $payload = $this->payload->build($item, $added, $quoteId);
            $this->afterCommit->run(function () use ($payload, $storeId) {
                try {
                    $this->queue->push($payload, $storeId);
                } catch (\Throwable $e) {
                    $this->logger->warning('Mailchimp Pixel: could not queue a cart add', ['exception' => $e]);
                }
            });
        } catch (\Throwable $e) {
            // Never break a cart write over the Pixel.
            $this->logger->warning('Mailchimp Pixel: could not record a cart add', ['exception' => $e]);
        }
    }

    /**
     * The quantity this save added, or null when it added nothing.
     *
     * @param  QuoteItem $item
     * @return float|null
     */
    private function addedQuantity(QuoteItem $item)
    {
        $quantity = (float)$item->getQty();
        if ($item->getOrigData('item_id') === null) {
            return $quantity > self::QUANTITY_EPSILON ? $quantity : null;
        }
        $original = $item->getOrigData('qty');
        if (!is_numeric($original)) {
            // Unknown starting point: report nothing rather than guess.
            return null;
        }
        $difference = $quantity - (float)$original;

        return $difference > self::QUANTITY_EPSILON ? $difference : null;
    }
}
