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
use Ebizmarts\MailChimp\Model\Service\Admin\ConnectedSiteProvisioner;
use Ebizmarts\MailChimp\Model\Service\Pixel\DefaultOn;
use Ebizmarts\MailChimp\Model\Service\Pixel\PixelDecision;
use Ebizmarts\MailChimp\Model\Service\Pixel\PixelStateWriter;
use Ebizmarts\MailChimp\Model\Service\Pixel\ProvisionMarks;
use Ebizmarts\MailChimp\Model\Service\Pixel\ProvisionResult;
use Ebizmarts\MailChimp\Model\Service\Pixel\RetryPolicy;
use Ebizmarts\MailChimp\Model\Service\Pixel\TurnOff;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\Notification\NotifierInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * The cron job that turns the Pixel on for connected store views, once each.
 */
class DefaultOnTest extends TestCase
{
    private const NOW = 1_800_000_000;

    /** @var ProvisionMarks in memory */
    private $marks;

    /** @var array<int, string> store view => what provision() answers, or 'throw' */
    private $answers = [];

    /** @var int[] store views provision() was called for */
    private $provisioned = [];

    /** @var array<int, string> store view => why it stays off */
    private $stayOff = [];

    /** @var int[] store views already on */
    private $on = [];

    /** @var int */
    private $cacheCleans = 0;

    /** @var int */
    private $pageCacheInvalidations = 0;

    /** @var int[] store views that are disabled */
    private $inactive = [];

    /** @var array[] notifications: [title, description] */
    private $notices = [];

    /** @var string[] */
    private $warnings = [];

    protected function setUp(): void
    {
        $this->marks = new class extends ProvisionMarks {
            public $rows = [];

            public function __construct()
            {
            }

            public function load(array $storeIds): array
            {
                return array_intersect_key($this->rows, array_flip($storeIds));
            }

            public function markOn(int $storeId, int $attempts): void
            {
                $this->rows[$storeId] = ['state' => 'on', 'reason' => null, 'attempts' => $attempts, 'next_attempt_at' => null];
            }

            public function markOff(int $storeId, string $reason, int $attempts): void
            {
                $this->rows[$storeId] = ['state' => 'off', 'reason' => $reason, 'attempts' => $attempts, 'next_attempt_at' => null];
            }

            public function markRetry(int $storeId, string $reason, int $attempts, int $nextAttemptAt): void
            {
                $this->rows[$storeId] = ['state' => 'retry', 'reason' => $reason, 'attempts' => $attempts, 'next_attempt_at' => $nextAttemptAt];
            }

            public function clearTurnedOff(int $storeId): void
            {
                if (($this->rows[$storeId]['state'] ?? null) === 'off'
                    && $this->rows[$storeId]['reason'] === 'turned_off'
                ) {
                    unset($this->rows[$storeId]);
                }
            }
        };
    }

    /**
     * @param  int[] $connected  store view ids connected to Mailchimp
     * @param  int[] $all        every store view id; defaults to $connected
     * @return DefaultOn
     */
    private function job(array $connected, array $all = []): DefaultOn
    {
        $stores = [];
        foreach ($all ?: $connected as $id) {
            $store = $this->createMock(Store::class);
            $store->method('getName')->willReturn('View ' . $id);
            $store->method('getBaseUrl')->willReturn('https://shop' . $id . '.example.com/');
            $store->method('getIsActive')->willReturn(in_array($id, $this->inactive, true) ? '0' : '1');
            $stores[$id] = $store;
        }

        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn($stores);

        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function ($m) {
            $this->warnings[] = $m;
        });

        $helper = $this->getMockBuilder(MailChimpHelper::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['isStoreConnected', 'getConfigValue', 'log', 'getLogger'])
            ->getMock();
        $helper->method('isStoreConnected')->willReturnCallback(function ($id) use ($connected) {
            return in_array($id, $connected, true);
        });
        $helper->method('getConfigValue')->willReturn('mc-store');
        $helper->method('getLogger')->willReturn($logger);

