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

namespace Ebizmarts\MailChimp\Test\Unit\Model\Pixel;

use Ebizmarts\MailChimp\Model\Pixel\AddToCartPayload;
use Ebizmarts\MailChimp\Model\Product\LeafProductIdResolver;
use Magento\Catalog\Model\Product;
use Magento\Quote\Model\Quote\Item as QuoteItem;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class AddToCartPayloadTest extends TestCase
{
    private function builder($variantId)
    {
        $store = $this->createMock(Store::class);
        $store->method('getCurrentCurrencyCode')->willReturn('USD');
        $store->method('getBaseUrl')->willReturn('https://shop.test/media/');
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $resolver = $this->createMock(LeafProductIdResolver::class);
        $resolver->method('forQuoteItem')->willReturn($variantId);

        return new AddToCartPayload($resolver, $storeManager);
    }

    private function item(array $images = ['image' => '/m/b/bag.jpg'])
    {
        $product = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getProductUrl'])
            ->getMock();
        $product->setData($images);
        $product->method('getProductUrl')->willReturn('https://shop.test/bag.html');

        $item = $this->getMockBuilder(QuoteItem::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getProduct'])
            ->getMock();
        $item->method('getProduct')->willReturn($product);
        $item->setData([
            'product_id' => 40, 'name' => 'Duffle Bag', 'sku' => 'MB01-blue', 'price' => 34.5, 'store_id' => 1,
        ]);

        return $item;
    }

    public function testThePayloadHasTheShapeTheStorefrontSentBefore()
    {
        $payload = $this->builder(41)->build($this->item(), 3.0, 77);

        $this->assertSame([
            'product' => [
                'item' => [
                    'id'         => '41',
                    'productId'  => '40',
                    'title'      => 'Duffle Bag',
                    'price'      => 34.5,
                    'currency'   => 'USD',
                    'sku'        => 'MB01-blue',
                    'imageUrl'   => 'https://shop.test/media/catalog/product/m/b/bag.jpg',
                    'productUrl' => 'https://shop.test/bag.html',
                    'vendor'     => '',
                    'categories' => [],
                ],
                'quantity' => 3,
                'price'    => 103.5,
                'currency' => 'USD',
            ],
            'cartId' => '77',
        ], $payload);
    }

    public function testWithoutTheBaseImageTheThumbnailIsUsed()
    {
        // As loaded with the cart's lines: no `image`, only the cart's attributes.
        $item = $this->item(['thumbnail' => '/m/b/bag-thumb.jpg', 'small_image' => '/m/b/bag-small.jpg']);
        $payload = $this->builder(41)->build($item, 1.0, 77);

        $this->assertSame(
            'https://shop.test/media/catalog/product/m/b/bag-thumb.jpg',
            $payload['product']['item']['imageUrl']
        );
    }

    public function testThenTheSmallImage()
    {
        $item = $this->item(['image' => 'no_selection', 'thumbnail' => '', 'small_image' => '/m/b/bag-small.jpg']);
        $payload = $this->builder(41)->build($item, 1.0, 77);

        $this->assertSame(
            'https://shop.test/media/catalog/product/m/b/bag-small.jpg',
            $payload['product']['item']['imageUrl']
        );
    }

    public function testNoImageAtAllSendsAnEmptyUrl()
    {
        $payload = $this->builder(41)->build($this->item([]), 1.0, 77);

        $this->assertSame('', $payload['product']['item']['imageUrl']);
    }

    public function testADecimalQuantityIsKept()
    {
        $payload = $this->builder(40)->build($this->item(), 1.5, 77);

        $this->assertSame(1.5, $payload['product']['quantity']);
        $this->assertSame(51.75, $payload['product']['price']);
    }
}
