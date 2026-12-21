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

namespace Ebizmarts\MailChimp\Model\Pixel;

use Ebizmarts\MailChimp\Model\Product\LeafProductIdResolver;
use Magento\Framework\UrlInterface;
use Magento\Quote\Model\Quote\Item as QuoteItem;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The PRODUCT_ADDED_TO_CART payload for one cart line and the quantity added.
 *
 * Same shape the storefront script used to build from the customer-data cart
 * section, so Mailchimp receives what it received before; only who builds it
 * changes. `id` is the variant (the chosen child of a configurable),
 * `productId` the catalog product, matching what the REST sync publishes.
 */
class AddToCartPayload
{
    /**
     * @var LeafProductIdResolver
     */
    private $leafProductIdResolver;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @param LeafProductIdResolver $leafProductIdResolver
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        LeafProductIdResolver $leafProductIdResolver,
        StoreManagerInterface $storeManager
    ) {
        $this->leafProductIdResolver = $leafProductIdResolver;
        $this->storeManager = $storeManager;
    }

    /**
     * @param  QuoteItem $item
     * @param  float     $addedQuantity
     * @param  int       $quoteId
     * @return array
     */
    public function build(QuoteItem $item, $addedQuantity, $quoteId)
    {
        $store = $this->storeManager->getStore($item->getStoreId());
        $currency = (string)$store->getCurrentCurrencyCode();
        $price = (float)$item->getPrice();
        $quantity = $this->quantity($addedQuantity);

        $imageUrl = '';
        $productUrl = '';
        $product = $item->getProduct();
        if ($product) {
            $image = $this->imagePath($product);
            if ($image !== '') {
                $imageUrl = $store->getBaseUrl(UrlInterface::URL_TYPE_MEDIA) . 'catalog/product' . $image;
            }
            $productUrl = (string)$product->getProductUrl();
        }

        return [
            'product' => [
                'item' => [
                    'id'         => (string)$this->leafProductIdResolver->forQuoteItem($item),
                    'productId'  => (string)$item->getProductId(),
                    'title'      => (string)$item->getName(),
                    'price'      => $price,
                    'currency'   => $currency,
                    'sku'        => (string)$item->getSku(),
                    'imageUrl'   => $imageUrl,
                    'productUrl' => $productUrl,
                    'vendor'     => '',
                    'categories' => [],
                ],
                'quantity' => $quantity,
                'price'    => $price * $quantity,
                'currency' => $currency,
            ],
            'cartId' => (string)$quoteId,
        ];
    }

    /**
     * The base image, or the thumbnail or small image when the product was
     * loaded without it. Products loaded with the cart's lines (a quantity
     * change on the cart page) carry only the attributes the cart needs,
     * which include `thumbnail` and `small_image` but not `image`.
     *
     * @param  \Magento\Catalog\Model\Product $product
     * @return string
     */
    private function imagePath($product)
    {
        foreach (['image', 'thumbnail', 'small_image'] as $attribute) {
            $value = $product->getData($attribute);
            if (is_string($value) && $value !== '' && $value !== 'no_selection') {
                return $value;
            }
        }

        return '';
    }

    /**
     * Whole quantities as integers, which is what nearly every line has;
     * a decimal quantity is kept as it is rather than rounded.
     *
     * @param  float $quantity
     * @return int|float
     */
    private function quantity($quantity)
    {
        $quantity = (float)$quantity;

        return floor($quantity) === $quantity ? (int)$quantity : $quantity;
    }
}
