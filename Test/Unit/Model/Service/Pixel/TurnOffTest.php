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

use Ebizmarts\MailChimp\Helper\Data as MailChimpHelper;
use Ebizmarts\MailChimp\Model\Service\Pixel\PixelStateWriter;
use Ebizmarts\MailChimp\Model\Service\Pixel\ProvisionMarks;
use Ebizmarts\MailChimp\Model\Service\Pixel\ProvisionResult;
use Ebizmarts\MailChimp\Model\Service\Pixel\TurnOff;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * A No reaches Mailchimp only when no store view sharing the Mailchimp store
 * says Yes, and always clears the store view's own saved script and marks it
 * off for the cron job.
 */
class TurnOffTest extends TestCase
{
    private const MC_STORE = 'mc-store';
    private const SITE     = 'site-foreign-id';

    /** @var string[] */
    private $calls = [];

    /** @var string[] */
    private $warned = [];

    /** @var int[] */
    private $cleared = [];

    /** @var array<int, array> the job's marks, by store view */
    private $marks = [];

    /**
     * @param array            $storeViews  id => [mailchimp store, connected, pixel]
     * @param \Throwable|null  $error       what disable-pixel throws
     * @param array|null       $storeAnswer what GET ecommerce/stores answers
     * @return TurnOff
     */
    private function turnOff(array $storeViews, ?\Throwable $error = null, ?array $storeAnswer = null): TurnOff
    {
        $this->calls = $this->warned = $this->cleared = [];

        $storeAnswer = $storeAnswer ?? ['connected_site' => ['site_foreign_id' => self::SITE]];
        $api = new class ($error, $storeAnswer, $this->calls) {
            public $ecommerce;
            private $error;
            private $calls;

            public function __construct($error, $storeAnswer, array &$calls)
            {
                $this->error = $error;
                $this->calls = &$calls;
                $this->ecommerce = new \stdClass();
                $this->ecommerce->stores = new class ($storeAnswer, $calls) {
                    private $answer;
                    private $calls;

                    public function __construct($answer, array &$calls)
                    {
                        $this->answer = $answer;
                        $this->calls = &$calls;
                    }

                    public function get($id)
                    {
                        $this->calls[] = 'GET ecommerce/stores/' . $id;
                        return $this->answer;
                    }
                };
            }

            public function call($path, $params, $method)
            {
                $this->calls[] = $method . ' ' . $path;
                if ($this->error) {
                    throw $this->error;
                }
                return [];
            }
        };

        $helper = $this->getMockBuilder(MailChimpHelper::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getApi', 'getConfigValue', 'isStoreConnected', 'log', 'getLogger'])
            ->getMock();
        $helper->method('getApi')->willReturn($api);
        $helper->method('getConfigValue')->willReturnCallback(function ($path, $storeId) use ($storeViews) {
            if ($path === MailChimpHelper::XML_MAILCHIMP_STORE) {
                return $storeViews[$storeId][0] ?? null;
            }
            if ($path === MailChimpHelper::XML_PIXEL_ENABLED_FOR_STORE) {
                return $storeViews[$storeId][2] ? '1' : '0';
            }
            return null;
        });
        $helper->method('isStoreConnected')->willReturnCallback(function ($storeId) use ($storeViews) {
            return $storeViews[$storeId][1];
        });
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function ($message) {
            $this->warned[] = $message;
        });
        $helper->method('getLogger')->willReturn($logger);

        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn(array_fill_keys(array_keys($storeViews), new \stdClass()));

        $writer = $this->createMock(PixelStateWriter::class);
        $writer->method('disable')->willReturnCallback(function ($storeId) {
            $this->cleared[] = $storeId;
        });

        $marks = $this->createMock(ProvisionMarks::class);
        $marks->method('load')->willReturnCallback(function (array $ids) {
            return array_intersect_key($this->marks, array_flip($ids));
        });
        $marks->method('markOff')->willReturnCallback(function ($storeId, $reason, $attempts) {
            $this->marks[$storeId] = ['state' => 'off', 'reason' => $reason, 'attempts' => $attempts];
        });

        return new TurnOff($helper, $storeManager, $writer, $marks);
    }

    public function testTheLastStoreViewSayingYesTurnsItOffInMailchimp(): void
    {
        $result = $this->turnOff([
            1 => [self::MC_STORE, true, false],
            2 => [self::MC_STORE, true, false],
        ])->turnOff(1);

        $this->assertSame([TurnOff::DISABLED, []], $result);
        $this->assertSame(
            ['GET ecommerce/stores/' . self::MC_STORE, 'POST /connected-sites/' . self::SITE . '/actions/disable-pixel'],
            $this->calls
        );
    }

    /**
     * Mailchimp turns the Pixel on per site, so it stays on for the store view
     * that still says Yes.
     */
    public function testAnotherStoreViewSayingYesKeepsItOnInMailchimp(): void
    {
        $result = $this->turnOff([
            1 => [self::MC_STORE, true, false],
            2 => [self::MC_STORE, true, true],
            3 => [self::MC_STORE, true, true],
        ])->turnOff(1);

        $this->assertSame([TurnOff::KEPT_FOR, [2, 3]], $result);
        $this->assertSame([], $this->calls);
    }

