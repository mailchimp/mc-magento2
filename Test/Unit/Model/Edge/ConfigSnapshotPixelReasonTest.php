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

namespace Ebizmarts\MailChimp\Test\Unit\Model\Edge;

use Ebizmarts\MailChimp\Helper\Data as MailChimpHelper;
use Ebizmarts\MailChimp\Model\Edge\ConfigSnapshot;
use Ebizmarts\MailChimp\Model\Service\Pixel\PixelDecision;
use Ebizmarts\MailChimp\Model\Service\Pixel\ProvisionMarks;
use PHPUnit\Framework\TestCase;

/**
 * cfg_pixel_reason: only the code, and absent when the Pixel is on or the
 * cron job has not reached the store view.
 */
class ConfigSnapshotPixelReasonTest extends TestCase
{
    /**
     * @param  bool        $on
     * @param  array|null  $mark     the job's mark, or null for none
     * @param  string|null $rules    what PixelDecision::whyItStaysOff() answers
     * @param  bool        $failing  the marks table throws
     * @return array
     */
    private function snapshot(bool $on, ?array $mark, ?string $rules = null, bool $failing = false): array
    {
        $helper = $this->getMockBuilder(MailChimpHelper::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getConfigValue', 'getMapFields'])
            ->getMock();
        $helper->method('getMapFields')->willReturn([]);

        $decision = $this->createMock(PixelDecision::class);
        $decision->method('isOn')->willReturn($on);
        $decision->method('whyItStaysOff')->willReturn($rules);

        $marks = $this->createMock(ProvisionMarks::class);
        if ($failing) {
            $marks->method('load')->willThrowException(new \RuntimeException('no table'));
        } else {
            $marks->method('load')->willReturn($mark === null ? [] : [3 => $mark]);
        }

        return (new ConfigSnapshot($helper, $decision, $marks))->forStore(3);
    }

    private function mark(string $state, ?string $reason): array
    {
        return ['state' => $state, 'reason' => $reason, 'attempts' => 1, 'next_attempt_at' => null];
    }

    public function testAbsentWhenThePixelIsOn(): void
    {
        $this->assertArrayNotHasKey('cfg_pixel_reason', $this->snapshot(true, $this->mark('retry', 'lookup_failed')));
    }

    public function testAbsentWhenTheJobHasNotReachedTheStoreView(): void
    {
        $this->assertArrayNotHasKey('cfg_pixel_reason', $this->snapshot(false, null));
    }

    public function testTheReasonOfARetry(): void
    {
        $this->assertSame('lookup_failed', $this->snapshot(false, $this->mark('retry', 'lookup_failed'))['cfg_pixel_reason']);
    }

    public function testTheReasonItWasLeftOffWith(): void
    {
        $this->assertSame('no_bound_site', $this->snapshot(false, $this->mark('off', 'no_bound_site'))['cfg_pixel_reason']);
    }

    /**
     * Turned on by the job, or found on, and off now: someone turned it off.
     */
    public function testOnOnceAndOffNowIsTurnedOff(): void
    {
        $this->assertSame('turned_off', $this->snapshot(false, $this->mark('on', null), 'turned_off')['cfg_pixel_reason']);
        $this->assertSame('turned_off', $this->snapshot(false, $this->mark('on', null), null)['cfg_pixel_reason']);
    }

    public function testOnOnceAndLockedNowIsConfigLocked(): void
    {
        $this->assertSame('config_locked', $this->snapshot(false, $this->mark('on', null), 'config_locked')['cfg_pixel_reason']);
    }

    public function testAFailureLeavesTheKeyOutAndNotTheReport(): void
    {
        $snapshot = $this->snapshot(false, null, null, true);

        $this->assertArrayNotHasKey('cfg_pixel_reason', $snapshot);
        $this->assertArrayHasKey('cfg_pixel', $snapshot);
    }
}
