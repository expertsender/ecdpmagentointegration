<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Test\Unit\Service;

use ExpertSender\Ecdp\Api\ConsentRepositoryInterface;
use ExpertSender\Ecdp\Model\ResourceModel\Task as TaskResource;
use ExpertSender\Ecdp\Service\TaskService;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class TaskServiceTest extends TestCase
{
    /**
     * @var \ExpertSender\Ecdp\Model\ResourceModel\Task|\PHPUnit\Framework\MockObject\MockObject
     */
    private $resource;

    /**
     * @var \ExpertSender\Ecdp\Service\TaskService
     */
    private $service;

    protected function setUp(): void
    {
        $this->resource = $this->createMock(TaskResource::class);
        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturn(4);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $this->service = new TaskService(
            $this->createMock(ConsentRepositoryInterface::class),
            $this->createMock(LoggerInterface::class),
            $storeManager,
            $this->resource
        );
    }

    public function testOrderSyncCallsUpsert(): void
    {
        $this->resource->expects($this->once())->method('upsert')->with('order_sync', 10, 2, false);

        $this->assertTrue($this->service->createOrderSyncTask(10, 2));
    }

    public function testForcedOrderSync(): void
    {
        $this->resource->expects($this->once())->method('upsert')->with('order_sync', 10, 2, true);

        $this->service->createOrderSyncTask(10, 2, true);
    }

    /**
     * @dataProvider deprecatedWrapperProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('deprecatedWrapperProvider')]
    public function testDeprecatedWrappersProduceOrderSync(string $method): void
    {
        $this->resource->expects($this->once())->method('upsert')->with('order_sync', 10, 2, false);
        $this->resource->expects($this->never())->method('upsertMerged');

        $this->assertTrue($this->service->$method(10, 2));
    }

    public static function deprecatedWrapperProvider(): array
    {
        return [['createOrderAddTask'], ['createOrderUpdateTask'], ['createOrderStatusUpdateTask']];
    }

    public function testDeprecatedWrapperResolvesCurrentStore(): void
    {
        $this->resource->expects($this->once())->method('upsert')->with('order_sync', 10, 4, false);

        $this->service->createOrderAddTask(10);
    }

    public function testGuestUsesPlainInsertWithCurrentStore(): void
    {
        $this->resource->expects($this->once())->method('insert')
            ->with('guest_customer_update', ['email' => 'g@example.test'], 4);
        $this->resource->expects($this->never())->method('upsert');

        $this->assertTrue($this->service->createGuestCustomerUpdateTask(['email' => 'g@example.test']));
    }

    public function testNullObjectAndNullDataReturnsFalseWithoutCalls(): void
    {
        $this->resource->expects($this->never())->method($this->anything());

        $this->assertFalse($this->service->createTask('customer_update', null, null));
    }

    /**
     * @dataProvider customerTaskProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('customerTaskProvider')]
    public function testCustomerTaskCallsUpsertMergedWithCustomData(string $method, string $task, ?array $data): void
    {
        $this->resource->expects($this->once())->method('upsertMerged')->with($task, 55, 2, $data);
        $this->resource->expects($this->never())->method('insert');

        $this->assertTrue($this->service->$method(55, $data, 2));
    }

    public static function customerTaskProvider(): array
    {
        $consents = ['consentsData' => ['consents' => [1 => 'True'], 'messageId' => null]];

        return [
            'add with data' => ['createCustomerAddTask', 'customer_add', $consents],
            'update with data' => ['createCustomerUpdateTask', 'customer_update', $consents],
            'update without data' => ['createCustomerUpdateTask', 'customer_update', null],
        ];
    }

    public function testCustomerTaskDefaultsToCurrentStore(): void
    {
        $this->resource->expects($this->once())->method('upsertMerged')->with('customer_update', 55, 4, null);

        $this->service->createCustomerUpdateTask(55);
    }
}
