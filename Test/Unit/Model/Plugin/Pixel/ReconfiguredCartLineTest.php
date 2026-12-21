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

namespace Ebizmarts\MailChimp\Test\Unit\Model\Plugin\Pixel;

use Ebizmarts\MailChimp\Model\Plugin\Pixel\ReconfiguredCartLine;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item as QuoteItem;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ReconfiguredCartLineTest extends TestCase
{
    private function line($id)
    {
        $item = $this->getMockBuilder(QuoteItem::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId'])
            ->getMock();
        $item->method('getId')->willReturn($id);

        return $item;
    }

    private function plugin()
    {
        return new ReconfiguredCartLine($this->createMock(LoggerInterface::class));
    }

    public function testALineThatTookTheProductUnderNewOptionsIsFlagged()
    {
        // A new line has no id yet; a line that already had those options has another id.
        foreach ([null, 31] as $newId) {
            $result = $this->line($newId);
            $returned = $this->plugin()->afterUpdateItem($this->createMock(Quote::class), $result, 30);

            $this->assertSame($result, $returned);
            $this->assertTrue((bool)$result->getData(ReconfiguredCartLine::RECONFIGURED_FLAG));
        }
    }

    public function testTheSameLineKeptIsNotFlagged()
    {
        // Same options, only the quantity edited: a raise is still an add.
        $result = $this->line(30);
        $this->plugin()->afterUpdateItem($this->createMock(Quote::class), $result, '30');

        $this->assertNull($result->getData(ReconfiguredCartLine::RECONFIGURED_FLAG));
    }

    public function testAnythingButALineIsHandedBackUntouched()
    {
        $this->assertSame('error', $this->plugin()->afterUpdateItem($this->createMock(Quote::class), 'error', 30));
    }
}
