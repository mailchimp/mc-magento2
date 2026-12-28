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
use PHPUnit\Framework\TestCase;

/**
 * The configuration snapshot that replaces the support-log lane.
 *
 * Two things are pinned here that the lane it replaces got wrong, and one that
 * the receiving side cannot protect us from.
 */
class ConfigSnapshotTest extends TestCase
{
    /** @var array every (path, storeId) the snapshot asked for */
    private $asked = [];

    /**
     * @param  array $values  config path => value
     * @param  array $map     resolved merge-field map, as getMapFields returns it
     * @return ConfigSnapshot
     */
    private function snapshot(array $values, array $map = [])
    {
        $this->asked = [];
        $test = $this;

        $helper = $this->getMockBuilder(MailChimpHelper::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getConfigValue', 'getMapFields'])
            ->getMock();

        $helper->method('getMapFields')->willReturn($map);

        $helper->method('getConfigValue')->willReturnCallback(
            function ($path, $storeId = null) use ($values, $test) {
                $test->recordAsk($path, $storeId);

                return array_key_exists($path, $values) ? $values[$path] : null;
            }
        );

        // The Pixel reason has its own tests; here it is on, so the key is absent.
        $decision = $this->createMock(\Ebizmarts\MailChimp\Model\Service\Pixel\PixelDecision::class);
        $decision->method('isOn')->willReturn(true);

        return new ConfigSnapshot(
            $helper,
            $decision,
            $this->createMock(\Ebizmarts\MailChimp\Model\Service\Pixel\ProvisionMarks::class)
        );
    }

    /**
     * @param string $path
     * @param mixed  $storeId
     */
    public function recordAsk($path, $storeId)
    {
        $this->asked[$path] = $storeId;
    }

    /**
     * The receiving whitelist takes a type and a cap per key and has no path
     * into a nested object, so anything nested would arrive, be accepted, and
     * be dropped.
     */
    public function testEveryValueIsAScalar()
    {
        $snapshot = $this->snapshot([
            MailChimpHelper::XML_POPUP_FORM          => 1,
            MailChimpHelper::XML_PATH_WEBHOOK_ACTIVE => 1,
        ])->forStore(1);

        $this->assertNotEmpty($snapshot);
        foreach ($snapshot as $key => $value) {
            $this->assertTrue(
                $value === null || is_scalar($value),
                "$key is not a scalar, so the receiver would drop it"
            );
        }
    }

    /**
     * @return array
     */
    public static function storeScopedProvider()
    {
        return [
            // The two the old lane read at default scope while every other
            // line in the same block passed the store id. A multi-store-view
            // install reported the default's value on every view.
            'the webhook delete action' => [MailChimpHelper::XML_PATH_WEBHOOK_DELETE],
            'whether groups are shown'  => [MailChimpHelper::XML_INTEREST_IN_SUCCESS],
            // And a control from the same block, which was always right.
            'the audience'              => [MailChimpHelper::XML_PATH_LIST],
        ];
    }

    /**
     * @dataProvider storeScopedProvider
     * @param string $path
     */
    public function testEverySettingIsReadAtTheStoreView($path)
    {
        $this->snapshot([MailChimpHelper::XML_PATH_WEBHOOK_ACTIVE => 1])->forStore(7);

        $this->assertArrayHasKey($path, $this->asked, "$path was never read");
        $this->assertSame(7, $this->asked[$path], "$path was read at the wrong scope");
    }

    /**
     * The receiver truncates an over-length string rather than refusing it, so
     * merchant HTML would be stored as a fragment ending mid-tag: something
     * that looks like content, is not, and reads as real a year later.
     */
    public function testMerchantHtmlIsReportedAsPresenceNeverAsContent()
    {
        $html = '<p>' . str_repeat('a', 2000) . '</p>';
        $snapshot = $this->snapshot([
            MailChimpHelper::XML_INTEREST_SUCCESS_HTML_BEFORE => $html,
            MailChimpHelper::XML_INTEREST_SUCCESS_HTML_AFTER  => '   ',
        ])->forStore(1);

        $this->assertTrue($snapshot['cfg_group_description_set']);
        $this->assertFalse($snapshot['cfg_success_message_set'], 'whitespace is not a customisation');

        foreach ($snapshot as $value) {
            $this->assertStringNotContainsString(
                'aaaa',
                (string)$value,
                'the snapshot is carrying merchant-authored text'
            );
        }
    }

    /**
     * A popup url with no popup, or a delete action with no webhook, describes
     * nothing that is in effect and would be read as if it were.
     */
    public function testSettingsThatDependOnAToggleAreAbsentWhenItIsOff()
    {
        $off = $this->snapshot([])->forStore(1);
        $this->assertArrayNotHasKey('cfg_popup_url', $off);
        $this->assertArrayNotHasKey('cfg_delete_action', $off);

        $on = $this->snapshot([
            MailChimpHelper::XML_POPUP_FORM          => 1,
            MailChimpHelper::XML_POPUP_URL           => 'https://example.test/popup',
            MailChimpHelper::XML_PATH_WEBHOOK_ACTIVE => 1,
            MailChimpHelper::XML_PATH_WEBHOOK_DELETE => '2',
        ])->forStore(1);
        $this->assertSame('https://example.test/popup', $on['cfg_popup_url']);
        $this->assertSame('2', $on['cfg_delete_action']);
    }

    /**
     * @param  int    $count
     * @param  string $tag
     * @return array
     */
    private function pairs($count, $tag = 'F')
    {
        $map = [];
        for ($i = 1; $i <= $count; $i++) {
            $map[] = ['customer_field' => 'attribute_' . $i, 'mailchimp' => $tag . $i];
        }

        return $map;
    }

    /**
     * Pairs, not a count. "Twelve fields mapped" does not say whether
     * `firstname -> FNAME` is one of them, and that is the question this
     * snapshot exists to answer.
     */
    public function testTheFieldMapIsCarriedAsPairs()
    {
        $snapshot = $this->snapshot([], [
            ['customer_field' => 'firstname', 'mailchimp' => 'FNAME'],
            ['customer_field' => 'lastname',  'mailchimp' => 'LNAME'],
        ])->forStore(1);

        $this->assertSame('firstname:FNAME,lastname:LNAME', $snapshot['cfg_field_map']);
        $this->assertSame(2, $snapshot['cfg_field_map_n']);
    }

    /**
     * The receiving side truncates an over-length string rather than refusing
     * it, so a list cut mid-pair would arrive looking like a complete map that
     * happens to end on `firstna`. Whole pairs go, and the count beside it is
     * what says some did.
     */
    public function testALongMapIsTrimmedByWholePairsAndSaysSo()
    {
        $offered = 60;
        $snapshot = $this->snapshot([], $this->pairs($offered))->forStore(1);

        $this->assertLessThanOrEqual(512, strlen($snapshot['cfg_field_map']));
        $this->assertSame($offered, $snapshot['cfg_field_map_n'], 'the offered count must survive the trim');

        $carried = explode(',', $snapshot['cfg_field_map']);
        $this->assertLessThan($offered, count($carried), 'this map should not have fit');
        foreach ($carried as $pair) {
            $this->assertMatchesRegularExpression('/^attribute_\d+:F\d+$/', $pair, 'a pair was cut in half');
        }
    }

    /**
     * An attribute that was mapped and later deleted leaves its id in the
     * stored map, and the resolver hands back a null attribute code for it.
     * `:GHOST` is well formed enough to store and names nothing -- the same
     * shape as every other "valid and meaningless" value found this week.
     */
    public function testAHalfEmptyPairIsDroppedRatherThanCarried()
    {
        $snapshot = $this->snapshot([], [
            ['customer_field' => 'firstname', 'mailchimp' => 'FNAME'],
            ['customer_field' => null,        'mailchimp' => 'GHOST'],
            ['customer_field' => 'lastname',  'mailchimp' => ''],
        ])->forStore(1);

        $this->assertSame('firstname:FNAME', $snapshot['cfg_field_map']);
        $this->assertSame(1, $snapshot['cfg_field_map_n'], 'the count reports what is carryable, not what was stored');
    }

    /**
     * One entry longer than the whole budget leaves nothing to carry, and the
     * count is what still says something was there.
     */
    public function testAnEntryTooLongForTheBudgetLeavesTheCount()
    {
        $snapshot = $this->snapshot([], [
            ['customer_field' => str_repeat('a', 600), 'mailchimp' => 'FNAME'],
        ])->forStore(1);

        $this->assertArrayNotHasKey('cfg_field_map', $snapshot);
        $this->assertSame(1, $snapshot['cfg_field_map_n']);
    }

    /**
     * array_filter() without a callback drops "0", and a rule that depends on
     * Mailchimp ids never being numeric is a rule waiting to be wrong.
     */
    public function testAnIdOfZeroSurvivesTheInterestList()
    {
        $snapshot = $this->snapshot([
            MailChimpHelper::XML_INTEREST => '0,abc123, ,def456',
        ])->forStore(1);

        $this->assertSame('0,abc123,def456', $snapshot['cfg_interest']);
        $this->assertSame(3, $snapshot['cfg_interest_n']);
    }

    /**
     * Nothing mapped is a fact worth reporting, and it is not the same as an
     * installation that does not report the map at all.
     */
    public function testNothingMappedIsACountOfZeroAndNoList()
    {
        $snapshot = $this->snapshot([])->forStore(1);

        $this->assertSame(0, $snapshot['cfg_field_map_n']);
        $this->assertArrayNotHasKey('cfg_field_map', $snapshot);
        $this->assertSame(0, $snapshot['cfg_interest_n']);
        $this->assertArrayNotHasKey('cfg_interest', $snapshot);
    }

    /**
     * Interest groups are stored as a comma-separated list of ids. Read from
     * configuration, never through Helper::getInterest(), which resolves them
     * against Mailchimp -- a call this must never make.
     */
    public function testInterestGroupsAreCarriedWithTheirCount()
    {
        $snapshot = $this->snapshot([
            MailChimpHelper::XML_INTEREST => 'abc123,def456,ghi789',
        ])->forStore(1);

        $this->assertSame('abc123,def456,ghi789', $snapshot['cfg_interest']);
        $this->assertSame(3, $snapshot['cfg_interest_n']);
    }

    /**
     * An unset setting and an empty one are the same thing to anyone reading
     * this, and a key costs a column on every row of every install.
     */
    public function testAnEmptySettingIsNullRatherThanAnEmptyString()
    {
        $snapshot = $this->snapshot([MailChimpHelper::XML_MAILCHIMP_STORE => ''])->forStore(1);

        $this->assertNull($snapshot['cfg_store']);
        $this->assertNull($snapshot['cfg_timeout']);
    }

    /**
     * Types are what the value is, not what the config stores. Magento returns
     * config as strings, and `"0"` is a real setting rather than an absent one.
     */
    public function testTypesAreWhatTheValueIs()
    {
        $snapshot = $this->snapshot([
            MailChimpHelper::XML_PATH_ACTIVE       => '1',
            MailChimpHelper::XML_PATH_ECOMMERCE_ACTIVE => '0',
            MailChimpHelper::XML_PATH_TIMEOUT      => '30',
        ])->forStore(1);

        $this->assertTrue($snapshot['cfg_active']);
        $this->assertFalse($snapshot['cfg_ecommerce']);
        $this->assertSame(30, $snapshot['cfg_timeout']);
    }

    /**
     * Sent on every report, whatever the Pixel state, as an integer: the
     * receiving side keeps store views that share a URL and a Mailchimp store
     * apart by it, and skips the row for anything that is not an integer.
     */
    public function testTheStoreViewIdIsAlwaysSentAsAnInteger()
    {
        foreach (['1', '0'] as $pixel) {
            $snapshot = $this->snapshot([MailChimpHelper::XML_PIXEL_ENABLED_FOR_STORE => $pixel])->forStore('3');

            $this->assertSame(3, $snapshot['cfg_store_view_id']);
        }

        $this->assertSame(0, $this->snapshot([])->forStore(0)['cfg_store_view_id'], 'also with no Mailchimp store');
    }
}
