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

namespace Ebizmarts\MailChimp\Test\Unit\Block\Pixel;

use Ebizmarts\MailChimp\Block\Pixel\Checkout;
use Ebizmarts\MailChimp\Block\Pixel\Order;
use Ebizmarts\MailChimp\Helper\Data as MailChimpHelper;
use Ebizmarts\MailChimp\Model\Pixel\EventCounter;
use Ebizmarts\MailChimp\Model\Product\LeafProductIdResolver;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\View\Element\Template;
use Magento\Sales\Model\Order as SalesOrder;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * The checkout and success blocks count their event for the daily report,
 * before the Pixel check. These cases stop at that check (Pixel off), so no
 * template is rendered.
 */
class EventCountTest extends TestCase
{
    private function context()
    {
        $store = $this->createMock(Store::class);
        $store->method('getId')->willReturn(4);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);
        $context = $this->getMockBuilder(Template\Context::class)
            ->disableOriginalConstructor()
            ->getMock();
        $context->method('getStoreManager')->willReturn($storeManager);

        return $context;
    }

    private function pixelOff()
    {
        $helper = $this->createMock(MailChimpHelper::class);
        $helper->method('isPixelEnabled')->willReturn(false);

        return $helper;
    }

    public function testTheCheckoutIsCountedBeforeThePixelCheck()
    {
        $counter = $this->createMock(EventCounter::class);
        $counter->expects($this->once())->method('countOncePerRequest')
            ->with(EventCounter::CHECKOUT_STARTED, 4);

        $block = new Checkout(
            $this->context(),
            $this->pixelOff(),
            $this->createMock(CheckoutSession::class),
            new LeafProductIdResolver(),
            $counter
        );

        $this->assertSame('', $block->_toHtml());
    }

    public function testAPurchaseIsCountedBeforeThePixelCheck()
    {
        $order = $this->createMock(SalesOrder::class);
        $order->method('getId')->willReturn(12);
        $session = $this->createMock(CheckoutSession::class);
        $session->method('getLastRealOrder')->willReturn($order);

        $counter = $this->createMock(EventCounter::class);
        $counter->expects($this->once())->method('countOncePerRequest')
            ->with(EventCounter::PURCHASED, 4);

        $block = new Order(
            $this->context(),
            $this->pixelOff(),
            $session,
            $this->createMock(ProductRepositoryInterface::class),
            new LeafProductIdResolver(),
            $counter
        );

        $this->assertSame('', $block->_toHtml());
    }

    public function testTheSuccessPageWithoutAnOrderCountsNothing()
    {
        $order = $this->createMock(SalesOrder::class);
        $order->method('getId')->willReturn(null);
        $session = $this->createMock(CheckoutSession::class);
        $session->method('getLastRealOrder')->willReturn($order);

        $counter = $this->createMock(EventCounter::class);
        $counter->expects($this->never())->method('countOncePerRequest');

        $block = new Order(
            $this->context(),
            $this->pixelOff(),
            $session,
            $this->createMock(ProductRepositoryInterface::class),
            new LeafProductIdResolver(),
            $counter
        );

        $this->assertSame('', $block->_toHtml());
    }
}
