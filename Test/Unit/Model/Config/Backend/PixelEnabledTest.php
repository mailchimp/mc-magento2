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

namespace Ebizmarts\MailChimp\Test\Unit\Model\Config\Backend;

use Ebizmarts\MailChimp\Model\Config\Backend\PixelEnabled;
use Ebizmarts\MailChimp\Model\Service\Pixel\TurnedOffQueue;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Model\AbstractModel;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * What separates a merchant's "No" from nobody having been asked.
 *
 * The Pixel toggle renders no inherit checkbox -- it is store-view only, and
 * Magento offers the checkbox only on fields visible at a wider scope -- so
 * every Save Config at store-view scope posts this field and would write a row
 * for it. Since the Pixel is turned on when a store view connects and an
 * explicit No must never be overridden, a row that nobody chose is exactly the
 * thing that must not exist.
 */
class PixelEnabledTest extends TestCase
{
    /**
     * The backend model with the two inputs the decision reads, and nothing
     * else: Value's own constructor wants half the framework and none of it is
     * under test.
     *
     * @param  string|null $configId  the row id Magento attaches when one exists
     * @param  string      $posted
     * @param  string      $resolved  what the scope resolves to today
     * @return PixelEnabled
     */
    private function backend($configId, string $posted, string $resolved): PixelEnabled
    {
        $backend = new class ($resolved) extends PixelEnabled {
            /** @var string */
            private $resolved;

            public function __construct($resolved)
            {
                $this->resolved = $resolved;
            }

            public function getOldValue()
            {
                return $this->resolved;
            }
        };

        $events = new \ReflectionProperty(AbstractModel::class, '_eventManager');
        $events->setAccessible(true);
        $events->setValue($backend, $this->createMock(ManagerInterface::class));

        $backend->setValue($posted);

        if ($configId !== null) {
            $backend->setConfigId($configId);
        }

        return $backend;
    }

    /**
     * The case this class exists for: a section save at store-view scope that
     * posted the field without anyone touching it.
     */
    public function testAnUntouchedNoIsNotWritten(): void
    {
        $backend = $this->backend(null, '0', '0');

        $backend->beforeSave();

        $this->assertFalse($backend->isSaveAllowed(), 'an untouched No must leave no row behind');
    }

    public function testTurningThePixelOnIsWritten(): void
    {
        $backend = $this->backend(null, '1', '0');

        $backend->beforeSave();

        $this->assertTrue($backend->isSaveAllowed());
    }

    /**
     * A merchant who turned the Pixel off has a row already. Re-saving the
     * section posts the same value, which is unchanged -- but the row is theirs
     * and must survive, so the suppression must not apply here.
     */
    public function testAnExistingRowIsKeptEvenWhenTheValueIsUnchanged(): void
    {
        $backend = $this->backend('417', '0', '0');

        $backend->beforeSave();

        $this->assertTrue($backend->isSaveAllowed());
    }

    public function testTurningThePixelBackOffIsWritten(): void
    {
        $backend = $this->backend('417', '0', '1');

        $backend->beforeSave();

        $this->assertTrue($backend->isSaveAllowed());
    }

    // ── The page cache ───────────────────────────────────────────────────────

    /**
     * @param  string $posted
     * @param  string $resolved
     * @return int  how many times the page cache was marked outdated
     */
    private function pageCacheInvalidationsOnSave(string $posted, string $resolved): int
    {
        $backend = $this->backend('417', $posted, $resolved);

        $count = 0;
        $cache = $this->createMock(\Magento\Framework\App\Cache\TypeListInterface::class);
        $cache->method('invalidate')->willReturnCallback(function ($type) use (&$count) {
            if ($type === 'full_page') {
                $count++;
            }
        });
        $property = new \ReflectionProperty(\Magento\Framework\App\Config\Value::class, 'cacheTypeList');
        $property->setAccessible(true);
        $property->setValue($backend, $cache);

        $backend->afterSave();

        return $count;
    }

    /**
     * The form's No does not go through PixelStateWriter, so the backend
     * model marks the page cache itself: a page cached while the Pixel was on
     * would keep loading it.
     */
    public function testChangingThePixelMarksThePageCacheOutdated(): void
    {
        $this->assertSame(1, $this->pageCacheInvalidationsOnSave('0', '1'));
        $this->assertSame(1, $this->pageCacheInvalidationsOnSave('1', '0'));
    }

