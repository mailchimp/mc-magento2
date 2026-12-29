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
use Ebizmarts\MailChimp\Model\Service\Pixel\PixelDecision;
use Ebizmarts\MailChimp\Model\Service\Pixel\ProvisionResult;
use Magento\Config\Model\Config\Reader\Source\Deployed\SettingChecker;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Which store views must keep the Pixel off: a No is never overridden, and a
 * value nobody chose is not a No.
 */
class PixelDecisionTest extends TestCase
{
    private const TOGGLE = MailChimpHelper::XML_PIXEL_ENABLED_FOR_STORE;
    private const SCRIPT = MailChimpHelper::XML_PIXEL_SCRIPT_URL;
    private const URL    = 'https://chimpstatic.com/mcjs-connected/js/users/x/y.js';

    /**
     * @param  array $rows    [path, scope, value] rows that apply to store view 3
     * @param  bool|string $locked  whether env.php or config.php fixes the
     *                              toggle: true or 'stores' for the store view
     *                              (or default), 'websites' for its website
     * @param  bool  $enabled the resolved toggle
     * @param  string $script the resolved script URL
     * @return PixelDecision
     */
    private function decision(array $rows, $locked = false, bool $enabled = false, string $script = ''): PixelDecision
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('quote')->willReturnCallback(function ($v) {
            return "'" . $v . "'";
        });
        $connection->method('fetchAll')->willReturn(array_map(function ($row) {
            return ['path' => $row[0], 'scope' => $row[1], 'value' => $row[2]];
        }, $rows));

        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $checker = $this->createMock(SettingChecker::class);
        $checker->method('isReadOnly')->willReturnCallback(function ($path, $scope, $code) use ($locked) {
            $this->assertSame(self::TOGGLE, $path);
            $this->assertSame($scope === 'stores' ? 'pxtest' : 'base', $code);
            return $locked === true ? $scope === 'stores' : $locked === $scope;
        });

        $store = $this->createMock(StoreInterface::class);
        $store->method('getCode')->willReturn('pxtest');
        $store->method('getWebsiteId')->willReturn(1);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->with(3)->willReturn($store);
        $website = $this->createMock(WebsiteInterface::class);
        $website->method('getCode')->willReturn('base');
        $storeManager->method('getWebsite')->with(1)->willReturn($website);

        $helper = $this->getMockBuilder(MailChimpHelper::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['isPixelEnabled', 'getPixelScriptUrl'])
            ->getMock();
        $helper->method('isPixelEnabled')->willReturn($enabled);
        $helper->method('getPixelScriptUrl')->willReturn($script);

        return new PixelDecision($helper, $resource, $checker, $storeManager);
    }

    // ── On ───────────────────────────────────────────────────────────────────

    public function testOnNeedsTheToggleAndAScript(): void
    {
        $this->assertTrue($this->decision([], false, true, self::URL)->isOn(3));
        $this->assertFalse($this->decision([], false, true, '')->isOn(3), 'a toggle with no script renders nothing');
        $this->assertFalse($this->decision([], false, false, self::URL)->isOn(3));
    }

    // ── The four cases that stay off ─────────────────────────────────────────

    public function testCase1TheMerchantTurnedItOff(): void
    {
        $rows = [[self::TOGGLE, 'stores', '0'], [self::SCRIPT, 'stores', self::URL]];

        $this->assertSame(ProvisionResult::TURNED_OFF, $this->decision($rows)->whyItStaysOff(3));
    }

    public function testCase2ANoAtWebsiteScopeWithTheScriptSaved(): void
    {
        $rows = [[self::TOGGLE, 'websites', '0'], [self::SCRIPT, 'stores', self::URL]];

        $this->assertSame(ProvisionResult::TURNED_OFF, $this->decision($rows)->whyItStaysOff(3));
    }

    public function testCase3AZeroAtDefaultScope(): void
    {
        $rows = [[self::TOGGLE, 'default', '0']];

        $this->assertSame(ProvisionResult::TURNED_OFF, $this->decision($rows)->whyItStaysOff(3));
    }

    public function testCase4AValueFixedInEnvOrConfigPhp(): void
    {
        $this->assertSame(ProvisionResult::CONFIG_LOCKED, $this->decision([], true)->whyItStaysOff(3));
    }

    /**
     * SettingChecker never looks at a store view's website on its own, so a
     * value fixed for the website has to be asked for separately.
     */
    public function testCase4AValueFixedForTheWebsite(): void
    {
        $this->assertSame(ProvisionResult::CONFIG_LOCKED, $this->decision([], 'websites')->whyItStaysOff(3));
    }

    /**
     * Locked wins: writing would do nothing, whatever the rows say.
     */
    public function testALockedValueIsReportedAsLockedEvenWithANo(): void
    {
        $rows = [[self::TOGGLE, 'stores', '0'], [self::SCRIPT, 'stores', self::URL]];

        $this->assertSame(ProvisionResult::CONFIG_LOCKED, $this->decision($rows, true)->whyItStaysOff(3));
    }

    // ── What is not a No ─────────────────────────────────────────────────────

    /**
     * Up to 103.4.86 an untouched Save Config could write this row.
     */
    public function testAZeroAtTheStoreViewWithoutAScriptIsNotANo(): void
    {
        $this->assertNull($this->decision([[self::TOGGLE, 'stores', '0']])->whyItStaysOff(3));
    }

    public function testAZeroAtWebsiteScopeWithoutAScriptIsNotANo(): void
    {
        $this->assertNull($this->decision([[self::TOGGLE, 'websites', '0']])->whyItStaysOff(3));
    }

    /**
     * A store view connected with nothing saved for the Pixel at any scope,
     * as in a connection made through an inherited Mailchimp store.
     */
    public function testNoRowsAtAllIsNotANo(): void
    {
        $this->assertNull($this->decision([])->whyItStaysOff(3));
    }

    /**
     * Only the store view's own script counts as "it had the Pixel".
     */
    public function testAScriptAtAnotherScopeDoesNotMakeAZeroANo(): void
    {
        $rows = [[self::TOGGLE, 'stores', '0'], [self::SCRIPT, 'websites', self::URL]];

        $this->assertNull($this->decision($rows)->whyItStaysOff(3));
    }
}
