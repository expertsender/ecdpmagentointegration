<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Test\Unit\Service;

use ExpertSender\Ecdp\Model\Api\Dto\Customer;
use ExpertSender\Ecdp\Model\Api\Dto\Order;
use ExpertSender\Ecdp\Model\Api\Dto\Product;
use ExpertSender\Ecdp\Service\OrderPayloadBuilder;
use PHPUnit\Framework\TestCase;

#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class OrderPayloadBuilderTest extends TestCase
{
    private const TARGET = 'abc|https://api.ecdp.app/';

    /**
     * @var \ExpertSender\Ecdp\Service\OrderPayloadBuilder
     */
    private $builder;

    protected function setUp(): void
    {
        $this->builder = new OrderPayloadBuilder();
    }

    private function order(bool $withOptional = true, ?int $websiteId = null): Order
    {
        $customer = (new Customer())->setEmail('c@example.test')->setPhone('123')->setCrmId(7);
        $product = (new Product())->setId('SKU1')->setName('Shoe')->setPrice(19.9)->setQuantity(2)->setReturned(1);
        if ($withOptional) {
            $product->setUrl('https://shop.test/p')->setImageUrl('https://shop.test/i.jpg')->setCategory('Shoes')
                ->setProductAttributes([['name' => 'b', 'value' => '2'], ['name' => 'a', 'value' => '1']]);
        }

        return (new Order())->setId('000000042')->setDate('2026-01-02T10:00:00Z')->setTotalValue(49.8)
            ->setCustomer($customer)->setProducts([$product])->setTimeZone('Europe/Warsaw')->setCurrency('PLN')
            ->setReturnsValue(19.9)->setOrderAttributes([['name' => 'x', 'value' => 'y']])->setStatus('paid')
            ->setWebsiteId($websiteId)->setMagentoStoreId(1);
    }

    public function testBuildContainsAllKeysAndStatus(): void
    {
        $data = $this->builder->build($this->order());

        $keys = array_keys($data);
        sort($keys);
        $this->assertSame(
            ['currency', 'customer', 'date', 'id', 'orderAttributes', 'products', 'returnsValue', 'status',
                'timeZone', 'totalValue'],
            $keys
        );
        $this->assertSame('paid', $data['status']);
        $this->assertArrayNotHasKey('mode', $data);
        $this->assertSame(
            ['id', 'name', 'price', 'quantity', 'returned', 'url', 'imageUrl', 'category', 'productAttributes'],
            array_keys($data['products'][0])
        );
    }

    public function testWebsiteIdOnlyWhenSet(): void
    {
        $this->assertSame(5, $this->builder->build($this->order(true, 5))['websiteId']);
    }

    public function testOptionalProductKeysOmittedWhenNull(): void
    {
        $data = $this->builder->build($this->order(false));

        $this->assertSame(['id', 'name', 'price', 'quantity', 'returned'], array_keys($data['products'][0]));
    }

    public function testHashStableUnderKeyAndAttributeReorder(): void
    {
        $data = $this->builder->build($this->order());
        $reordered = array_reverse($data, true);
        $reordered['products'][0] = array_reverse($reordered['products'][0], true);
        $reordered['products'][0]['productAttributes'] = array_reverse($reordered['products'][0]['productAttributes']);

        $this->assertSame(
            $this->builder->hash($data, 1, self::TARGET),
            $this->builder->hash($reordered, 1, self::TARGET)
        );
    }

    public function testHashStableUnderFloatRepresentation(): void
    {
        $data = $this->builder->build($this->order());
        $a = $data;
        $b = $data;
        $a['products'][0]['price'] = 19.9;
        $b['products'][0]['price'] = 19.90;
        $a['totalValue'] = 0.1 + 0.2;
        $b['totalValue'] = 0.3;

        $this->assertSame($this->builder->hash($a, 1, self::TARGET), $this->builder->hash($b, 1, self::TARGET));
    }

    public function testHashChangesOnStatusQtyStoreAndTarget(): void
    {
        $data = $this->builder->build($this->order());
        $base = $this->builder->hash($data, 1, self::TARGET);

        $status = $data;
        $status['status'] = 'completed';
        $qty = $data;
        $qty['products'][0]['returned'] = 2;

        $this->assertNotSame($base, $this->builder->hash($status, 1, self::TARGET));
        $this->assertNotSame($base, $this->builder->hash($qty, 1, self::TARGET));
        $this->assertNotSame($base, $this->builder->hash($data, 2, self::TARGET));
        $this->assertNotSame($base, $this->builder->hash($data, 1, 'other|https://api.ecdp.app/'));
        $this->assertSame(1, preg_match('/^[0-9a-f]{64}$/', $base));
    }
}
