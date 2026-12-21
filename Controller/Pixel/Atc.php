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

namespace Ebizmarts\MailChimp\Controller\Pixel;

use Ebizmarts\MailChimp\Helper\Data as MailChimpHelper;
use Ebizmarts\MailChimp\Model\Pixel\AddToCartQueue;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * GET mailchimp/pixel/atc: hands the storefront script the cart adds recorded
 * on this store view since it last asked, and removes them from the queue, so
 * each add is sent once. Each comes as `{id, add}`: the script sends `add` and
 * remembers `id`.
 *
 * The answer is per shopper and changes on every call, so it must never be
 * cached by the full-page cache, Varnish or the browser.
 */
class Atc implements HttpGetActionInterface
{
    /**
     * @var JsonFactory
     */
    private $jsonFactory;

    /**
     * @var AddToCartQueue
     */
    private $queue;

    /**
     * @var MailChimpHelper
     */
    private $helper;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @param JsonFactory           $jsonFactory
     * @param AddToCartQueue        $queue
     * @param MailChimpHelper       $helper
     * @param StoreManagerInterface $storeManager
     * @param LoggerInterface       $logger
     */
    public function __construct(
        JsonFactory $jsonFactory,
        AddToCartQueue $queue,
        MailChimpHelper $helper,
        StoreManagerInterface $storeManager,
        LoggerInterface $logger
    ) {
        $this->jsonFactory = $jsonFactory;
        $this->queue = $queue;
        $this->helper = $helper;
        $this->storeManager = $storeManager;
        $this->logger = $logger;
    }

    /**
     * @return \Magento\Framework\Controller\Result\Json
     */
    public function execute()
    {
        $result = $this->jsonFactory->create();
        $result->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0', true);
        $result->setHeader('Pragma', 'no-cache', true);

        $adds = [];
        try {
            // Only this store view's adds: store views on one domain share
            // the session, and each add belongs to its own store view's site.
            // Drained either way, so adds queued before the Pixel was turned
            // off are never sent after it.
            $storeId = (int)$this->storeManager->getStore()->getId();
            $adds = $this->queue->drain($storeId);
            if (!$this->helper->isPixelEnabled($storeId)) {
                $adds = [];
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Mailchimp Pixel: could not hand out the cart adds', ['exception' => $e]);
            $adds = [];
        }

        return $result->setData($adds);
    }
}