    public function testAStoreViewOnAnotherMailchimpStoreDoesNotCount(): void
    {
        $result = $this->turnOff([
            1 => [self::MC_STORE, true, false],
            2 => ['another-mc-store', true, true],
        ])->turnOff(1);

        $this->assertSame(TurnOff::DISABLED, $result[0]);
    }

    public function testAStoreViewNoLongerConnectedDoesNotCount(): void
    {
        $result = $this->turnOff([
            1 => [self::MC_STORE, true, false],
            2 => [self::MC_STORE, false, true],
        ])->turnOff(1);

        $this->assertSame(TurnOff::DISABLED, $result[0]);
    }

    /**
     * A later Yes provisions only a store view with no script saved, so the
     * script is cleared whatever happens in Mailchimp.
     */
    public function testTheSavedScriptIsAlwaysCleared(): void
    {
        $this->turnOff([1 => [self::MC_STORE, true, false], 2 => [self::MC_STORE, true, true]])->turnOff(1);
        $this->assertSame([1], $this->cleared);

        $this->turnOff([1 => [self::MC_STORE, true, false]])->turnOff(1);
        $this->assertSame([1], $this->cleared);

        $this->turnOff([1 => [null, false, false]])->turnOff(1);
        $this->assertSame([1], $this->cleared);
    }

    public function testAStoreViewWithNoMailchimpStoreCallsNothing(): void
    {
        $result = $this->turnOff([1 => [null, false, false]])->turnOff(1);

        $this->assertSame([TurnOff::NOT_CONNECTED, []], $result);
        $this->assertSame([], $this->calls);
    }

    public function testAMailchimpStoreWithNoBoundSiteCallsNothingMore(): void
    {
        $result = $this->turnOff([1 => [self::MC_STORE, true, false]], null, ['connected_site' => []])->turnOff(1);

        $this->assertSame([TurnOff::NO_SITE, []], $result);
        $this->assertSame(['GET ecommerce/stores/' . self::MC_STORE], $this->calls);
    }

    /**
     * @return array
     */
    public static function mailchimpFailureProvider(): array
    {
        return [
            'Mailchimp answers with an error' => [new \Mailchimp_Error('/', 'POST', '', 'Bad Request', 'nope')],
            'Mailchimp cannot be reached'     => [new \Mailchimp_HttpError('/', 'POST', '', '', 'timed out')],
        ];
    }

    /**
     * @dataProvider mailchimpFailureProvider
     */
    public function testAFailureIsReportedAndReachesTheSystemLog(\Throwable $error): void
    {
        $result = $this->turnOff([1 => [self::MC_STORE, true, false]], $error)->turnOff(1);

        $this->assertSame([TurnOff::FAILED, []], $result);
        $this->assertCount(1, $this->warned);
        $this->assertStringContainsString('could not turn it off in Mailchimp for store view 1', $this->warned[0]);
    }

    /**
     * @return array
     */
    public static function everyOutcomeProvider(): array
    {
        return [
            'turned off in Mailchimp'   => [[1 => [self::MC_STORE, true, false]], null, null],
            'kept on for another view'  => [[1 => [self::MC_STORE, true, false], 2 => [self::MC_STORE, true, true]], null, null],
            'no Mailchimp store'        => [[1 => [null, false, false]], null, null],
            'no bound site'             => [[1 => [self::MC_STORE, true, false]], null, ['connected_site' => []]],
            'Mailchimp fails'           => [
                [1 => [self::MC_STORE, true, false]],
                new \Mailchimp_Error('/', 'POST', '', 'Bad Request', 'nope'),
                null,
            ],
        ];
    }

    /**
     * Without the script, the cron job could not tell this No from a value
     * nobody chose, so the store view is marked off for it whatever Mailchimp
     * answers.
     *
     * @dataProvider everyOutcomeProvider
     */
    public function testTheStoreViewIsMarkedOffForTheJob(array $storeViews, ?\Throwable $error, ?array $answer): void
    {
        $this->marks = [];

        $this->turnOff($storeViews, $error, $answer)->turnOff(1);

        $this->assertSame([1 => ['state' => 'off', 'reason' => ProvisionResult::TURNED_OFF, 'attempts' => 0]], $this->marks);
    }

    public function testTheJobsAttemptsAreKept(): void
    {
        $this->marks = [1 => ['state' => 'retry', 'reason' => ProvisionResult::LOOKUP_FAILED, 'attempts' => 3]];

        $this->turnOff([1 => [self::MC_STORE, true, false]])->turnOff(1);

        $this->assertSame(['state' => 'off', 'reason' => ProvisionResult::TURNED_OFF, 'attempts' => 3], $this->marks[1]);
    }
}
