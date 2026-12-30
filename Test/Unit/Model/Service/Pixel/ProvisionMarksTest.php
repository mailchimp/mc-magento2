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

namespace Ebizmarts\MailChimp\Test\Unit\Model\Service\Pixel;

use Ebizmarts\MailChimp\Model\Service\Pixel\ProvisionMarks;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;

class ProvisionMarksTest extends TestCase
{
    /**
     * Only the mark a No left goes: a store view marked off for another
     * reason, or marked on or for a retry, keeps its mark.
     */
    public function testClearingAfterAYesDropsOnlyTheMarkANoLeft(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects($this->once())->method('delete')->with(
            'prefix_mailchimp_pixel_provision',
            ['store_id = ?' => 3, 'state = ?' => 'off', 'reason = ?' => 'turned_off']
        );

        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->with('mailchimp_pixel_provision')->willReturn('prefix_mailchimp_pixel_provision');

        (new ProvisionMarks($resource))->clearTurnedOff(3);
    }
}
