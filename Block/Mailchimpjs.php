<?php
/**
 * MailChimp Magento Component
 *
 * @category Ebizmarts
 * @package MailChimp
 * @author Ebizmarts Team <info@ebizmarts.com>
 * @copyright Ebizmarts (http://ebizmarts.com)
 * @license     http://opensource.org/licenses/osl-3.0.php  Open Software License (OSL 3.0)
 * @date: 5/8/17 12:00 PM
 * @file: Mailchimpjs.php
 */

namespace Ebizmarts\MailChimp\Block;

use Magento\Store\Model\ScopeInterface;

class Mailchimpjs extends \Magento\Framework\View\Element\Template
{
    /**
     * @var \Ebizmarts\MailChimp\Helper\Data
     */
    protected $_helper;

    /**
     * @var \Magento\Store\Model\StoreManagerInterface
     */
    protected $_storeManager;
    protected $_secureHTtmlRender;

    /**
     * Mailchimpjs constructor.
     * @param \Magento\Framework\View\Element\Template\Context $context
     * @param \Ebizmarts\MailChimp\Helper\Data $helper
     * @param array $data
     */
    public function __construct(
        \Magento\Framework\View\Element\Template\Context $context,
        \Ebizmarts\MailChimp\Helper\Data $helper,
        \Magento\Framework\View\Helper\SecureHtmlRenderer $secureHTtmlRender,
        array $data
    ) {
        parent::__construct($context, $data);
        $this->_helper          = $helper;
        $this->_storeManager    = $context->getStoreManager();
        $this->_secureHTtmlRender   = $secureHTtmlRender;
    }

    public function getJsUrl()
    {
        $storeId = $this->_storeManager->getStore()->getId();

        if ($this->pixelLoaderWaitsForConsent($storeId)) {
            return null;
        }

        $url = $this->_scopeConfig->getValue(
            \Ebizmarts\MailChimp\Helper\Data::XML_MAILCHIMP_JS_URL, ScopeInterface::SCOPE_STORES,
            $storeId
        );
        $active = $this->_scopeConfig->getValue(
            \Ebizmarts\MailChimp\Helper\Data::XML_PATH_ACTIVE, ScopeInterface::SCOPE_STORES,
            $storeId
        );

        // if we have URL cached or integration is disabled
        // then avoid initialization of Mailchimp Helper and all linked classes (~30 classes)
        if ($active && !$url) {
            $url = $this->_helper->getJsUrl($storeId);
        }

        return $url;
    }

    /**
     * Where the shopper must accept cookies first, the data the consent loader
     * needs to add the connected site script once they do; null where the tag
     * is printed as it is, or not at all.
     *
     * Only for a store view whose Pixel loader is not on the page, as with the
     * Pixel off: where it is, getJsUrl() is null and the loader adds the
     * script itself. The script also brings Mailchimp's popups and sets
     * Mailchimp's cookies, so it waits whether the Pixel is on or off.
     *
     * Only configuration decides, so the page cache keeps one copy for every
     * shopper; consent is read in the browser.
     *
     * @return array{scriptUrl: string, websiteId: int, restrictionMode: bool}|null
     */
    public function getConsentConfig()
    {
        $url = $this->getJsUrl();
        if (!$url) {
            return null;
        }
        $store = $this->_storeManager->getStore();
        if (!$this->cookieRestrictionMode($store->getId())) {
            return null;
        }

        return [
            'scriptUrl'       => (string)$url,
            'websiteId'       => (int)$store->getWebsiteId(),
            'restrictionMode' => true,
            // false keeps Mailchimp's script from tracking a store view set
            // to No, as isPixelOff() does for the plain tag.
            'autotrack'       => !$this->isPixelOff(),
        ];
    }

    /**
     * @return string
     */
    public function getConsentLoaderUrl()
    {
        return $this->getViewFileUrl('Ebizmarts_MailChimp::js/pixel/consent-loader.js');
    }

    /**
     * Whether this store view's Pixel is set to No.
     *
     * Mailchimp turns the Pixel on per connected site, and the store views that
     * share a Mailchimp store share its site. So where another of them says
     * Yes, or Mailchimp's side is still on, the site script would start the
     * Pixel here too. On such a store view the template loads a flag the script
     * reads first, and nothing is tracked; popups still show.
     *
     * Read from the configuration on every render, so a No saved before this
     * version is honoured without saving it again.
     *
     * @return bool
     */
    public function isPixelOff()
    {
        return !$this->_scopeConfig->getValue(
            \Ebizmarts\MailChimp\Helper\Data::XML_PIXEL_ENABLED_FOR_STORE,
            ScopeInterface::SCOPE_STORES,
            $this->_storeManager->getStore()->getId()
        );
    }

    /**
     * @return string
     */
    public function getNoAutotrackUrl()
    {
        return $this->getViewFileUrl('Ebizmarts_MailChimp::js/pixel/no-autotrack.js');
    }

    /**
     * @param  int|string $storeId
     * @return bool
     */
    private function cookieRestrictionMode($storeId)
    {
        return (bool)$this->_scopeConfig->getValue(
            'web/cookie/cookie_restriction',
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Whether the Pixel loader is on this page and holds the connected site
     * script until the shopper accepts cookies.
     *
     * Then this tag must not be printed: it is the same script, and it would
     * load before the shopper accepts. The loader adds it once they do.
     *
     * The same three reads as Pixel\Script::getPixelConfig(), which prints the
     * loader. If the two ever disagreed, a store view would get neither tag.
     * Read here rather than through the helper, which is a proxy so that a
     * page with the URL saved does not build it.
     *
     * Only configuration decides, so the page cache keeps one copy for every
     * shopper, as with the loader.
     *
     * @param  int|string $storeId
     * @return bool
     */
    private function pixelLoaderWaitsForConsent($storeId)
    {
        $pixelEnabled = (bool)$this->_scopeConfig->getValue(
            \Ebizmarts\MailChimp\Helper\Data::XML_PIXEL_ENABLED_FOR_STORE,
            ScopeInterface::SCOPE_STORES,
            $storeId
        );
        if (!$pixelEnabled) {
            return false;
        }
        $scriptUrl = (string)$this->_scopeConfig->getValue(
            \Ebizmarts\MailChimp\Helper\Data::XML_PIXEL_SCRIPT_URL,
            ScopeInterface::SCOPE_STORES,
            $storeId
        );
        if ($scriptUrl === '') {
            return false;
        }

        return $this->cookieRestrictionMode($storeId);
    }

    public function getRender()
    {
        return $this->_secureHTtmlRender;
    }
}