        $decision = $this->createMock(PixelDecision::class);
        $decision->method('isOn')->willReturnCallback(function ($id) {
            return in_array($id, $this->on, true);
        });
        $decision->method('whyItStaysOff')->willReturnCallback(function ($id) {
            return $this->stayOff[$id] ?? null;
        });

        $provisioner = $this->createMock(ConnectedSiteProvisioner::class);
        $provisioner->method('provision')->willReturnCallback(
            function ($id, $mcStore, $domain, $boundSiteOnly, $cleanCache) {
                $this->assertSame('mc-store', $mcStore);
                $this->assertSame('shop' . $id . '.example.com', $domain);
                $this->assertTrue($boundSiteOnly, 'only the bound site, as on a new connection');
                $this->assertFalse($cleanCache, 'the cache is cleaned once per run');
                $this->provisioned[] = $id;
                $answer = $this->answers[$id] ?? ProvisionResult::ENABLED;
                if ($answer === 'throw') {
                    throw new \RuntimeException('boom');
                }
                return $answer;
            }
        );

        $cache = $this->createMock(TypeListInterface::class);
        $cache->method('cleanType')->willReturnCallback(function ($type) {
            $this->assertSame('config', $type);
            $this->cacheCleans++;
        });
        $cache->method('invalidate')->willReturnCallback(function ($type) {
            $this->assertSame('full_page', $type, 'the page cache is marked outdated, not emptied');
            $this->pageCacheInvalidations++;
        });

        $notifier = $this->createMock(NotifierInterface::class);
        $notifier->method('addNotice')->willReturnCallback(function ($title, $description) {
            $this->notices[] = [$title, $description];
        });

