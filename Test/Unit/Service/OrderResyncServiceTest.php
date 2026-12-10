<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Test\Unit\Service;

use ExpertSender\Ecdp\Api\Data\OrderStatusMappingInterface;
use ExpertSender\Ecdp\Api\Data\TaskInterface;
use ExpertSender\Ecdp\Api\OrderStatusMappingRepositoryInterface;
use ExpertSender\Ecdp\Api\OrderStatusMappingSearchResultInterface;
use ExpertSender\Ecdp\Model\ResourceModel\Task as TaskResource;
use ExpertSender\Ecdp\Service\OrderResyncService;
use ExpertSender\Ecdp\Service\Resync\ResyncOptionsParser;
use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SearchCriteriaBuilderFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use PHPUnit\Framework\TestCase;

/**
 * The fake sales connection answers from an in-memory order list, applying the recorded where() clauses.
 */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class OrderResyncServiceTest extends TestCase
{
    /**
     * @var array[] entity_id, store_id, status, created_at (UTC)
     */
    private $orders = [];

    /**
     * @var array[] store id => mapped statuses
     */
    private $mappings = [];

    /**
     * @var array[] recorded upsertMany() arguments
     */
    private $upserts = [];

    /**
     * @var string[] UTC ranges per select, for assertions
     */
    private $ranges = [];

    /**
     * @var array[] spl_object_hash(select) => ['clauses' => [], 'limit' => int|null]
     */
    private $selects = [];

    /**
     * @var int[] spl_object_hash(criteria) => store filter
     */
    private $criteriaStores = [];

    /**
     * @var StoreRepositoryInterface|\PHPUnit\Framework\MockObject\MockObject
     */
    private $storeRepository;

    /**
     * @var OrderResyncService
     */
    private $service;

    protected function setUp(): void
    {
        $this->orders = [];
        $this->mappings = [];
        $this->upserts = [];
        $this->ranges = [];
        $this->selects = [];
        $this->criteriaStores = [];

        $stores = [
            0 => $this->store(0, 'admin'),
            1 => $this->store(1, 'default'),
            2 => $this->store(2, 'en')
        ];
        $this->storeRepository = $this->createMock(StoreRepositoryInterface::class);
        $this->storeRepository->method('getList')->willReturn(array_values($stores));
        $this->storeRepository->method('getById')->willReturnCallback(function ($id) use ($stores) {
            if (!isset($stores[$id])) {
                throw new NoSuchEntityException(__('nope'));
            }
            return $stores[$id];
        });
        $this->storeRepository->method('get')->willReturnCallback(function ($code) use ($stores) {
            foreach ($stores as $store) {
                if ($store->getCode() === $code) {
                    return $store;
                }
            }
            throw new NoSuchEntityException(__('nope'));
        });

        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(function ($path, $scope, $scopeId) {
            if (OrderResyncService::TIMEZONE_PATH !== $path) {
                return null;
            }
            // Store 1 is Warsaw, store 2 and the default scope are UTC.
            return 1 === $scopeId ? 'Europe/Warsaw' : 'UTC';
        });

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(function () {
            return $this->select();
        });
        $connection->method('fetchCol')->willReturnCallback(function ($select) {
            return array_column($this->filter($select), 'entity_id');
        });
        $connection->method('fetchOne')->willReturnCallback(function ($select) {
            return (string) count($this->filter($select));
        });
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->with('sales')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $mappingRepository = $this->createMock(OrderStatusMappingRepositoryInterface::class);
        $mappingRepository->method('getList')->willReturnCallback(function ($criteria) {
            $storeId = $this->criteriaStores[spl_object_hash($criteria)];
            $items = [];
            foreach (isset($this->mappings[$storeId]) ? $this->mappings[$storeId] : [] as $statuses) {
                $mapping = $this->createMock(OrderStatusMappingInterface::class);
                $mapping->method('getMagentoOrderStatuses')->willReturn($statuses);
                $items[] = $mapping;
            }
            $result = $this->createMock(OrderStatusMappingSearchResultInterface::class);
            $result->method('getItems')->willReturn($items);
            return $result;
        });

        $builderFactory = $this->createMock(SearchCriteriaBuilderFactory::class);
        $builderFactory->method('create')->willReturnCallback(function () {
            $criteria = $this->createMock(SearchCriteria::class);
            $builder = $this->createMock(SearchCriteriaBuilder::class);
            $builder->method('addFilter')->willReturnCallback(
                function ($field, $value) use ($builder, $criteria) {
                    if (OrderStatusMappingInterface::STORE === $field) {
                        $this->criteriaStores[spl_object_hash($criteria)] = $value;
                    }
                    return $builder;
                }
            );
            $builder->method('create')->willReturn($criteria);
            return $builder;
        });

        $taskResource = $this->createMock(TaskResource::class);
        $taskResource->method('upsertMany')->willReturnCallback(function ($task, $rows, $force) {
            $this->upserts[] = [$task, $rows, $force];
            return count($rows);
        });

        $this->service = new OrderResyncService(
            $this->storeRepository,
            $scopeConfig,
            $resource,
            $mappingRepository,
            $builderFactory,
            new ResyncOptionsParser(),
            $taskResource
        );
    }

    /**
     * @param int $id
     * @param string $code
     * @return StoreInterface
     */
    private function store($id, $code)
    {
        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturn($id);
        $store->method('getCode')->willReturn($code);

        return $store;
    }

    /**
     * A Select mock that records its where() clauses.
     *
     * @return Select
     */
    private function select()
    {
        $select = $this->getMockBuilder(Select::class)->disableOriginalConstructor()->getMock();
        $key = spl_object_hash($select);
        $this->selects[$key] = ['clauses' => [], 'limit' => null];
        $select->method('from')->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $select->method('limit')->willReturnCallback(function ($count) use ($select, $key) {
            $this->selects[$key]['limit'] = $count;
            return $select;
        });
        $select->method('where')->willReturnCallback(function ($cond, $value = null) use ($select, $key) {
            $this->selects[$key]['clauses'][] = [$cond, $value];
            return $select;
        });

        return $select;
    }

    /**
     * Applies the recorded clauses to the in-memory orders.
     *
     * @param Select $select
     * @return array[]
     */
    private function filter($select)
    {
        $range = [];
        $rows = $this->orders;
        $state = $this->selects[spl_object_hash($select)];

        foreach ($state['clauses'] as $clause) {
            list($cond, $value) = $clause;
            $rows = array_values(array_filter($rows, function ($row) use ($cond, $value, &$range) {
                switch ($cond) {
                    case 'created_at >= ?':
                        $range['from'] = $value;
                        return $row['created_at'] >= $value;
                    case 'created_at <= ?':
                        $range['to'] = $value;
                        return $row['created_at'] <= $value;
                    case 'store_id = ?':
                        return $row['store_id'] === $value;
                    case 'store_id IS NULL':
                        return null === $row['store_id'];
                    case 'status IN (?)':
                        return in_array($row['status'], $value, true);
                    case '(status NOT IN (?) OR status IS NULL)':
                        return null === $row['status'] || !in_array($row['status'], $value, true);
                    case 'entity_id > ?':
                        return $row['entity_id'] > $value;
                }
                throw new \LogicException('Unexpected clause ' . $cond);
            }));
        }

        $this->ranges[] = $range;
        if (null !== $state['limit']) {
            usort($rows, function ($a, $b) {
                return $a['entity_id'] - $b['entity_id'];
            });
            $rows = array_slice($rows, 0, $state['limit']);
        }

        return $rows;
    }

    /**
     * @param int $id
     * @param int|null $storeId
     * @param string|null $status
     * @param string $createdAt UTC
     * @return void
     */
    private function order($id, $storeId, $status, $createdAt)
    {
        $this->orders[] = [
            'entity_id' => $id,
            'store_id' => $storeId,
            'status' => $status,
            'created_at' => $createdAt
        ];
    }

    private function seed()
    {
        $this->mappings = [1 => [['processing', 'complete'], ['canceled']], 2 => [['complete']]];
        // Store 1 (Warsaw, UTC+1 in January): local 2026-01-01 00:00 = 2025-12-31 23:00 UTC.
        $this->order(10, 1, 'processing', '2025-12-31 23:00:00');
        $this->order(11, 1, 'pending', '2026-01-10 10:00:00');
        $this->order(12, 1, 'canceled', '2026-01-31 22:59:59');
        $this->order(13, 1, 'complete', '2026-01-31 23:00:00'); // local Feb 1st, outside
        $this->order(14, 1, 'complete', '2025-12-31 22:59:59'); // local Dec 31st, outside
        $this->order(20, 2, 'complete', '2026-01-15 00:00:00');
        $this->order(21, 2, 'processing', '2026-01-15 00:00:00');
        $this->order(22, 2, null, '2026-01-15 00:00:00');
        $this->order(30, null, 'complete', '2026-01-20 00:00:00');
        $this->order(31, null, 'complete', '2026-02-20 00:00:00');
    }

    public function testRealRunQueuesMappedOrdersPerStore()
    {
        $this->seed();

        $result = $this->service->run('2026-01-01 00:00:00', '2026-01-31 23:59:59', null, false, false);

        $this->assertSame(
            [
                [TaskInterface::TASK_ORDER_SYNC, [10 => 1, 12 => 1], false],
                [TaskInterface::TASK_ORDER_SYNC, [20 => 2], false]
            ],
            $this->upserts
        );
        $this->assertSame(
            [
                1 => ['code' => 'default', 'timezone' => 'Europe/Warsaw', 'queued' => 2, 'skipped_unmapped' => 1],
                2 => ['code' => 'en', 'timezone' => 'UTC', 'queued' => 1, 'skipped_unmapped' => 2]
            ],
            $result->getStores()
        );
        $this->assertSame(1, $result->getSkippedDeletedStore());
        $this->assertSame(3, $result->getTotalQueued());
        $this->assertSame(4, $result->getTotalSkipped());
        $this->assertFalse($result->isDryRun());
    }

    public function testDryRunCountsTheSameAndQueuesNothing()
    {
        $this->seed();

        $dry = $this->service->run('2026-01-01 00:00:00', '2026-01-31 23:59:59', null, true, false);

        $this->assertSame([], $this->upserts);
        $this->assertTrue($dry->isDryRun());

        $real = $this->service->run('2026-01-01 00:00:00', '2026-01-31 23:59:59', null, false, false);

        $this->assertSame($real->getStores(), $dry->getStores());
        $this->assertSame($real->getSkippedDeletedStore(), $dry->getSkippedDeletedStore());
    }

    public function testStoreOptionLimitsToOneStoreWithoutDeletedCount()
    {
        $this->seed();

        $result = $this->service->run('2026-01-01 00:00:00', '2026-01-31 23:59:59', 'en', false, true);

        $this->assertSame([[TaskInterface::TASK_ORDER_SYNC, [20 => 2], true]], $this->upserts);
        $this->assertSame([2], array_keys($result->getStores()));
        $this->assertNull($result->getSkippedDeletedStore());
    }

    public function testStoreById()
    {
        $this->seed();

        $result = $this->service->run('2026-01-01 00:00:00', '2026-01-31 23:59:59', '1', true, false);

        $this->assertSame([1], array_keys($result->getStores()));
    }

    public function testForceDoesNotBypassMappingFilter()
    {
        $this->seed();

        $this->service->run('2026-01-01 00:00:00', '2026-01-31 23:59:59', '2', false, true);

        $this->assertSame([[TaskInterface::TASK_ORDER_SYNC, [20 => 2], true]], $this->upserts);
    }

    public function testStoreWithoutMappingsQueuesNothingAndCountsAllAsUnmapped()
    {
        $this->seed();
        $this->mappings = [1 => [['processing', 'complete', 'canceled']]];

        $result = $this->service->run('2026-01-01 00:00:00', '2026-01-31 23:59:59', 'en', false, false);

        $this->assertSame([], $this->upserts);
        $stores = $result->getStores();
        $this->assertSame(0, $stores[2]['queued']);
        $this->assertSame(3, $stores[2]['skipped_unmapped']);
    }

    /**
     * @dataProvider unknownStoreProvider
     * @param string $store
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unknownStoreProvider')]
    public function testUnknownOrAdminStoreThrows($store)
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service->run('2026-01-01 00:00:00', '2026-01-31 23:59:59', $store, true, false);
    }

    /**
     * @return array
     */
    public static function unknownStoreProvider(): array
    {
        return [
            'unknown code' => ['nope'],
            'unknown id' => ['99'],
            'admin id' => ['0'],
            'admin code' => ['admin']
        ];
    }

    public function testKeysetPagingCoversAllPages()
    {
        $this->mappings = [2 => [['complete']]];
        $expected = [];
        for ($id = 1; $id <= OrderResyncService::PAGE_SIZE * 2 + 5; $id++) {
            $this->order($id, 2, 'complete', '2026-01-15 00:00:00');
            $expected[$id] = 2;
        }

        $result = $this->service->run('2026-01-01 00:00:00', '2026-01-31 23:59:59', 'en', false, false);

        $this->assertCount(3, $this->upserts);
        $queued = [];
        foreach ($this->upserts as $upsert) {
            $queued += $upsert[1];
        }
        $this->assertSame($expected, $queued);
        $stores = $result->getStores();
        $this->assertSame(OrderResyncService::PAGE_SIZE * 2 + 5, $stores[2]['queued']);
    }

    public function testUsesStoreTimezoneForUtcBounds()
    {
        $this->seed();

        $this->service->run('2026-01-01 00:00:00', '2026-01-31 23:59:59', 'default', true, false);

        $this->assertSame(['from' => '2025-12-31 23:00:00', 'to' => '2026-01-31 22:59:59'], $this->ranges[0]);
    }
}