    public function testAnUnchangedSaveLeavesThePageCacheAlone(): void
    {
        $this->assertSame(0, $this->pageCacheInvalidationsOnSave('0', '0'));
    }

    // ── A change to No is queued for Mailchimp ───────────────────────

    /**
     * @return int[] the store views queued by one save
     */
    private function queuedOnSave(string $posted, string $resolved): array
    {
        $backend = $this->backend('417', $posted, $resolved);
        $backend->setScope('stores');
        $backend->setScopeId(3);

        $cache = new \ReflectionProperty(\Magento\Framework\App\Config\Value::class, 'cacheTypeList');
        $cache->setAccessible(true);
        $cache->setValue($backend, $this->createMock(\Magento\Framework\App\Cache\TypeListInterface::class));

        $queue = new TurnedOffQueue();
        $property = new \ReflectionProperty(PixelEnabled::class, 'turnedOffQueue');
        $property->setAccessible(true);
        $property->setValue($backend, $queue);

        $backend->afterSave();

        return $queue->drain();
    }

    public function testAChangeToNoIsQueued(): void
    {
        $this->assertSame([3], $this->queuedOnSave('0', '1'));
    }

    public function testAChangeToYesIsNotQueued(): void
    {
        $this->assertSame([], $this->queuedOnSave('1', '0'));
    }

    public function testAnUnchangedNoIsNotQueued(): void
    {
        $this->assertSame([], $this->queuedOnSave('0', '0'));
    }

    // ── Single-store mode ────────────────────────────────────────────

    /**
     * The backend model as Magento hands it over in single-store mode, after
     * `_checkSingleStoreMode()` has moved it to website scope.
     *
     * @param  bool        $singleStoreMode
     * @param  string|null $configId  the row id looked up for the page's scope
     * @return PixelEnabled
     */
    private function atWebsiteScope(bool $singleStoreMode, $configId, string $posted, string $resolved): PixelEnabled
    {
        $backend = $this->backend($configId, $posted, $resolved);
        $backend->setScope('websites');
        $backend->setScopeId(1);
        $backend->setScopeCode('base');

        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturn(1);
        $store->method('getCode')->willReturn('default');

        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('isSingleStoreMode')->willReturn($singleStoreMode);
        $storeManager->method('getDefaultStoreView')->willReturn($store);

        $property = new \ReflectionProperty(PixelEnabled::class, 'storeManager');
        $property->setAccessible(true);
        $property->setValue($backend, $storeManager);

        return $backend;
    }

    /**
     * The fix: the No is saved where the Pixel's on state is, so it wins.
     */
    public function testSingleStoreModeSavesTheChoiceAtTheStoreView(): void
    {
        $backend = $this->atWebsiteScope(true, null, '0', '1');

        $backend->beforeSave();

        $this->assertSame('stores', $backend->getScope());
        $this->assertSame(1, $backend->getScopeId());
        $this->assertSame('default', $backend->getScopeCode());
        $this->assertTrue($backend->isSaveAllowed(), 'a No over a Pixel that is on must be written');
    }

    /**
     * The row id Magento attached belongs to the page's scope -- here a `0`
     * set at default scope -- and must not be reused for the store-view row,
     * or the save would rewrite that row instead.
     */
    public function testSingleStoreModeDoesNotReuseTheRowIdOfAnotherScope(): void
    {
        $backend = $this->atWebsiteScope(true, '88', '0', '1');

        $backend->beforeSave();

        $this->assertNull($backend->getConfigId());
        $this->assertTrue($backend->isSaveAllowed());
    }

    /**
     * The untouched-save rule still holds once moved: posting what the store
     * view already resolves to, with no row there, writes nothing.
     */
    public function testSingleStoreModeStillSkipsAnUntouchedSave(): void
    {
        $backend = $this->atWebsiteScope(true, null, '0', '0');

        $backend->beforeSave();

        $this->assertFalse($backend->isSaveAllowed());
    }

    /**
     * A website-scope save on an install with several store views is not
     * this case, and is left where Magento put it.
     */
    public function testWebsiteScopeOutsideSingleStoreModeIsLeftAlone(): void
    {
        $backend = $this->atWebsiteScope(false, '88', '0', '0');

        $backend->beforeSave();

        $this->assertSame('websites', $backend->getScope());
        $this->assertSame('88', $backend->getConfigId());
    }
}
