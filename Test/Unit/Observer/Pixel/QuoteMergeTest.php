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

use Ebizmarts\MailChimp\Observer\Pixel\QuoteMerge;
use Magento\Framework\DataObject;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class QuoteMergeTest extends TestCase
{
    public function testEveryLineOfTheMergedCartIsFlagged()
    {
        $lines = [new DataObject(), new DataObject()];
        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAllItems'])
            ->getMock();
        $quote->method('getAllItems')->willReturn($lines);

        $observer = new QuoteMerge($this->createMock(LoggerInterface::class));
        $observer->execute(new Observer(['event' => new Event(['quote' => $quote, 'source' => $quote])]));

        foreach ($lines as $line) {
            $this->assertTrue($line->getData(QuoteMerge::MERGED_FLAG));
        }
    }

    public function testAnEventWithoutAQuoteIsIgnored()
    {
        $observer = new QuoteMerge($this->createMock(LoggerInterface::class));
        $observer->execute(new Observer(['event' => new Event([])]));
        $this->addToAssertionCount(1);
    }
}
