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

namespace Ebizmarts\MailChimp\Model\Service\Pixel;

use Ebizmarts\MailChimp\Helper\Data as MailChimpHelper;
use Magento\Config\Model\Config\Reader\Source\Deployed\SettingChecker;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Whether a store view has the Pixel on, and whether it must stay off.
 *
 * The Pixel is turned on for every connected store view except where someone
 * chose No. Telling a No apart from a value nobody chose is the whole job
 * here, and it is read from the rows in `core_config_data`, not from the
 * resolved value: every store view resolves to the `0` in config.xml.
 *
 * A store view stays off when any of these holds:
 *
 *   1. its own row is `0` and its script is saved. Up to 103.4.90 nothing
 *      cleared the script when the Pixel was turned off, so a store view that
 *      had the Pixel and was set to No before then keeps it. A `0` without a
 *      script is not a No: up to 103.4.86 an untouched Save Config could write
 *      it. A No saved since then clears the script, and TurnOff marks the
 *      store view off in ProvisionMarks so the job does not reach this check;
 *   2. a `0` at website scope with the script saved. That is where a No went
 *      in single-store mode before the backend model moved it to the store
 *      view, and where config:set puts a website value;
 *   3. a `0` at default scope. The form never writes there, so someone set it
 *      on purpose;
 *   4. the value is fixed in env.php or config.php, for the store view, its
 *      website or default. Magento will not let the merchant change it, so
 *      the job does not write one either.
 */
class PixelDecision
{
    /**
     * @var MailChimpHelper
     */
    private $helper;

    /**
     * @var ResourceConnection
     */
    private $resource;

    /**
     * @var SettingChecker
     */
    private $settingChecker;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @param MailChimpHelper       $helper
     * @param ResourceConnection    $resource
     * @param SettingChecker        $settingChecker
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        MailChimpHelper $helper,
        ResourceConnection $resource,
        SettingChecker $settingChecker,
        StoreManagerInterface $storeManager
    ) {
        $this->helper         = $helper;
        $this->resource       = $resource;
        $this->settingChecker = $settingChecker;
        $this->storeManager   = $storeManager;
    }

    /**
     * The toggle is on and there is a script to load. A toggle with no script
     * renders nothing, so it does not count as on.
     *
     * @param  int $storeId
     * @return bool
     */
    public function isOn(int $storeId): bool
    {
        return $this->helper->isPixelEnabled($storeId) && $this->helper->getPixelScriptUrl($storeId) !== '';
    }

    /**
     * Why this store view must keep the Pixel off, or null when nothing says so.
     *
     * @param  int $storeId
     * @return string|null  ProvisionResult::TURNED_OFF, ProvisionResult::CONFIG_LOCKED or null
     */
    public function whyItStaysOff(int $storeId): ?string
    {
        $store = $this->storeManager->getStore($storeId);

        $websiteId = (int)$store->getWebsiteId();

        // SettingChecker::isReadOnly() looks at the scope it is given and then
        // at default, never at a store view's website, so the website is
        // asked separately. A value fixed there would otherwise be overridden
        // by the store-view row the job writes.
        if ($this->settingChecker->isReadOnly(
            MailChimpHelper::XML_PIXEL_ENABLED_FOR_STORE,
            ScopeInterface::SCOPE_STORES,
            $store->getCode()
        ) || $this->settingChecker->isReadOnly(
            MailChimpHelper::XML_PIXEL_ENABLED_FOR_STORE,
            ScopeInterface::SCOPE_WEBSITES,
            $this->storeManager->getWebsite($websiteId)->getCode()
        )) {
            return ProvisionResult::CONFIG_LOCKED;
        }

        $rows = $this->rows($storeId, $websiteId);

        $toggle      = $rows[MailChimpHelper::XML_PIXEL_ENABLED_FOR_STORE] ?? [];
        $scriptSaved = (string)($rows[MailChimpHelper::XML_PIXEL_SCRIPT_URL][ScopeInterface::SCOPE_STORES] ?? '') !== '';

        if (($toggle[ScopeInterface::SCOPE_STORES] ?? null) === '0' && $scriptSaved) {
            return ProvisionResult::TURNED_OFF;
        }

        if (($toggle[ScopeInterface::SCOPE_WEBSITES] ?? null) === '0' && $scriptSaved) {
            return ProvisionResult::TURNED_OFF;
        }

        if (($toggle['default'] ?? null) === '0') {
            return ProvisionResult::TURNED_OFF;
        }

        return null;
    }

    /**
     * The toggle and script rows that apply to this store view, by path and scope.
     *
     * @param  int $storeId
     * @param  int $websiteId
     * @return array<string, array<string, string|null>>
     */
    private function rows(int $storeId, int $websiteId): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName('core_config_data'), ['path', 'scope', 'value'])
            ->where('path IN (?)', [
                MailChimpHelper::XML_PIXEL_ENABLED_FOR_STORE,
                MailChimpHelper::XML_PIXEL_SCRIPT_URL,
            ])
            ->where(
                '(scope = ? AND scope_id = 0)'
                . ' OR (scope = ' . $connection->quote(ScopeInterface::SCOPE_WEBSITES) . ' AND scope_id = ' . $websiteId . ')'
                . ' OR (scope = ' . $connection->quote(ScopeInterface::SCOPE_STORES) . ' AND scope_id = ' . $storeId . ')',
                'default'
            );

        $rows = [];
        foreach ($connection->fetchAll($select) as $row) {
            $rows[$row['path']][$row['scope']] = $row['value'] === null ? null : (string)$row['value'];
        }

        return $rows;
    }
}
