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

namespace Ebizmarts\MailChimp\Test\Unit\Model\Edge;

use Ebizmarts\MailChimp\Helper\Data as MailChimpHelper;
use Ebizmarts\MailChimp\Model\Edge\PixelEventReport;
use Ebizmarts\MailChimp\Model\Pixel\EventCounter;
use PHPUnit\Framework\TestCase;

class PixelEventReportTest extends TestCase
{
    /**
     * @var array
     */
    private $readDays = [];

    private function report($pixelOn, $scriptUrl, array $counts)
    {
        $helper = $this->createMock(MailChimpHelper::class);
        $helper->method('isPixelEnabled')->willReturn($pixelOn);
        $helper->method('getPixelScriptUrl')->willReturn($scriptUrl);

        $counter = $this->createMock(EventCounter::class);
        $counter->method('today')->willReturn('2026-12-21');
        $counter->method('read')->willReturnCallback(function ($storeId, $day) use ($counts) {
            $this->readDays[] = [$storeId, $day];
            return $counts;
        });

        return new PixelEventReport($helper, $counter);
    }

    private function counts($adds, $checkouts, $purchases)
    {
        return [
            EventCounter::ADD_TO_CART      => $adds,
            EventCounter::CHECKOUT_STARTED => $checkouts,
            EventCounter::PURCHASED        => $purchases,
        ];
    }

    public function testYesterdaysCountsAreSentAsTheFiveKeys()
    {
        $fields = $this->report(true, 'https://chimpstatic.com/x.js', $this->counts(41, 9, 6))->forStore(2);

        $this->assertSame([
            'px_store_id'                  => 2,
            'px_day'                       => '2026-12-20',
            'px_add_to_cart_recorded'      => 41,
            'px_checkout_started_rendered' => 9,
            'px_purchased_rendered'        => 6,
        ], $fields);
        $this->assertSame([[2, '2026-12-20']], $this->readDays);
    }

    public function testEachStoreViewSendsItsOwnIdAsAnInteger()
    {
        // Store views on one base URL share an edge identity; the id is what
        // keeps their sets apart. Store ids can arrive as strings.
        $report = $this->report(true, 'https://chimpstatic.com/x.js', $this->counts(1, 1, 1));

        $this->assertSame(1, $report->forStore(1)['px_store_id']);
        $this->assertSame(7, $report->forStore('7')['px_store_id']);
    }

    public function testTheStoreIdTravelsOnlyWithTheRestOfTheSet()
    {
        // All five or none: a Pixel-off store view sends no store id either.
        $this->assertArrayNotHasKey(
            'px_store_id',
            $this->report(false, 'https://chimpstatic.com/x.js', $this->counts(5, 5, 5))->forStore(3)
        );
        $fields = $this->report(true, 'https://chimpstatic.com/x.js', $this->counts(0, 0, 0))->forStore(3);
        $this->assertSame(
            ['px_store_id', 'px_day', 'px_add_to_cart_recorded', 'px_checkout_started_rendered', 'px_purchased_rendered'],
            array_keys($fields)
        );
    }

    public function testThePixelOnWithNoTrafficSendsRealZeros()
    {
        $fields = $this->report(true, 'https://chimpstatic.com/x.js', $this->counts(0, 0, 0))->forStore(1);

        $this->assertSame(0, $fields['px_add_to_cart_recorded']);
        $this->assertSame(0, $fields['px_checkout_started_rendered']);
        $this->assertSame(0, $fields['px_purchased_rendered']);
    }

    public function testThePixelOffSendsNothing()
    {
        $this->assertSame([], $this->report(false, 'https://chimpstatic.com/x.js', $this->counts(5, 5, 5))->forStore(1));
    }

    public function testNoLoaderScriptSendsNothing()
    {
        $this->assertSame([], $this->report(true, '  ', $this->counts(5, 5, 5))->forStore(1));
    }

    public function testCountsStayInsideTheRangeTheReceiverAccepts()
    {
        $fields = $this->report(true, 'https://chimpstatic.com/x.js', $this->counts(20000000, -3, 7))->forStore(1);

        $this->assertSame(PixelEventReport::MAX_COUNT, $fields['px_add_to_cart_recorded']);
        $this->assertSame(0, $fields['px_checkout_started_rendered']);
    }

    public function testTheDayBeforeTheFirstOfTheMonthIsTheLastOfThePrevious()
    {
        $helper = $this->createMock(MailChimpHelper::class);
        $helper->method('isPixelEnabled')->willReturn(true);
        $helper->method('getPixelScriptUrl')->willReturn('https://chimpstatic.com/x.js');
        $counter = $this->createMock(EventCounter::class);
        $counter->method('today')->willReturn('2027-03-01');
        $counter->method('read')->willReturn($this->counts(1, 1, 1));

        $fields = (new PixelEventReport($helper, $counter))->forStore(1);

        $this->assertSame('2027-02-28', $fields['px_day']);
    }

    public function testThePurgeKeepsFortyDays()
    {
        $helper = $this->createMock(MailChimpHelper::class);
        $counter = $this->createMock(EventCounter::class);
        $counter->expects($this->once())->method('purgeBefore')
            ->with(gmdate('Y-m-d', time() - 40 * 86400));

        (new PixelEventReport($helper, $counter))->purge();
    }
}
