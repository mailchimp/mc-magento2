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

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Quote\Model\Quote;
use Psr\Log\LoggerInterface;

/**
 * Keeps the login cart merge from being reported as cart adds.
 *
 * When a guest with a cart logs in, Magento merges the guest cart into the
 * customer's saved cart and saves it: guest lines are copied in as new lines
 * and matching lines get a higher quantity. To {@see QuoteItemSave} that looks
 * exactly like a shopper adding, but the shopper only logged in, and the guest
 * lines were already reported when they were added.
 *
 * `sales_quote_merge_after` fires on the customer's cart before that save, so
 * every line is flagged here. The flag is not a table column, so it is never
 * written and only lives for this request.
 */
class QuoteMerge implements ObserverInterface
{
    const MERGED_FLAG = 'mailchimp_pixel_merged';

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @param LoggerInterface $logger
     */
    public function __construct(LoggerInterface $logger)
    {
        $this->logger = $logger;
    }

    /**
     * @param  Observer $observer
     * @return void
     */
    public function execute(Observer $observer)
    {
        try {
            $quote = $observer->getEvent()->getData('quote');
            if (!$quote instanceof Quote) {
                return;
            }
            foreach ($quote->getAllItems() as $item) {
                $item->setData(self::MERGED_FLAG, true);
            }
        } catch (\Throwable $e) {
            // Never break a login over the Pixel.
            $this->logger->warning('Mailchimp Pixel: could not flag the merged cart', ['exception' => $e]);
        }
    }
}
