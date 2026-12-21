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
 * Every entry carries:
 *  - the store view it was recorded on. Store views on one domain share the
 *    checkout session, and an add belongs to the Mailchimp site of the store
 *    view it happened on, so a drain only hands out the current store view's
 *    adds and leaves the others for their own store view;
 *  - when it was recorded. An add older than an hour is dropped rather than
 *    sent late with a cart id that may no longer be current;
 *  - a random id, which the script remembers once sent. Without session
 *    locking (Redis with `disable_locking`), two tabs draining at once can
 *    both read the same entries; the id keeps the second copy from being
 *    sent. An add saved at the very moment of a drain can still be lost
 *    there, since the last session write wins: the queue relies on session
 *    locking to be exact.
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
     * an add older than that is not worth sending late. Used both for the
     * cookie and for the entries themselves.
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
     * @param  int   $storeId
     * @return void
     */
    public function push(array $payload, $storeId)
    {
        $queue = $this->read();
        $queue[] = [
            'id'       => bin2hex(random_bytes(8)),
            'store_id' => (int)$storeId,
            'at'       => $this->now(),
            'payload'  => $payload,
        ];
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
     * Hands out the store view's queued adds and removes them from the queue,
     * along with any add too old to send. Adds of other store views stay, and
     * so does the cookie while any remain.
     *
     * @param  int $storeId
     * @return array list of ['id' => string, 'add' => payload]
     */
    public function drain($storeId)
    {
        $storeId = (int)$storeId;
        $oldest = $this->now() - self::PENDING_COOKIE_SECONDS;

        $mine = [];
        $others = [];
        foreach ($this->read() as $entry) {
            if ($entry['at'] < $oldest) {
                continue;
            }
            if ($entry['store_id'] === $storeId) {
                $mine[] = ['id' => $entry['id'], 'add' => $entry['payload']];
            } else {
                $others[] = $entry;
            }
        }

        if ($others) {
            $this->checkoutSession->setData(self::SESSION_KEY, $others);
        } else {
            $this->checkoutSession->unsetData(self::SESSION_KEY);
            $metadata = $this->cookieMetadataFactory->createPublicCookieMetadata()->setPath('/');
            $this->cookieManager->deleteCookie(self::PENDING_COOKIE, $metadata);
        }

        return $mine;
    }

    /**
     * @return int
     */
    protected function now()
    {
        return time();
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
        foreach ($raw as $entry) {
            if (is_array($entry) && isset($entry['id'], $entry['store_id'], $entry['at'], $entry['payload'])
                && is_array($entry['payload'])) {
                $entry['store_id'] = (int)$entry['store_id'];
                $entry['at'] = (int)$entry['at'];
                $queue[] = $entry;
            }
        }

        return $queue;
    }
}
