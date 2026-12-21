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
        $this->queue = new AddToCartQueue($checkoutSession, $this->cookies, $metadataFactory);
    }

    private function add($sku)
    {
        return ['product' => ['item' => ['sku' => $sku], 'quantity' => 1], 'cartId' => '7'];
    }

    public function testAddsAreHandedOutOnceInOrder()
    {
        $this->queue->push($this->add('A'));
        $this->queue->push($this->add('B'));

        $this->assertSame([$this->add('A'), $this->add('B')], $this->queue->drain());
        $this->assertSame([], $this->queue->drain());
    }

    public function testAQueuedAddMarksItselfPendingAndTheDrainClearsIt()
    {
        $this->cookies->expects($this->once())->method('setPublicCookie')
            ->with(AddToCartQueue::PENDING_COOKIE, '1');
        $this->cookies->expects($this->once())->method('deleteCookie')
            ->with(AddToCartQueue::PENDING_COOKIE);

        $this->queue->push($this->add('A'));
        $this->queue->drain();
    }

    public function testTheQueueKeepsOnlyTheNewestAdds()
    {
        for ($i = 1; $i <= AddToCartQueue::MAX_QUEUED + 5; $i++) {
            $this->queue->push($this->add('SKU' . $i));
        }
        $adds = $this->queue->drain();

        $this->assertCount(AddToCartQueue::MAX_QUEUED, $adds);
        $this->assertSame('SKU6', $adds[0]['product']['item']['sku']);
    }

    public function testAnythingElseInTheSessionKeyIsIgnored()
    {
        $this->session[AddToCartQueue::SESSION_KEY] = ['junk', ['no' => 'product'], $this->add('A')];

        $this->assertSame([$this->add('A')], $this->queue->drain());
    }
}
