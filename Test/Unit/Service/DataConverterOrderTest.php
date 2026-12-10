<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Test\Unit\Service;

use ExpertSender\Ecdp\Api\ConsentRepositoryInterface;
use ExpertSender\Ecdp\Api\Data\OrderStatusMappingInterface;
use ExpertSender\Ecdp\Api\FieldMappingRepositoryInterface;
use ExpertSender\Ecdp\Api\FieldMappingSearchResultInterface;
use ExpertSender\Ecdp\Api\OrderStatusMappingRepositoryInterface;
use ExpertSender\Ecdp\Exception\PermanentSyncException;
use ExpertSender\Ecdp\Model\Config;
use ExpertSender\Ecdp\Model\Config\PhoneFromAddress;
use ExpertSender\Ecdp\Service\Converter\CategoryResolver;
use ExpertSender\Ecdp\Service\DataConverter;
use ExpertSender\Ecdp\Service\OrderPayloadBuilder;
use Magento\Catalog\Model\Product;
use Magento\Customer\Api\AddressRepositoryInterface;
use Magento\Eav\Api\AttributeRepositoryInterface;
use Magento\Framework\Api\SearchCriteriaBuilderFactory;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address;
use Magento\Sales\Model\Order\Item;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class DataConverterOrderTest extends TestCase
{
    /**
     * @var \ExpertSender\Ecdp\Api\OrderStatusMappingRepositoryInterface|\PHPUnit\Framework\MockObject\MockObject
     */
    private $statusMappings;

    /**
     * @var \ExpertSender\Ecdp\Service\DataConverter
     */
    private $converter;

    /**
     * @var string
     */
    private $phoneOption = PhoneFromAddress::OPTION_BILLING;

    protected function setUp(): void
    {
        $emptyMappings = $this->createMock(FieldMappingSearchResultInterface::class);
        $emptyMappings->method('getItems')->willReturn([]);
        $fieldMappings = $this->createMock(FieldMappingRepositoryInterface::class);
        $fieldMappings->method('getOrderFieldMappings')->willReturn($emptyMappings);
        $fieldMappings->method('getProductFieldMappings')->willReturn($emptyMappings);

        $store = $this->createMock(Store::class);
        $store->method('getId')->willReturn(1);
        $store->method('getBaseUrl')->willReturn('https://shop.test/media/');
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $config = $this->createMock(Config::class);
        $config->method('getWebsiteId')->willReturn(null);
        $config->method('getPhoneFromAddress')->willReturnCallback(function () {
            return $this->phoneOption;
        });
        $config->method('getOrderIdentifier')->willReturn('sku');

        $timezone = $this->createMock(TimezoneInterface::class);
        $timezone->method('getDefaultTimezone')->willReturn('Europe/Warsaw');

        $categoryResolver = $this->createMock(CategoryResolver::class);
        $categoryResolver->method('execute')->willReturn('Shoes');

        $this->statusMappings = $this->createMock(OrderStatusMappingRepositoryInterface::class);

        $this->converter = new DataConverter(
            $timezone,
            $fieldMappings,
            $storeManager,
            $this->createMock(AddressRepositoryInterface::class),
            $this->createMock(ConsentRepositoryInterface::class),
            $this->createMock(LoggerInterface::class),
            $config,
            $this->statusMappings,
            $this->createMock(AttributeRepositoryInterface::class),
            $this->getMockBuilder(SearchCriteriaBuilderFactory::class)->disableOriginalConstructor()->getMock(),
            $categoryResolver
        );
    }

    private function mapStatus(?string $ecdpStatus): void
    {
        if (null === $ecdpStatus) {
            $this->statusMappings->method('getByMagentoStatus')->willReturn(null);
            return;
        }
        $mapping = $this->createMock(OrderStatusMappingInterface::class);
        $mapping->method('getEcdpOrderStatus')->willReturn($ecdpStatus);
        $this->statusMappings->method('getByMagentoStatus')->willReturn($mapping);
    }

    /**
     * @param \Magento\Sales\Model\Order\Item[] $visibleItems
     * @param \Magento\Sales\Model\Order\Item[] $allItems
     * @param float $grandTotal
     * @return \Magento\Sales\Model\Order|\PHPUnit\Framework\MockObject\MockObject
     */
    private function order(
        array $visibleItems,
        array $allItems = [],
        float $grandTotal = 1000.0,
        bool $virtual = false,
        bool $hasShipping = true,
        bool $hasBilling = true,
        ?string $billingPhone = '123'
    ) {
        $address = $this->createMock(Address::class);
        $address->method('getTelephone')->willReturn($billingPhone);
        $shipping = $this->createMock(Address::class);
        $shipping->method('getTelephone')->willReturn('999');
        $order = $this->createMock(Order::class);
        $order->method('getStatus')->willReturn('processing');
        $order->method('getStoreId')->willReturn(1);
        $order->method('getEntityId')->willReturn(42);
        $order->method('getIncrementId')->willReturn('000000042');
        $order->method('getBillingAddress')->willReturn($hasBilling ? $address : null);
        $order->method('getShippingAddress')->willReturn($hasShipping ? $shipping : null);
        $order->method('getIsVirtual')->willReturn($virtual);
        $order->method('getCustomerEmail')->willReturn('c@example.test');
        $order->method('getCustomerId')->willReturn(7);
        $order->method('getCreatedAt')->willReturn('2026-01-02 10:00:00');
        $order->method('getUpdatedAt')->willReturn('2026-03-04 12:00:00');
        $order->method('getGrandTotal')->willReturn($grandTotal);
        $order->method('getBaseCurrencyCode')->willReturn('PLN');
        $order->method('getSubtotalCanceled')->willReturn(55.0);
        $order->method('getAllVisibleItems')->willReturn($visibleItems);
        $order->method('getAllItems')->willReturn($allItems ?: $visibleItems);
        return $order;
    }

    /**
     * @return \Magento\Sales\Model\Order\Item|\PHPUnit\Framework\MockObject\MockObject
     */
    private function item(
        float $qtyOrdered,
        float $qtyRefunded,
        ?float $price = 10.0,
        $product = null,
        string $type = 'simple',
        bool $childrenCalculated = false,
        array $children = []
    ) {
        $item = $this->createMock(Item::class);
        $item->method('getQtyOrdered')->willReturn($qtyOrdered);
        $item->method('getQtyRefunded')->willReturn($qtyRefunded);
        $item->method('getPriceInclTax')->willReturn($price);
        $item->method('getSku')->willReturn('SKU-' . $type);
        $item->method('getProductId')->willReturn(9);
        $item->method('getName')->willReturn('Item name ' . $type);
        $item->method('getProduct')->willReturn($product);
        $item->method('getProductType')->willReturn($type);
        $item->method('isChildrenCalculated')->willReturn($childrenCalculated);
        $item->method('getChildrenItems')->willReturn($children);
        $item->method('getId')->willReturn(100);
        return $item;
    }

    /**
     * @return \Magento\Catalog\Model\Product|\PHPUnit\Framework\MockObject\MockObject
     */
    private function product(string $typeId = 'simple', string $image = '/a/b.jpg')
    {
        $product = $this->createMock(Product::class);
        $product->method('getTypeId')->willReturn($typeId);
        $product->method('getName')->willReturn('Catalog name');
        $product->method('getProductUrl')->willReturn('https://shop.test/p.html');
        $product->method('getImage')->willReturn($image);
        $product->method('getCategoryIds')->willReturn([3]);
        return $product;
    }

    public function testDateIsCreatedAtEvenAfterUpdate(): void
    {
        $this->mapStatus('paid');

        $dto = $this->converter->orderToDto($this->order([$this->item(1, 0, 10.0, $this->product())]));

        $this->assertSame('2026-01-02T10:00:00Z', $dto->getDate());
    }

    public function testPhoneComesFromShippingAddressWhenConfigured(): void
    {
        $this->mapStatus('paid');
        $this->phoneOption = PhoneFromAddress::OPTION_SHIPPING;

        $dto = $this->converter->orderToDto($this->order([$this->item(1, 0, 10.0, $this->product())]));

        $this->assertSame('999', $dto->getCustomer()->getPhone());
    }

    public function testVirtualOrderWithoutShippingAddressUsesBilling(): void
    {
        $this->mapStatus('paid');
        $this->phoneOption = PhoneFromAddress::OPTION_SHIPPING;

        $dto = $this->converter->orderToDto(
            $this->order([$this->item(1, 0, 10.0, $this->product())], [], 1000.0, true, false)
        );

        $this->assertSame('123', $dto->getCustomer()->getPhone());
        $this->assertSame('paid', $dto->getStatus());
    }

    public function testShippingConfiguredButMissingFallsBackToBilling(): void
    {
        $this->mapStatus('paid');
        $this->phoneOption = PhoneFromAddress::OPTION_SHIPPING;

        $dto = $this->converter->orderToDto(
            $this->order([$this->item(1, 0, 10.0, $this->product())], [], 1000.0, false, false)
        );

        $this->assertSame('123', $dto->getCustomer()->getPhone());
    }

    public function testBillingConfiguredButMissingFallsBackToShipping(): void
    {
        $this->mapStatus('paid');

        $dto = $this->converter->orderToDto(
            $this->order([$this->item(1, 0, 10.0, $this->product())], [], 1000.0, false, true, false)
        );

        $this->assertSame('999', $dto->getCustomer()->getPhone());
    }

    /**
     * @return array
     */
    public static function noAddressProvider(): array
    {
        return [
            'billing configured' => [PhoneFromAddress::OPTION_BILLING, false],
            'shipping configured' => [PhoneFromAddress::OPTION_SHIPPING, false],
            'virtual' => [PhoneFromAddress::OPTION_SHIPPING, true]
        ];
    }

    /**
     * @dataProvider noAddressProvider
     * @param string $option
     * @param bool $virtual
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('noAddressProvider')]
    public function testNoAddressGivesNullPhoneWithoutError($option, $virtual): void
    {
        $this->mapStatus('paid');
        $this->phoneOption = $option;

        $dto = $this->converter->orderToDto(
            $this->order([$this->item(1, 0, 10.0, $this->product())], [], 1000.0, $virtual, false, false)
        );

        $this->assertNull($dto->getCustomer()->getPhone());
        $this->assertSame('paid', $dto->getStatus());
    }

    /**
     * @return array
     */
    public static function rawPhoneProvider(): array
    {
        return [
            'empty string' => [''],
            'whitespace only' => ['  '],
            'null' => [null]
        ];
    }

    /**
     * The phone is sent as the address holds it, like 1.0.7 did (no normalisation, no hash change).
     *
     * @dataProvider rawPhoneProvider
     * @param string|null $phone
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('rawPhoneProvider')]
    public function testAddressPhoneIsSentUnchanged($phone): void
    {
        $this->mapStatus('paid');

        $dto = $this->converter->orderToDto(
            $this->order([$this->item(1, 0, 10.0, $this->product())], [], 1000.0, false, true, true, $phone)
        );

        $this->assertSame($phone, $dto->getCustomer()->getPhone());
    }

    /**
     * An empty phone reaches the payload and the hash exactly as in the 1.0.7 payload shape
     * ('customer' => ['email', 'phone', 'crmId'] with the raw address value), so upgrading does not re-send
     * those orders because of the phone.
     */
    public function testEmptyPhoneKeepsLegacyPayloadAndHash(): void
    {
        $this->mapStatus('paid');
        $builder = new OrderPayloadBuilder();

        $dto = $this->converter->orderToDto(
            $this->order([$this->item(1, 0, 10.0, $this->product())], [], 1000.0, false, true, true, '')
        );
        $payload = $builder->build($dto);

        $this->assertSame(['email' => 'c@example.test', 'phone' => '', 'crmId' => '7'], $payload['customer']);

        $legacy = $payload;
        $legacy['customer'] = ['email' => 'c@example.test', 'phone' => '', 'crmId' => '7'];
        $normalised = $payload;
        $normalised['customer']['phone'] = null;

        $this->assertSame($builder->hash($legacy, 1, 't'), $builder->hash($payload, 1, 't'));
        $this->assertNotSame($builder->hash($normalised, 1, 't'), $builder->hash($payload, 1, 't'));
    }

    public function testResolvedStatusIsUsedWithoutSecondLookup(): void
    {
        $this->statusMappings->expects($this->never())->method('getByMagentoStatus');

        $dto = $this->converter->orderToDto($this->order([$this->item(1, 0, 10.0, $this->product())]), 'paid');

        $this->assertSame('paid', $dto->getStatus());
    }

    public function testStatusFromMapping(): void
    {
        $this->mapStatus('paid');

        $dto = $this->converter->orderToDto($this->order([$this->item(1, 0, 10.0, $this->product())]));

        $this->assertSame('paid', $dto->getStatus());
    }

    public function testUnmappedStatusIsPermanent(): void
    {
        $this->mapStatus(null);

        try {
            $this->converter->orderToDto($this->order([]));
            $this->fail('PermanentSyncException expected');
        } catch (PermanentSyncException $ex) {
            $context = $ex->getContext();
            $this->assertSame('missing_status_mapping', $context['reason']);
            $this->assertSame(42, $context['order_id']);
            $this->assertSame('000000042', $context['increment_id']);
            $this->assertSame(1, $context['store_id']);
            $this->assertSame('processing', $context['magento_status']);
        }
    }

    public function testGetEcdpOrderStatusReturnsNullWhenUnmapped(): void
    {
        $this->mapStatus(null);

        $this->assertNull($this->converter->getEcdpOrderStatus($this->order([])));
    }

    public function testPartialRefund(): void
    {
        $this->mapStatus('paid');

        $dto = $this->converter->orderToDto($this->order([$this->item(2, 1, 10.0, $this->product())]));

        $this->assertSame(1, $dto->getProducts()[0]->getReturned());
        $this->assertSame(10.0, $dto->getReturnsValue());
    }

    public function testReturnsValueCappedAtGrandTotal(): void
    {
        $this->mapStatus('completed');

        $dto = $this->converter->orderToDto(
            $this->order([$this->item(2, 2, 100.0, $this->product())], [], 150.0)
        );

        $this->assertSame(150.0, $dto->getReturnsValue());
    }

    public function testReturnsValueRounded(): void
    {
        $this->mapStatus('completed');

        $dto = $this->converter->orderToDto($this->order([
            $this->item(1, 1, 3.333, $this->product()),
            $this->item(1, 1, 3.333, $this->product()),
        ]));

        $this->assertSame(6.67, $dto->getReturnsValue());
    }

    public function testCancelledWithoutRefundHasZeroReturnsValue(): void
    {
        $this->mapStatus('canceled');

        $dto = $this->converter->orderToDto($this->order([$this->item(2, 0, 10.0, $this->product())]));

        $this->assertSame(0, $dto->getProducts()[0]->getReturned());
        $this->assertSame(0.0, $dto->getReturnsValue());
    }

    public function testDeletedProductUsesOrderItemDataOnly(): void
    {
        $this->mapStatus('paid');

        $dto = $this->converter->orderToDto($this->order([$this->item(2, 1, 12.5, null)]));

        $product = $dto->getProducts()[0];
        $this->assertSame('SKU-simple', $product->getId());
        $this->assertSame('Item name simple', $product->getName());
        $this->assertSame(12.5, $product->getPrice());
        $this->assertSame(2, $product->getQuantity());
        $this->assertSame(1, $product->getReturned());
        $this->assertNull($product->getUrl());
        $this->assertNull($product->getImageUrl());
        $this->assertNull($product->getCategory());
        $this->assertNull($product->getProductAttributes());
    }

    public function testConfigurableWithDeletedChild(): void
    {
        $this->mapStatus('paid');
        $parent = $this->item(1, 0, 20.0, $this->product('configurable', '/parent.jpg'), 'configurable');
        $child = $this->createMock(Item::class);
        $child->method('getParentItemId')->willReturn(100);
        $child->method('getProduct')->willReturn(null);

        $dto = $this->converter->orderToDto($this->order([$parent], [$parent, $child]));

        $product = $dto->getProducts()[0];
        $this->assertSame('Catalog name', $product->getName());
        $this->assertSame('https://shop.test/media/catalog/product/parent.jpg', $product->getImageUrl());
        $this->assertSame('Shoes', $product->getCategory());
    }

    public function testReturnedIsClampedToQtyOrdered(): void
    {
        $this->assertSame(2, $this->converter->resolveReturnedQty($this->item(2, 5)));
        $this->assertSame(0, $this->converter->resolveReturnedQty($this->item(2, -1)));
    }

    public function testFixedPriceBundleUsesOwnQtyRefunded(): void
    {
        $item = $this->item(2, 1, 55.0, null, 'bundle', false, [$this->item(2, 2)]);

        $this->assertSame(1, $this->converter->resolveReturnedQty($item));
    }

    /**
     * Dynamic-price bundle parent: qty_refunded is inflated by Magento (A-3), so it is ignored.
     *
     * @dataProvider dynamicBundleProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('dynamicBundleProvider')]
    public function testDynamicBundleReturnedFromChildren(
        float $parentQty,
        float $parentRefunded,
        array $children,
        int $expected
    ): void {
        $childItems = [];
        foreach ($children as $child) {
            $childItems[] = $this->item($child[0], $child[1]);
        }
        $item = $this->item($parentQty, $parentRefunded, 15.0, null, 'bundle', true, $childItems);

        $this->assertSame($expected, $this->converter->resolveReturnedQty($item));
    }

    public static function dynamicBundleProvider(): array
    {
        return [
            // [child qty_ordered, child qty_refunded]
            'nothing refunded' => [2, 0, [[2, 0]], 0],
            'partial component refund' => [2, 2, [[2, 2], [2, 0]], 0],
            'one full set of 2' => [2, 2, [[2, 1]], 1],
            'both sets' => [2, 4, [[2, 2]], 2],
            'uneven child qty per bundle, one set' => [2, 4, [[2, 2], [6, 3]], 1],
            'uneven child qty per bundle, both sets' => [2, 4, [[2, 2], [6, 6]], 2],
            'uneven child qty, component short of a set' => [2, 4, [[2, 2], [6, 2]], 0],
        ];
    }

    public function testDynamicBundleInPayloadUsesFullSets(): void
    {
        $this->mapStatus('completed');
        $bundle = $this->item(2, 4, 15.0, $this->product('bundle'), 'bundle', true, [$this->item(2, 2)]);

        $dto = $this->converter->orderToDto($this->order([$bundle], [], 45.0));

        $this->assertSame(2, $dto->getProducts()[0]->getReturned());
        $this->assertSame(30.0, $dto->getReturnsValue());
    }
}
