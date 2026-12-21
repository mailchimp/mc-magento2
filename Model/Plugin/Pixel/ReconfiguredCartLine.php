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

namespace Ebizmarts\MailChimp\Model\Plugin\Pixel;

use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item as QuoteItem;
use Psr\Log\LoggerInterface;

/**
 * Keeps a change of options on a cart line from being reported as a cart add.
 *
 * When the shopper edits a line and picks other options (another size, say),
 * `Quote::updateItem()` can't keep the line: it adds the product again with
 * the new options, as a new line or onto a line that already had them, and
 * removes the old one. To {@see \Ebizmarts\MailChimp\Observer\Pixel\QuoteItemSave}
 * that looks like an add of the whole quantity, but the shopper only changed
 * the options of something already in the cart.
 *
 * The line that took the product is flagged before the cart is saved. When
 * the same line was kept, nothing is flagged, so raising the quantity from
 * the edit page is still reported as an add of the difference.
 */
class ReconfiguredCartLine
{
    const RECONFIGURED_FLAG = 'mailchimp_pixel_reconfigured';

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
     * @param  Quote $subject
     * @param  mixed $result
     * @param  int   $itemId
     * @return mixed
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterUpdateItem(Quote $subject, $result, $itemId)
    {
        try {
            if ($result instanceof QuoteItem && (int)$result->getId() !== (int)$itemId) {
                $result->setData(self::RECONFIGURED_FLAG, true);
            }
        } catch (\Throwable $e) {
            // Never break a cart update over the Pixel.
            $this->logger->warning('Mailchimp Pixel: could not flag a reconfigured cart line', ['exception' => $e]);
        }

        return $result;
    }
}
