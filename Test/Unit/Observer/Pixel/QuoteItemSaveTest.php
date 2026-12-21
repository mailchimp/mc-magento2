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

namespace Ebizmarts\MailChimp\Test\Unit\Observer\Pixel;

use Ebizmarts\MailChimp\Helper\Data as MailChimpHelper;
use Ebizmarts\MailChimp\Model\Pixel\AddToCartPayload;
use Ebizmarts\MailChimp\Model\Pixel\AddToCartQueue;
use Ebizmarts\MailChimp\Model\Pixel\AfterCommit;
use Ebizmarts\MailChimp\Model\Pixel\EventCounter;
use Ebizmarts\MailChimp\Model\Plugin\Pixel\ReconfiguredCartLine;
use Ebizmarts\MailChimp\Observer\Pixel\QuoteItemSave;
use Ebizmarts\MailChimp\Observer\Pixel\QuoteMerge;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Quote\Model\Quote\Item as QuoteItem;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class QuoteItemSaveTest extends TestCase
{
    /**
     * @var AddToCartQueue|\PHPUnit\Framework\MockObject\MockObject
     */
    private $queue;

    /**
     * @var AddToCartPayload|\PHPUnit\Framework\MockObject\MockObject
     */
    private $payload;

    /**
     * @var MailChimpHelper|\PHPUnit\Framework\MockObject\MockObject
     */
    private $helper;

    /**
     * Callbacks waiting for the cart's commit.
     *
     * @var callable[]
     */
    private $pending = [];

    /**
     * True: callbacks run at once, as with no transaction open.
     *
     * @var bool
     */
    private $runNow = true;

    /**
     * @var QuoteItemSave
     */
    private $observer;

    /**
     * @var EventCounter|\PHPUnit\Framework\MockObject\MockObject
     */
    private $counter;

    protected function setUp(): void
    {
        $this->counter = $this->createMock(EventCounter::class);
        $this->queue = $this->createMock(AddToCartQueue::class);
        $this->payload = $this->createMock(AddToCartPayload::class);
        $this->payload->method('build')->willReturnCallback(function ($item, $added, $quoteId) {
            return ['product' => ['quantity' => $added], 'cartId' => (string)$quoteId];
        });
        $this->helper = $this->createMock(MailChimpHelper::class);
        $this->helper->method('isPixelEnabled')->willReturn(true);
        $this->helper->method('getPixelScriptUrl')->willReturn('https://chimpstatic.com/mcjs-connected/js/users/x.js');

        $this->observer = $this->makeObserver($this->helper);
    }

    private function makeObserver($helper)
    {
        $afterCommit = $this->createMock(AfterCommit::class);
        $afterCommit->method('run')->willReturnCallback(function (callable $callback) {
            if ($this->runNow) {
                $callback();
                return;
            }
            $this->pending[] = $callback;
        });

        return new QuoteItemSave(
            $helper,
            $this->payload,
            $this->queue,
            $afterCommit,
            $this->createMock(LoggerInterface::class),
            $this->counter
        );
    }

    /**
     * A quote line as the save event hands it over. `$loadedQty` null means a
     * new line (never loaded from the database).
     *
     * @param  int        $id
     * @param  float      $qty
     * @param  float|null $loadedQty
     * @return QuoteItem
     */
    private function item($id, $qty, $loadedQty = null)
    {
        $item = $this->getMockBuilder(QuoteItem::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId'])
            ->getMock();
        $item->method('getId')->willReturn($id);
        $item->setData(['item_id' => $id, 'qty' => $qty, 'store_id' => 1, 'quote_id' => 77]);
        if ($loadedQty !== null) {
            $item->setOrigData('item_id', $id);
            $item->setOrigData('qty', $loadedQty);
        }

        return $item;
    }

    private function save(QuoteItem $item)
    {
        $event = new Event(['item' => $item]);
        $this->observer->execute(new Observer(['event' => $event]));
    }

    private function expectQueued(array $quantities)
    {
        $queued = [];
        $this->queue->method('push')->willReturnCallback(function ($payload) use (&$queued) {
            $queued[] = $payload['product']['quantity'];
        });

        return function () use (&$queued, $quantities) {
            $this->assertSame($quantities, $queued);
        };
    }

    public function testANewLineReportsItsWholeQuantity()
    {
        $check = $this->expectQueued([2.0]);
        $this->save($this->item(5, 2));
        $check();
    }

    public function testARaisedLineReportsOnlyTheDifference()
    {
        $check = $this->expectQueued([3.0]);
        $this->save($this->item(5, 5, 2));
        $check();
    }

    public function testTheSameOrALowerQuantityReportsNothing()
    {
        $this->queue->expects($this->never())->method('push');
        $this->save($this->item(5, 2, 2));
        $this->save($this->item(6, 1, 3));
    }

    public function testALineSavedTwiceInOneRequestIsReportedOnce()
    {
        $check = $this->expectQueued([1.0]);
        $item = $this->item(5, 1);
        $this->save($item);
        $this->save($item);
        $check();
    }

    public function testTheLoginMergeIsNotAnAdd()
    {
        $this->queue->expects($this->never())->method('push');
        $guestLine = $this->item(8, 1);
        $guestLine->setData(QuoteMerge::MERGED_FLAG, true);
        $savedLine = $this->item(9, 3, 2);
        $savedLine->setData(QuoteMerge::MERGED_FLAG, true);
        $this->save($guestLine);
        $this->save($savedLine);
    }

    public function testTheChildLineOfAConfigurableIsSkipped()
    {
        $this->queue->expects($this->never())->method('push');
        $child = $this->item(11, 1);
        $child->setData('parent_item_id', 10);
        $this->save($child);
    }

    public function testADeletedLineIsSkipped()
    {
        $this->queue->expects($this->never())->method('push');
        $item = $this->item(5, 1);
        $item->isDeleted(true);
        $this->save($item);
    }

    public function testAnUnsavedLineIsSkipped()
    {
        $this->queue->expects($this->never())->method('push');
        $this->save($this->item(0, 1));
    }

    public function testAnUnknownLoadedQuantityReportsNothing()
    {
        $this->queue->expects($this->never())->method('push');
        $item = $this->item(5, 4);
        $item->setOrigData('item_id', 5);
        $this->save($item);
    }

    public function testNothingIsQueuedWithThePixelOff()
    {
        $helper = $this->createMock(MailChimpHelper::class);
        $helper->method('isPixelEnabled')->willReturn(false);
        $observer = $this->makeObserver($helper);
        $this->queue->expects($this->never())->method('push');
        $observer->execute(new Observer(['event' => new Event(['item' => $this->item(5, 1)])]));
    }

    public function testNothingIsQueuedWithoutTheLoaderScript()
    {
        $helper = $this->createMock(MailChimpHelper::class);
        $helper->method('isPixelEnabled')->willReturn(true);
        $helper->method('getPixelScriptUrl')->willReturn('');
        $observer = $this->makeObserver($helper);
        $this->queue->expects($this->never())->method('push');
        $observer->execute(new Observer(['event' => new Event(['item' => $this->item(5, 1)])]));
    }

    public function testTheCartIdComesFromTheLine()
    {
        $carts = [];
        $this->queue->method('push')->willReturnCallback(function ($payload) use (&$carts) {
            $carts[] = $payload['cartId'];
        });
        $this->save($this->item(5, 1));
        $this->assertSame(['77'], $carts);
    }

    public function testALineWhoseOptionsChangedIsNotAnAdd()
    {
        $this->queue->expects($this->never())->method('push');
        $line = $this->item(12, 2);
        $line->setData(ReconfiguredCartLine::RECONFIGURED_FLAG, true);
        $this->save($line);
    }

    public function testTheAddIsQueuedOnlyOnceTheCartHasCommitted()
    {
        $this->runNow = false;
        $queued = [];
        $this->queue->method('push')->willReturnCallback(function ($payload, $storeId) use (&$queued) {
            $queued[] = [$payload['product']['quantity'], $storeId];
        });

        $this->save($this->item(5, 2));
        $this->assertSame([], $queued, 'nothing inside the cart transaction');

        foreach ($this->pending as $callback) {
            $callback();
        }
        $this->assertSame([[2.0, 1]], $queued);
    }

    public function testTheQuantityIsTakenAtSaveTimeNotAtCommit()
    {
        $this->runNow = false;
        $queued = [];
        $this->queue->method('push')->willReturnCallback(function ($payload) use (&$queued) {
            $queued[] = $payload['product']['quantity'];
        });

        $item = $this->item(5, 5, 2);
        $this->save($item);
        // Magento refreshes the loaded data after the save.
        $item->setOrigData('qty', 5);
        foreach ($this->pending as $callback) {
            $callback();
        }
        $this->assertSame([3.0], $queued);
    }

    public function testAFailureNeverReachesTheCartWrite()
    {
        $this->queue->method('push')->willThrowException(new \RuntimeException('session gone'));
        $this->save($this->item(5, 1));
        $this->addToAssertionCount(1);
    }

    public function testEveryAddIsCountedEvenWithThePixelOff()
    {
        $helper = $this->createMock(MailChimpHelper::class);
        $helper->method('isPixelEnabled')->willReturn(false);
        $observer = $this->makeObserver($helper);
        $this->counter->expects($this->exactly(2))->method('count')->with(EventCounter::ADD_TO_CART, 1);

        $observer->execute(new Observer(['event' => new Event(['item' => $this->item(5, 1)])]));
        $observer->execute(new Observer(['event' => new Event(['item' => $this->item(6, 4, 1)])]));
    }

    public function testASaveThatAddsNothingIsNotCounted()
    {
        $this->counter->expects($this->never())->method('count');
        $merged = $this->item(8, 1);
        $merged->setData(QuoteMerge::MERGED_FLAG, true);

        $this->save($this->item(5, 2, 2));
        $this->save($merged);
    }

    public function testTheAddIsCountedOnlyOnceTheCartHasCommitted()
    {
        $this->runNow = false;
        $counted = 0;
        $this->counter->method('count')->willReturnCallback(function () use (&$counted) {
            $counted++;
        });

        $this->save($this->item(5, 1));
        $this->assertSame(0, $counted, 'nothing written inside the cart transaction');

        foreach ($this->pending as $callback) {
            $callback();
        }
        $this->assertSame(1, $counted);
    }
}
