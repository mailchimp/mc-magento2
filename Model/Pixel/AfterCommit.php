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

use Magento\Quote\Model\ResourceModel\Quote\Item as QuoteItemResource;

/**
 * Runs Pixel bookkeeping once the cart write has committed.
 *
 * `sales_quote_item_save_after` fires inside the cart's database transaction.
 * Work done there would join it: a write of ours would hold its locks until
 * the cart commits, and an add recorded there would still be reported if the
 * cart rolled back. A commit callback runs after the outermost commit, outside
 * any transaction, and is discarded on a rollback.
 */
class AfterCommit
{
    /**
     * @var QuoteItemResource
     */
    private $resource;

    /**
     * @param QuoteItemResource $resource
     */
    public function __construct(QuoteItemResource $resource)
    {
        $this->resource = $resource;
    }

    /**
     * @param  callable $callback
     * @return void
     */
    public function run(callable $callback)
    {
        if ((int)$this->resource->getConnection()->getTransactionLevel() > 0) {
            $this->resource->addCommitCallback($callback);
            return;
        }
        // No transaction open: nothing to wait for.
        $callback();
    }
}
