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

use Ebizmarts\MailChimp\Model\Pixel\EventCounter;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class EventCounterTest extends TestCase
{
    /**
     * @var AdapterInterface|\PHPUnit\Framework\MockObject\MockObject
     */
    private $connection;

    /**
     * @var array
     */
    private $upserts = [];

    private function counter($timezoneName = 'America/Chicago')
    {
        $this->upserts = [];
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->connection->method('quoteIdentifier')->willReturnCallback(function ($name) {
            return '`' . $name . '`';
        });
        $this->connection->method('insertOnDuplicate')->willReturnCallback(function ($table, $row, $update) {
            $this->upserts[] = [$table, $row, (string)reset($update), key($update)];
            return 1;
        });

        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $timezone = $this->createMock(TimezoneInterface::class);
        $timezone->method('scopeDate')->willReturnCallback(function () use ($timezoneName) {
            return new \DateTime('2026-12-21 01:30:00', new \DateTimeZone($timezoneName));
        });

        return new EventCounter($resource, $timezone, $this->createMock(LoggerInterface::class));
    }

    public function testACountAddsOneToTodaysRowInTheStoreViewTimeZone()
    {
        $this->counter()->count(EventCounter::ADD_TO_CART, 3);

        $this->assertSame([[
            'mailchimp_pixel_event_daily',
            ['store_id' => 3, 'day' => '2026-12-21', 'add_to_cart' => 1],
            '`add_to_cart` + 1',
            'add_to_cart',
        ]], $this->upserts);
    }

    public function testAnUnknownEventIsNotCounted()
    {
        $this->counter()->count('product_viewed', 1);

        $this->assertSame([], $this->upserts);
    }

    public function testAPageEventIsCountedOncePerRequestAndStoreView()
    {
        $counter = $this->counter();
        $counter->countOncePerRequest(EventCounter::CHECKOUT_STARTED, 1);
        $counter->countOncePerRequest(EventCounter::CHECKOUT_STARTED, 1);
        $counter->countOncePerRequest(EventCounter::PURCHASED, 1);
        $counter->countOncePerRequest(EventCounter::CHECKOUT_STARTED, 2);

        $this->assertSame(
            ['checkout_started', 'purchased', 'checkout_started'],
            array_column($this->upserts, 3)
        );
    }

    public function testAFailedWriteNeverReachesThePage()
    {
        $counter = $this->counter();
        $this->connection = $this->createMock(AdapterInterface::class);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willThrowException(new \RuntimeException('db gone'));
        $timezone = $this->createMock(TimezoneInterface::class);
        $failing = new EventCounter($resource, $timezone, $this->createMock(LoggerInterface::class));

        $failing->count(EventCounter::PURCHASED, 1);
        $this->addToAssertionCount(1);
    }

    public function testADayWithoutARowReadsAsZeros()
    {
        $counter = $this->counter();
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $this->connection->method('select')->willReturn($select);
        $this->connection->method('fetchRow')->willReturn(false);

        $this->assertSame(
            ['add_to_cart' => 0, 'checkout_started' => 0, 'purchased' => 0],
            $counter->read(1, '2026-12-20')
        );
    }

    public function testADayIsReadAsIntegers()
    {
        $counter = $this->counter();
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $this->connection->method('select')->willReturn($select);
        $this->connection->method('fetchRow')
            ->willReturn(['add_to_cart' => '41', 'checkout_started' => '9', 'purchased' => '6']);

        $this->assertSame(
            ['add_to_cart' => 41, 'checkout_started' => 9, 'purchased' => 6],
            $counter->read(1, '2026-12-20')
        );
    }
}
