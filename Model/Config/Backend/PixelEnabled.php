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

namespace Ebizmarts\MailChimp\Model\Config\Backend;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Ebizmarts\MailChimp\Model\Service\Pixel\TurnedOffQueue;
use Magento\Framework\App\Config\Value;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Keeps an untouched "No" from looking like a decision.
 *
 * The Pixel toggle is store-view only (`showInDefault="0" showInWebsite="0"`),
 * and Magento renders the inherit checkbox only for fields that are visible at
 * a wider scope -- `Block/System/Config/Form.php:378-379` passes the field's own
 * `showInDefault()` / `showInWebsite()` into the predicates that decide it. With
 * no checkbox there is no `inherit` to post, so every Save Config at store-view
 * scope writes a row for this field, including on the save that connects the
 * store view in the first place.
 *
 * That matters because the Pixel is turned on when a store view connects, and
 * the one thing that must not be overridden is a merchant who said No. If an
 * untouched save writes `0`, there is no way to tell that No from "nobody has
 * been asked yet" -- and the merchants most likely to write it are the ones
 * connecting at store-view scope, which is the normal multi-store setup.
 *
 * So the save is suppressed when both of these hold:
 *
 *   - no row exists for this field at this scope. Magento sets `config_id` from
 *     the existing row and unsets it when there is none
 *     (`Magento\Config\Model\Config::_processGroup()`, :461-471), so this is
 *     known here without a query of our own;
 *   - the posted value is what the scope already resolves to, which is what
 *     `isValueChanged()` compares against.
 *
 * Afterwards a `0` row means someone changed the field, which is the property
 * the connection hook relies on. Suppressing in `beforeSave()` works because
 * `AbstractDb::save()` calls `beforeSave()` and then checks `isSaveAllowed()`
 * (:390-391).
 *
 * Single-store mode needs one more step. There Magento saves a field that is
 * not shown at default scope at WEBSITE scope
 * (`Magento\Config\Model\Config::_checkSingleStoreMode()`), while the Pixel's
 * on state is written and read at store-view scope (PixelStateWriter,
 * `Helper\Data::isPixelEnabled()`). A No saved at website scope loses to the
 * store-view `1`, so it turned nothing off. The save is moved back to the one
 * store view, where the choice and the state then live together.
 */
class PixelEnabled extends Value
{
    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var TurnedOffQueue|null
     */
    private $turnedOffQueue;

    /**
     * @param Context               $context
     * @param Registry              $registry
     * @param ScopeConfigInterface  $config
     * @param TypeListInterface     $cacheTypeList
     * @param StoreManagerInterface $storeManager
     * @param AbstractResource|null $resource
     * @param AbstractDb|null       $resourceCollection
     * @param array                 $data
     * @param TurnedOffQueue|null   $turnedOffQueue
     */
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        StoreManagerInterface $storeManager,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = [],
        ?TurnedOffQueue $turnedOffQueue = null
    ) {
        $this->storeManager   = $storeManager;
        $this->turnedOffQueue = $turnedOffQueue;
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    /**
     * @return $this
     */
    public function beforeSave()
    {
        parent::beforeSave();

        $this->saveAtTheStoreViewInSingleStoreMode();

        if (!$this->getConfigId() && !$this->isValueChanged()) {
            $this->_dataSaveAllowed = false;
        }

        return $this;
    }

    /**
     * A change from the form turns the Pixel on or off, and pages cached
     * before it keep the old state, so the page cache is marked as outdated.
     *
     * A change to No is also queued, so that Mailchimp is told once the save
     * is committed (Observer\ConfigObserver, through TurnOff).
     *
     * @return $this
     */
    public function afterSave()
    {
        if ($this->isValueChanged()) {
            $this->cacheTypeList->invalidate('full_page');

            if (!$this->getValue() && $this->getScope() === ScopeInterface::SCOPE_STORES) {
                $this->turnedOffQueue()->add((int)$this->getScopeId());
            }
        }

        return parent::afterSave();
    }

    /**
     * @return TurnedOffQueue
     */
    private function turnedOffQueue(): TurnedOffQueue
    {
        if ($this->turnedOffQueue === null) {
            $this->turnedOffQueue = ObjectManager::getInstance()->get(TurnedOffQueue::class);
        }

        return $this->turnedOffQueue;
    }

    /**
     * In single-store mode, move a website-scope save to the one store view.
     *
     * The row id Magento attached was looked up for the scope of the page
     * (default, in this mode), so it belongs to some other row -- a `0` set at
     * default scope with config:set, for instance -- and saving under it would
     * rewrite that row. It is dropped; the resource model then finds the
     * store-view row itself (`Config\Data::_checkUnique()`), and the check
     * below compares against the store-view value.
     *
     * @return void
     */
    private function saveAtTheStoreViewInSingleStoreMode(): void
    {
        if ($this->getScope() !== ScopeInterface::SCOPE_WEBSITES || !$this->storeManager->isSingleStoreMode()) {
            return;
        }

        $store = $this->storeManager->getDefaultStoreView();
        if (!$store) {
            return;
        }

        $this->setScope(ScopeInterface::SCOPE_STORES);
        $this->setScopeId((int)$store->getId());
        $this->setScopeCode($store->getCode());
        $this->unsConfigId();
    }
}