        return new DefaultOn(
            $storeManager,
            $helper,
            $decision,
            $this->marks,
            new RetryPolicy(),
            $provisioner,
            $cache,
            $notifier
        );
    }

    // ── What each store view gets ────────────────────────────────────────────

    public function testAConnectedStoreViewWithThePixelOffIsTurnedOnAndMarked(): void
    {
        $this->job([1])->run(self::NOW);

        $this->assertSame([1], $this->provisioned);
        $this->assertSame('on', $this->marks->rows[1]['state']);
        $this->assertSame(1, $this->marks->rows[1]['attempts']);
    }

    public function testAStoreViewAlreadyOnIsOnlyMarked(): void
    {
        $this->on = [1];

        $this->job([1])->run(self::NOW);

        $this->assertSame([], $this->provisioned);
        $this->assertSame('on', $this->marks->rows[1]['state']);
        $this->assertSame(0, $this->cacheCleans);
        $this->assertSame([], $this->notices);
    }

    /**
     * @return array
     */
    public static function stayOffProvider(): array
    {
        return [[ProvisionResult::TURNED_OFF], [ProvisionResult::CONFIG_LOCKED]];
    }

    /**
     * @dataProvider stayOffProvider
     */
    public function testAStoreViewThatMustStayOffIsMarkedOffForGood(string $why): void
    {
        $this->stayOff = [1 => $why];

        $this->job([1])->run(self::NOW);

        $this->assertSame([], $this->provisioned);
        $this->assertSame(['state' => 'off', 'reason' => $why, 'attempts' => 0, 'next_attempt_at' => null], $this->marks->rows[1]);
    }

    public function testAStoreViewThatIsNotConnectedIsLeftAlone(): void
    {
        $this->job([1], [1, 2])->run(self::NOW);

        $this->assertSame([1], $this->provisioned);
        $this->assertArrayNotHasKey(2, $this->marks->rows);
    }

    // ── Once per store view ──────────────────────────────────────────────────

    /**
     * A merchant who turns the Pixel off after the job turned it on keeps it
     * off: a store view with a final mark is not looked at again.
     */
    public function testAStoreViewWithAFinalMarkIsNeverTriedAgain(): void
    {
        $this->marks->rows[1] = ['state' => 'on', 'reason' => null, 'attempts' => 1, 'next_attempt_at' => null];
        $this->marks->rows[2] = ['state' => 'off', 'reason' => 'no_bound_site', 'attempts' => 4, 'next_attempt_at' => null];

        $this->job([1, 2])->run(self::NOW);

        $this->assertSame([], $this->provisioned);
    }

    /**
     * @return array
     */
    public static function beforeTheJobProvider(): array
    {
        return [
            'no mark yet'  => [null],
            'a due retry'  => [
                ['state' => 'retry', 'reason' => 'lookup_failed', 'attempts' => 2, 'next_attempt_at' => self::NOW - 1],
            ],
        ];
    }

    /**
     * A No clears the store view's script, so PixelDecision sees a `0` that
     * nobody chose (whyItStaysOff() answers null here). The job keeps the No
     * because of the mark TurnOff leaves.
     *
     * @dataProvider beforeTheJobProvider
     */
    public function testANoSavedBeforeTheJobHandledTheStoreViewIsKept(?array $mark): void
    {
        if ($mark !== null) {
            $this->marks->rows[1] = $mark;
        }

        $this->turnOff()->turnOff(1);
        $this->job([1, 2])->run(self::NOW);

        $this->assertNotContains(1, $this->provisioned);
        $this->assertSame('off', $this->marks->rows[1]['state']);
        $this->assertSame(ProvisionResult::TURNED_OFF, $this->marks->rows[1]['reason']);
        $this->assertSame($mark['attempts'] ?? 0, $this->marks->rows[1]['attempts']);
    }

    /**
     * The No, then a Yes whose enable-pixel failed: ConfigObserver dropped the
     * mark, so the job takes the store view up again.
     */
    public function testAYesAfterANoHandsTheStoreViewBackToTheJob(): void
    {
        $this->turnOff()->turnOff(1);
        $this->marks->clearTurnedOff(1);
        $this->job([1, 2])->run(self::NOW);

        $this->assertContains(1, $this->provisioned);
        $this->assertSame('on', $this->marks->rows[1]['state']);
    }

    /**
     * Store views 1 and 2 share a Mailchimp store and 2 says Yes, so the No
     * on 1 calls nothing in Mailchimp.
     *
     * @return TurnOff
     */
    private function turnOff(): TurnOff
    {
        $helper = $this->getMockBuilder(MailChimpHelper::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getApi', 'getConfigValue', 'isStoreConnected', 'log', 'getLogger'])
            ->getMock();
        $helper->expects($this->never())->method('getApi');
        $helper->method('getConfigValue')->willReturnCallback(function ($path, $id) {
            if ($path === MailChimpHelper::XML_PIXEL_ENABLED_FOR_STORE) {
                return $id === 2 ? '1' : '0';
            }
            return 'mc-store';
        });
        $helper->method('isStoreConnected')->willReturn(true);

        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn([1 => new \stdClass(), 2 => new \stdClass()]);

        return new TurnOff($helper, $storeManager, $this->createMock(PixelStateWriter::class), $this->marks);
    }

    // ── Retries ──────────────────────────────────────────────────────────────

    public function testAFailureIsKeptAndScheduled(): void
    {
        $this->answers = [1 => ProvisionResult::LOOKUP_FAILED];

        $this->job([1])->run(self::NOW);

        $this->assertSame(
            ['state' => 'retry', 'reason' => 'lookup_failed', 'attempts' => 1, 'next_attempt_at' => self::NOW + 900],
            $this->marks->rows[1]
        );
        $this->assertCount(1, $this->warnings, 'the reason reaches the system log');
    }

    public function testARetryThatIsNotDueYetIsSkipped(): void
    {
        $this->marks->rows[1] = ['state' => 'retry', 'reason' => 'lookup_failed', 'attempts' => 1, 'next_attempt_at' => self::NOW + 1];

        $this->job([1])->run(self::NOW);

        $this->assertSame([], $this->provisioned);
    }

    public function testADueRetryContinuesTheCount(): void
    {
        $this->marks->rows[1] = ['state' => 'retry', 'reason' => 'lookup_failed', 'attempts' => 2, 'next_attempt_at' => self::NOW];
        $this->answers = [1 => ProvisionResult::ENABLE_FAILED];

        $this->job([1])->run(self::NOW);

        $this->assertSame(
            ['state' => 'retry', 'reason' => 'enable_failed', 'attempts' => 3, 'next_attempt_at' => self::NOW + 14400],
            $this->marks->rows[1]
        );
    }

    public function testTheLastFailedAttemptLeavesItOffWithTheReason(): void
    {
        $this->marks->rows[1] = ['state' => 'retry', 'reason' => 'enable_failed', 'attempts' => 5, 'next_attempt_at' => self::NOW];
        $this->answers = [1 => ProvisionResult::NO_SCRIPT_URL];

        $this->job([1])->run(self::NOW);

        $this->assertSame(
            ['state' => 'off', 'reason' => 'no_script_url', 'attempts' => 6, 'next_attempt_at' => null],
            $this->marks->rows[1]
        );
    }

    public function testNoBoundSiteStopsAfterItsOwnLimit(): void
    {
        $this->marks->rows[1] = ['state' => 'retry', 'reason' => 'no_bound_site', 'attempts' => 3, 'next_attempt_at' => self::NOW];
        $this->answers = [1 => ProvisionResult::NO_BOUND_SITE];

        $this->job([1])->run(self::NOW);

        $this->assertSame('off', $this->marks->rows[1]['state']);
        $this->assertSame(4, $this->marks->rows[1]['attempts']);
    }

    public function testAnErrorIsCaughtRetriedAndDoesNotStopTheOthers(): void
    {
        $this->answers = [1 => 'throw'];

        $this->job([1, 2])->run(self::NOW);

        $this->assertSame([1, 2], $this->provisioned);
        $this->assertSame('retry', $this->marks->rows[1]['state']);
        $this->assertSame('error', $this->marks->rows[1]['reason']);
        $this->assertSame('on', $this->marks->rows[2]['state']);
    }

    // ── Per run ──────────────────────────────────────────────────────────────

    public function testTheCacheIsCleanedOnceAndOneNotificationNamesEveryStoreView(): void
    {
        $this->answers = [3 => ProvisionResult::NO_BOUND_SITE];

        $this->job([1, 2, 3])->run(self::NOW);

        $this->assertSame(1, $this->cacheCleans);
        $this->assertSame(1, $this->pageCacheInvalidations);
        $this->assertCount(1, $this->notices);
        $this->assertStringContainsString('View 1, View 2', $this->notices[0][1]);
        $this->assertStringNotContainsString('View 3', $this->notices[0][1]);
        $this->assertStringContainsString('set Pixel Enabled to No', $this->notices[0][1]);
    }

    public function testNothingWrittenMeansNoCacheCleanAndNoNotification(): void
    {
        $this->answers = [1 => ProvisionResult::LOOKUP_FAILED];

        $this->job([1])->run(self::NOW);

        $this->assertSame(0, $this->cacheCleans);
        $this->assertSame(0, $this->pageCacheInvalidations);
        $this->assertSame([], $this->notices);
    }

    /**
     * A disabled store view is not turned on nor named in the notification,
     * and gets no mark, so it is handled once it is enabled.
     */
    public function testADisabledStoreViewIsSkippedWithoutAMark(): void
    {
        $this->inactive = [2];

        $this->job([1, 2])->run(self::NOW);

        $this->assertSame([1], $this->provisioned);
        $this->assertArrayNotHasKey(2, $this->marks->rows);
        $this->assertStringNotContainsString('View 2', $this->notices[0][1]);

        $this->inactive = [];
        $this->provisioned = [];
        $this->job([1, 2])->run(self::NOW + 600);

        $this->assertSame([2], $this->provisioned, 'enabled later, it is handled on the next run');
    }

    public function testARunTakesABatchAndTheRestComeNextTime(): void
    {
        $ids = range(1, DefaultOn::BATCH_SIZE + 5);

        $this->job($ids)->run(self::NOW);
        $this->assertCount(DefaultOn::BATCH_SIZE, $this->provisioned);

        $this->provisioned = [];
        $this->job($ids)->run(self::NOW + 600);
        $this->assertSame(range(DefaultOn::BATCH_SIZE + 1, DefaultOn::BATCH_SIZE + 5), $this->provisioned);
    }
}
