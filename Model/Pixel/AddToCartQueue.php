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

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Stdlib\Cookie\CookieMetadataFactory;
use Magento\Framework\Stdlib\CookieManagerInterface;

/**
 * Cart adds waiting to be sent as PRODUCT_ADDED_TO_CART, kept in the
 * shopper's checkout session until the storefront script collects them.
 *
 * Each add is queued once, when the server records it, and handed out once,
 * when the script drains the queue. Nothing is derived from the cart's
 * contents, so a reload, a login or an expired cart section can no longer
 * re-report lines already in the cart.
 *
 * A queued add also sets a small cookie the script can read, so it only asks
 * the server when something is waiting. The cookie holds no data, only "1".
 */
class AddToCartQueue
{
    const SESSION_KEY = 'mailchimp_pixel_add_to_cart';
    const PENDING_COOKIE = 'mailchimp_pixel_pending';

    /**
     * A shopper who adds and never lets the script run (the Pixel blocked,
     * consent not given) must not grow the session without bound. The oldest
     * adds are dropped first.
     */
    const MAX_QUEUED = 50;

    /**
     * Long enough to survive the redirect after an add and a slow next page;
     * an add older than that is not worth sending late.
     */
    const PENDING_COOKIE_SECONDS = 3600;

    /**
     * @var CheckoutSession
     */
    private $checkoutSession;

    /**
     * @var CookieManagerInterface
     */
    private $cookieManager;

    /**
     * @var CookieMetadataFactory
     */
    private $cookieMetadataFactory;

    /**
     * @param CheckoutSession        $checkoutSession
     * @param CookieManagerInterface $cookieManager
     * @param CookieMetadataFactory  $cookieMetadataFactory
     */
    public function __construct(
        CheckoutSession $checkoutSession,
        CookieManagerInterface $cookieManager,
        CookieMetadataFactory $cookieMetadataFactory
    ) {
        $this->checkoutSession = $checkoutSession;
        $this->cookieManager = $cookieManager;
        $this->cookieMetadataFactory = $cookieMetadataFactory;
    }

    /**
     * @param  array $payload
     * @return void
     */
    public function push(array $payload)
    {
        $queue = $this->read();
        $queue[] = $payload;
        if (count($queue) > self::MAX_QUEUED) {
            $queue = array_slice($queue, -self::MAX_QUEUED);
        }
        $this->checkoutSession->setData(self::SESSION_KEY, $queue);

        $metadata = $this->cookieMetadataFactory->createPublicCookieMetadata()
            ->setDuration(self::PENDING_COOKIE_SECONDS)
            ->setPath('/')
            ->setHttpOnly(false)
            ->setSameSite('Lax');
        $this->cookieManager->setPublicCookie(self::PENDING_COOKIE, '1', $metadata);
    }

    /**
     * Hands out every queued add and empties the queue.
     *
     * @return array
     */
    public function drain()
    {
        $queue = $this->read();
        $this->checkoutSession->unsetData(self::SESSION_KEY);

        $metadata = $this->cookieMetadataFactory->createPublicCookieMetadata()->setPath('/');
        $this->cookieManager->deleteCookie(self::PENDING_COOKIE, $metadata);

        return $queue;
    }

    /**
     * @return array
     */
    private function read()
    {
        $raw = $this->checkoutSession->getData(self::SESSION_KEY);
        if (!is_array($raw)) {
            return [];
        }

        $queue = [];
        foreach ($raw as $payload) {
            if (is_array($payload) && isset($payload['product'])) {
                $queue[] = $payload;
            }
        }

        return $queue;
    }
}
