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

namespace Ebizmarts\MailChimp\Test\Unit\Controller\Pixel;

use Ebizmarts\MailChimp\Controller\Pixel\Atc;
use Ebizmarts\MailChimp\Helper\Data as MailChimpHelper;
use Ebizmarts\MailChimp\Model\Pixel\AddToCartQueue;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class AtcTest extends TestCase
{
    /**
     * @var array
     */
    private $sent;

    /**
     * @var array
     */
    private $headers;

    private function drainWith(bool $pixelOn, $queue)
    {
        $this->sent = null;
        $this->headers = [];
        $json = $this->createMock(Json::class);
        $json->method('setHeader')->willReturnCallback(function ($name, $value) use ($json) {
            $this->headers[$name] = $value;
            return $json;
        });
        $json->method('setData')->willReturnCallback(function ($data) use ($json) {
            $this->sent = $data;
            return $json;
        });
        $jsonFactory = $this->createMock(JsonFactory::class);
        $jsonFactory->method('create')->willReturn($json);

        $store = $this->createMock(Store::class);
        $store->method('getId')->willReturn(1);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $helper = $this->createMock(MailChimpHelper::class);
        $helper->method('isPixelEnabled')->with(1)->willReturn($pixelOn);

        (new Atc($jsonFactory, $queue, $helper, $storeManager, $this->createMock(LoggerInterface::class)))->execute();
    }

    public function testTheQueuedAddsAreHandedOutAndNeverCached()
    {
        $adds = [['id' => 'abc', 'add' => ['product' => ['quantity' => 1], 'cartId' => '7']]];
        $queue = $this->createMock(AddToCartQueue::class);
        // Only the current store view's adds.
        $queue->expects($this->once())->method('drain')->with(1)->willReturn($adds);

        $this->drainWith(true, $queue);

        $this->assertSame($adds, $this->sent);
        $this->assertStringContainsString('no-store', $this->headers['Cache-Control']);
    }

    public function testWithThePixelOffTheQueueIsEmptiedAndNothingIsSent()
    {
        $queue = $this->createMock(AddToCartQueue::class);
        $queue->expects($this->once())->method('drain')->with(1)
            ->willReturn([['id' => 'abc', 'add' => ['product' => [], 'cartId' => '7']]]);

        $this->drainWith(false, $queue);

        $this->assertSame([], $this->sent);
    }

    public function testAFailureAnswersAnEmptyList()
    {
        $queue = $this->createMock(AddToCartQueue::class);
        $queue->method('drain')->willThrowException(new \RuntimeException('session gone'));

        $this->drainWith(true, $queue);

        $this->assertSame([], $this->sent);
    }
}
