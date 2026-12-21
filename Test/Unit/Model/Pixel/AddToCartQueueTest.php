<?php
/**
 * Ebizmarts_MailChimp
 *
 * @category    Ebizmarts
 * @package     Ebizmarts_MailChimp
 * @author      Ebizmarts Team <info@ebizmarts.com>
 * @copyright   Ebizmarts (http://ebizmarts.com)
 * @license     http://opensource.org/licenses/osl-3.0.php  Open Software License (OSL 3.0)
 */

namespace Ebizmarts\MailChimp\Test\Unit\Model\Pixel;

use Ebizmarts\MailChimp\Model\Pixel\AddToCartQueue;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Stdlib\Cookie\CookieMetadataFactory;
use Magento\Framework\Stdlib\Cookie\PublicCookieMetadata;
use Magento\Framework\Stdlib\CookieManagerInterface;
use PHPUnit\Framework\TestCase;

class AddToCartQueueTest extends TestCase
{
    /**
     * @var array
     */
    private $session = [];

    /**
     * @var CookieManagerInterface|\PHPUnit\Framework\MockObject\MockObject
     */
    private $cookies;

    /**
     * @var AddToCartQueue
     */
    private $queue;

    protected function setUp(): void
    {
        $this->session = [];
        $checkoutSession = $this->getMockBuilder(CheckoutSession::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getData'])
            ->addMethods(['setData', 'unsetData'])
            ->getMock();
        $checkoutSession->method('getData')->willReturnCallback(function ($key) {
            return isset($this->session[$key]) ? $this->session[$key] : null;
        });
        $checkoutSession->method('setData')->willReturnCallback(function ($key, $value) {
            $this->session[$key] = $value;
        });
        $checkoutSession->method('unsetData')->willReturnCallback(function ($key) {
            unset($this->session[$key]);
        });

        $metadata = $this->createMock(PublicCookieMetadata::class);
        $metadata->method('setDuration')->willReturnSelf();
        $metadata->method('setPath')->willReturnSelf();
        $metadata->method('setHttpOnly')->willReturnSelf();
        $metadata->method('setSameSite')->willReturnSelf();
        $metadataFactory = $this->createMock(CookieMetadataFactory::class);
        $metadataFactory->method('createPublicCookieMetadata')->willReturn($metadata);

        $this->cookies = $this->createMock(CookieManagerInterface::class);
        $this->queue = new class ($checkoutSession, $this->cookies, $metadataFactory) extends AddToCartQueue {
            public $clock = 1000000;

            protected function now()
            {
                return $this->clock;
            }
        };
    }

    private function add($sku)
    {
        return ['product' => ['item' => ['sku' => $sku], 'quantity' => 1], 'cartId' => '7'];
    }

    private function skus(array $entries)
    {
        return array_map(function ($entry) {
            return $entry['add']['product']['item']['sku'];
        }, $entries);
    }

    public function testAddsAreHandedOutOnceInOrder()
    {
        $this->queue->push($this->add('A'), 1);
        $this->queue->push($this->add('B'), 1);

        $entries = $this->queue->drain(1);
        $this->assertSame(['A', 'B'], $this->skus($entries));
        $this->assertSame($this->add('A'), $entries[0]['add']);
        $this->assertSame([], $this->queue->drain(1));
    }

    public function testEveryAddHasItsOwnId()
    {
        $this->queue->push($this->add('A'), 1);
        $this->queue->push($this->add('A'), 1);

        $entries = $this->queue->drain(1);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $entries[0]['id']);
        $this->assertNotSame($entries[0]['id'], $entries[1]['id']);
    }

    public function testADrainHandsOutOnlyItsOwnStoreViewsAdds()
    {
        $this->queue->push($this->add('A-on-1'), 1);
        $this->queue->push($this->add('B-on-2'), 2);

        $this->assertSame(['B-on-2'], $this->skus($this->queue->drain(2)));
        $this->assertSame(['A-on-1'], $this->skus($this->queue->drain(1)));
    }

    public function testTheCookieStaysWhileAnotherStoreViewHasAddsWaiting()
    {
        $this->cookies->expects($this->once())->method('deleteCookie')
            ->with(AddToCartQueue::PENDING_COOKIE);

        $this->queue->push($this->add('A-on-1'), 1);
        $this->queue->push($this->add('B-on-2'), 2);
        $this->queue->drain(2);
        $this->queue->drain(1);
    }

    public function testAQueuedAddMarksItselfPendingAndTheDrainClearsIt()
    {
        $this->cookies->expects($this->once())->method('setPublicCookie')
            ->with(AddToCartQueue::PENDING_COOKIE, '1');
        $this->cookies->expects($this->once())->method('deleteCookie')
            ->with(AddToCartQueue::PENDING_COOKIE);

        $this->queue->push($this->add('A'), 1);
        $this->queue->drain(1);
    }

    public function testAnAddOlderThanAnHourIsDroppedNotSent()
    {
        $this->queue->push($this->add('OLD-on-1'), 1);
        $this->queue->push($this->add('OLD-on-2'), 2);
        $this->queue->clock += AddToCartQueue::PENDING_COOKIE_SECONDS + 1;
        $this->queue->push($this->add('NEW'), 1);

        $this->assertSame(['NEW'], $this->skus($this->queue->drain(1)));
        // The other store view's stale add went with it.
        $this->assertSame([], $this->queue->drain(2));
    }

    public function testAnAddExactlyAnHourOldIsStillSent()
    {
        $this->queue->push($this->add('A'), 1);
        $this->queue->clock += AddToCartQueue::PENDING_COOKIE_SECONDS;

        $this->assertSame(['A'], $this->skus($this->queue->drain(1)));
    }

    public function testTheQueueKeepsOnlyTheNewestAdds()
    {
        for ($i = 1; $i <= AddToCartQueue::MAX_QUEUED + 5; $i++) {
            $this->queue->push($this->add('SKU' . $i), 1);
        }
        $entries = $this->queue->drain(1);

        $this->assertCount(AddToCartQueue::MAX_QUEUED, $entries);
        $this->assertSame('SKU6', $entries[0]['add']['product']['item']['sku']);
    }

    public function testAnythingElseInTheSessionKeyIsIgnored()
    {
        $this->queue->push($this->add('A'), 1);
        $valid = $this->session[AddToCartQueue::SESSION_KEY][0];
        $this->session[AddToCartQueue::SESSION_KEY] = [
            'junk',
            ['no' => 'fields'],
            // The shape before entries had an id, a store view and a time.
            $this->add('OLD-SHAPE'),
            ['id' => 'x', 'store_id' => 1, 'at' => $valid['at'], 'payload' => 'not an array'],
            $valid,
        ];

        $this->assertSame(['A'], $this->skus($this->queue->drain(1)));
    }
}
