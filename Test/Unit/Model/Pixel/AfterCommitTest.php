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

use Ebizmarts\MailChimp\Model\Pixel\AfterCommit;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Quote\Model\ResourceModel\Quote\Item as QuoteItemResource;
use PHPUnit\Framework\TestCase;

class AfterCommitTest extends TestCase
{
    private function resource($level, &$attached)
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('getTransactionLevel')->willReturn($level);
        $resource = $this->createMock(QuoteItemResource::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('addCommitCallback')->willReturnCallback(function ($callback) use (&$attached, $resource) {
            $attached[] = $callback;
            return $resource;
        });

        return $resource;
    }

    public function testInsideATransactionItWaitsForTheCommit()
    {
        $attached = [];
        $ran = false;
        (new AfterCommit($this->resource(2, $attached)))->run(function () use (&$ran) {
            $ran = true;
        });

        $this->assertFalse($ran);
        $this->assertCount(1, $attached);
    }

    public function testWithNoTransactionOpenItRunsAtOnce()
    {
        $attached = [];
        $ran = false;
        (new AfterCommit($this->resource(0, $attached)))->run(function () use (&$ran) {
            $ran = true;
        });

        $this->assertTrue($ran);
        $this->assertSame([], $attached);
    }
}
