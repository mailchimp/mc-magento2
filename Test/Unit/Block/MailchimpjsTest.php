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

namespace Ebizmarts\MailChimp\Test\Unit\Block;

use Ebizmarts\MailChimp\Block\Mailchimpjs;
use Ebizmarts\MailChimp\Helper\Data as MailChimpHelper;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Helper\SecureHtmlRenderer;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * The connected site script tag is left out only where the Pixel loader holds
 * the same script until the shopper accepts cookies: Pixel on, its script URL
 * saved, and cookie restriction mode on. Anywhere else it is printed as before.
 *
 * With cookie restriction mode on and no Pixel loader on the page, the script
 * waits for consent too: the block hands it to the consent loader instead.
 */
class MailchimpjsTest extends TestCase
{
    private const JS_URL = 'https://chimpstatic.com/mcjs-connected/js/users/abc/def.js';

    /** @var MailChimpHelper|\PHPUnit\Framework\MockObject\MockObject */
    private $helper;

    private function makeBlock(bool $pixelEnabled, string $pixelScriptUrl, bool $cookieRestriction): Mailchimpjs
    {
        $store = $this->createMock(Store::class);
        $store->method('getId')->willReturn(1);
        $store->method('getWebsiteId')->willReturn(4);

        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnMap([
            [MailChimpHelper::XML_PIXEL_ENABLED_FOR_STORE, ScopeInterface::SCOPE_STORES, 1, $pixelEnabled ? '1' : '0'],
            [MailChimpHelper::XML_PIXEL_SCRIPT_URL, ScopeInterface::SCOPE_STORES, 1, $pixelScriptUrl],
            ['web/cookie/cookie_restriction', ScopeInterface::SCOPE_STORE, 1, $cookieRestriction ? '1' : '0'],
            [MailChimpHelper::XML_MAILCHIMP_JS_URL, ScopeInterface::SCOPE_STORES, 1, self::JS_URL],
            [MailChimpHelper::XML_PATH_ACTIVE, ScopeInterface::SCOPE_STORES, 1, '1'],
        ]);

        $context = $this->getMockBuilder(Template\Context::class)
            ->disableOriginalConstructor()
            ->getMock();
        $context->method('getStoreManager')->willReturn($storeManager);
        $context->method('getScopeConfig')->willReturn($scopeConfig);

        $this->helper = $this->createMock(MailChimpHelper::class);

        return new Mailchimpjs($context, $this->helper, $this->createMock(SecureHtmlRenderer::class), []);
    }

    public function testNoTagWhenTheLoaderWaitsForConsent(): void
    {
        $block = $this->makeBlock(true, self::JS_URL, true);

        $this->helper->expects($this->never())->method('getJsUrl');

        $this->assertNull($block->getJsUrl());
    }

    public function testTagWhenCookieRestrictionIsOff(): void
    {
        $this->assertSame(self::JS_URL, $this->makeBlock(true, self::JS_URL, false)->getJsUrl());
    }

    public function testTagWhenThePixelIsOff(): void
    {
        $this->assertSame(self::JS_URL, $this->makeBlock(false, self::JS_URL, true)->getJsUrl());
    }

    public function testTagWhenThePixelScriptUrlIsNotSaved(): void
    {
        $this->assertSame(self::JS_URL, $this->makeBlock(true, '', true)->getJsUrl());
    }

    // ── Waiting for consent without the Pixel loader ─────────────────────────

    public function testTheScriptWaitsForConsentWhenThePixelIsOff(): void
    {
        $this->assertSame(
            ['scriptUrl' => self::JS_URL, 'websiteId' => 4, 'restrictionMode' => true, 'autotrack' => false],
            $this->makeBlock(false, self::JS_URL, true)->getConsentConfig()
        );
    }

    public function testTheScriptWaitsForConsentWhenThePixelScriptUrlIsNotSaved(): void
    {
        $this->assertSame(
            ['scriptUrl' => self::JS_URL, 'websiteId' => 4, 'restrictionMode' => true, 'autotrack' => true],
            $this->makeBlock(true, '', true)->getConsentConfig()
        );
    }

    public function testNothingWaitsForConsentWhenCookieRestrictionIsOff(): void
    {
        $this->assertNull($this->makeBlock(false, self::JS_URL, false)->getConsentConfig());
    }

    /**
     * A store view set to No loads the flag that keeps Mailchimp's script from
     * tracking it, whatever Mailchimp's side says.
     */
    public function testAStoreViewSetToNoIsPixelOff(): void
    {
        $this->assertTrue($this->makeBlock(false, self::JS_URL, false)->isPixelOff());
        $this->assertFalse($this->makeBlock(true, self::JS_URL, false)->isPixelOff());
    }

    /**
     * The Pixel loader already holds the script there; a second island would
     * load it twice.
     */
    public function testNothingWaitsHereWhenThePixelLoaderHoldsTheScript(): void
    {
        $this->assertNull($this->makeBlock(true, self::JS_URL, true)->getConsentConfig());
    }
}
