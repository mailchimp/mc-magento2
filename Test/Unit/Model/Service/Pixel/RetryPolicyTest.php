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

use Ebizmarts\MailChimp\Model\Service\Pixel\ProvisionResult;
use Ebizmarts\MailChimp\Model\Service\Pixel\RetryPolicy;
use PHPUnit\Framework\TestCase;

class RetryPolicyTest extends TestCase
{
    private const NOW = 1_800_000_000;

    /**
     * @return array
     */
    public static function failureProvider(): array
    {
        return [
            [ProvisionResult::LOOKUP_FAILED],
            [ProvisionResult::ENABLE_FAILED],
            [ProvisionResult::NO_SCRIPT_URL],
            [ProvisionResult::ERROR],
        ];
    }

    /**
     * @dataProvider failureProvider
     */
    public function testAFailureIsTriedAgainWithGrowingWaitsThenStops(string $reason): void
    {
        $policy = new RetryPolicy();

        $waits = [];
        for ($attempts = 1; $attempts <= 5; $attempts++) {
            $waits[] = $policy->nextAttemptAt($reason, $attempts, self::NOW) - self::NOW;
        }

        $this->assertSame([900, 3600, 14400, 43200, 86400], $waits);
        $this->assertNull($policy->nextAttemptAt($reason, 6, self::NOW), 'six attempts is the limit');
    }

    public function testNoBoundSiteIsTriedAFewMoreTimes(): void
    {
        $policy = new RetryPolicy();

        $this->assertSame(self::NOW + 3600, $policy->nextAttemptAt(ProvisionResult::NO_BOUND_SITE, 1, self::NOW));
        $this->assertSame(self::NOW + 21600, $policy->nextAttemptAt(ProvisionResult::NO_BOUND_SITE, 2, self::NOW));
        $this->assertSame(self::NOW + 86400, $policy->nextAttemptAt(ProvisionResult::NO_BOUND_SITE, 3, self::NOW));
        $this->assertNull($policy->nextAttemptAt(ProvisionResult::NO_BOUND_SITE, 4, self::NOW), 'four attempts is the limit');
    }

    public function testNoAttemptMeansNoSchedule(): void
    {
        $this->assertNull((new RetryPolicy())->nextAttemptAt(ProvisionResult::ERROR, 0, self::NOW));
    }
}
