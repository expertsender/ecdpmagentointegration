<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Test\Unit\Model\ResourceModel;

use ExpertSender\Ecdp\Model\ResourceModel\Task;
use ExpertSender\Ecdp\Service\Queue\CustomDataMerger;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\DeadlockException;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\CouldNotSaveException;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\TestCase;

#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class TaskTest extends TestCase
{
    private const TABLE = 'endora_expertsender_tasks';

    /**
     * @var \Magento\Framework\DB\Adapter\AdapterInterface|\PHPUnit\Framework\MockObject\MockObject
     */
    private $connection;

    /**
     * @var \ExpertSender\Ecdp\Model\ResourceModel\Task|\PHPUnit\Framework\MockObject\MockObject
     */
    private $resource;

    protected function setUp(): void
    {
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->resource = $this->createPartialMock(Task::class, ['getConnection', 'getMainTable']);
        $this->resource->method('getConnection')->willReturn($this->connection);
        $this->resource->method('getMainTable')->willReturn(self::TABLE);
    }

    private static function exprMap(array $fields): array
    {
        $map = [];
        foreach ($fields as $key => $value) {
            if (is_int($key)) {
                $map[$value] = 'VALUES';
            } else {
                $map[$key] = (string) $value;
            }
        }
        ksort($map);
        return $map;
    }

    public function testUpsertUpdateFieldsNeverTouchCustomData(): void
    {
        $captured = null;
        $this->connection->expects($this->once())->method('insertOnDuplicate')->willReturnCallback(
            function ($table, $rows, $fields) use (&$captured) {
                $captured = [$table, $rows, $fields];
                return 1;
            }
        );

        $this->resource->upsert('order_sync', 42, 3, true);

        $this->assertSame(self::TABLE, $captured[0]);
        $this->assertSame(
            [[
                'task' => 'order_sync',
                'object_id' => 42,
                'attempts' => 0,
                'custom_data' => null,
                'store' => 3,
                'version' => 0,
                'force_send' => 1,
            ]],
            $captured[1]
        );
        $this->assertSame(
            [
                'attempts' => '0',
                'force_send' => 'GREATEST(force_send, VALUES(force_send))',
                'store' => 'VALUES',
                'version' => 'version + 1',
            ],
            self::exprMap($captured[2])
        );
    }

    public function testUpsertWithoutForceInsertsZeroAndKeepsStickyFlag(): void
    {
        $captured = null;
        $this->connection->method('insertOnDuplicate')->willReturnCallback(
            function ($table, $rows, $fields) use (&$captured) {
                $captured = [$rows, $fields];
                return 1;
            }
        );

        $this->resource->upsert('order_sync', 1, 1);

        $this->assertSame(0, $captured[0][0]['force_send']);
        $this->assertSame('GREATEST(force_send, VALUES(force_send))', (string) $captured[1]['force_send']);
    }

    public function testUpsertManySortsByObjectIdAndChunks(): void
    {
        $batches = [];
        $this->connection->method('insertOnDuplicate')->willReturnCallback(
            function ($table, $rows, $fields) use (&$batches) {
                $batches[] = $rows;
                return count($rows);
            }
        );
        $ids = [];
        for ($i = 1200; $i >= 1; $i--) {
            $ids[$i] = 1;
        }

        $this->assertSame(1200, $this->resource->upsertMany('order_sync', $ids, false));

        $this->assertCount(3, $batches);
        $this->assertCount(500, $batches[0]);
        $this->assertCount(200, $batches[2]);
        $this->assertSame(1, $batches[0][0]['object_id']);
        $this->assertSame(1200, $batches[2][199]['object_id']);
    }

    public function testGuestInsertIsPlainInsert(): void
    {
        $this->connection->expects($this->never())->method('insertOnDuplicate');
        $this->connection->expects($this->once())->method('insert')->with(
            self::TABLE,
            [
                'task' => 'guest_customer_update',
                'object_id' => null,
                'attempts' => 0,
                'custom_data' => '{"email":"a@example.test"}',
                'store' => 1,
                'version' => 0,
                'force_send' => 0,
            ]
        )->willReturn(1);

        $this->resource->insert('guest_customer_update', ['email' => 'a@example.test'], 1);
    }

    public function testDeleteIfVersionUsesIdAndVersion(): void
    {
        $this->connection->expects($this->once())->method('delete')
            ->with(self::TABLE, ['id = ?' => 7, 'version = ?' => 3])
            ->willReturn(1);

        $this->assertTrue($this->resource->deleteIfVersion(7, 3));
    }

    public function testDeleteIfVersionReturnsFalseWhenNothingDeleted(): void
    {
        $this->connection->method('delete')->willReturn(0);

        $this->assertFalse($this->resource->deleteIfVersion(7, 3));
    }

    public function testIncrementAttemptsNeverChangesVersion(): void
    {
        $captured = null;
        $this->connection->expects($this->once())->method('update')->willReturnCallback(
            function ($table, $bind, $where) use (&$captured) {
                $captured = [$table, $bind, $where];
                return 1;
            }
        );

        $this->assertTrue($this->resource->incrementAttemptsIfVersion(7, 3));
        $this->assertSame(['attempts'], array_keys($captured[1]));
        $this->assertSame('attempts + 1', (string) $captured[1]['attempts']);
        $this->assertSame(['id = ?' => 7, 'version = ?' => 3], $captured[2]);
    }

    public function testFetchBatchOrdersByIdAfterId(): void
    {
        $select = $this->createMock(Select::class);
        $wheres = [];
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnCallback(function ($cond, $value = null) use ($select, &$wheres) {
            $wheres[] = [$cond, $value];
            return $select;
        });
        $select->expects($this->once())->method('order')->with('id ASC')->willReturnSelf();
        $select->expects($this->once())->method('limit')->with(100)->willReturnSelf();
        $this->connection->method('select')->willReturn($select);
        $this->connection->method('fetchAll')->with($select)->willReturn([['id' => '5']]);

        $this->assertSame([['id' => '5']], $this->resource->fetchBatch(['order_sync'], 4, 100));
        $this->assertSame([['task IN (?)', ['order_sync']], ['id > ?', 4]], $wheres);
    }

    /**
     * Records every connection call in order and wires a SELECT ... FOR UPDATE returning $existing.
     *
     * @param int[]|\Throwable[] $odkuResults successive insertOnDuplicate results
     * @param array|null $existing
     * @param int $transactionLevel
     * @return array log, filled by reference
     */
    private function wireMerged(array $odkuResults, ?array $existing, int $transactionLevel = 0): array
    {
        $log = [];
        $logRef = &$log;
        $merger = new \ReflectionProperty(Task::class, 'merger');
        if (PHP_VERSION_ID < 80100) {
            $merger->setAccessible(true);
        }
        $merger->setValue($this->resource, new CustomDataMerger());
        $logger = new \ReflectionProperty(Task::class, 'logger');
        if (PHP_VERSION_ID < 80100) {
            $logger->setAccessible(true);
        }
        $logger->setValue($this->resource, $this->createMock(LoggerInterface::class));

        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('forUpdate')->willReturnCallback(function ($flag = true) use ($select, &$logRef) {
            $logRef[] = ['forUpdate', $flag];
            return $select;
        });
        $this->connection->method('select')->willReturn($select);
        $this->connection->method('getTransactionLevel')->willReturn($transactionLevel);
        foreach (['beginTransaction', 'commit', 'rollBack'] as $method) {
            $this->connection->method($method)->willReturnCallback(function () use (&$logRef, $method) {
                $logRef[] = [$method];
                return $this->connection;
            });
        }
        $this->connection->method('insertOnDuplicate')->willReturnCallback(
            function ($table, $rows, $fields) use (&$logRef, &$odkuResults) {
                $logRef[] = ['insertOnDuplicate', $rows, $fields];
                $result = array_shift($odkuResults);
                if ($result instanceof \Throwable) {
                    throw $result;
                }
                return $result;
            }
        );
        $this->connection->method('fetchRow')->willReturnCallback(function () use (&$logRef, $existing) {
            $logRef[] = ['fetchRow'];
            return $existing;
        });
        $this->connection->method('update')->willReturnCallback(function ($table, $bind, $where) use (&$logRef) {
            $logRef[] = ['update', $bind, $where];
            return 1;
        });

        return [&$log];
    }

    private static function names(array $log): array
    {
        return array_map(function ($entry) {
            return $entry[0];
        }, $log);
    }

    public function testUpsertMergedInsertsWithoutSelectWhenNew(): void
    {
        $holder = $this->wireMerged([1], null);
        $data = ['consentsData' => ['consents' => [1 => 'True'], 'messageId' => null]];

        $this->resource->upsertMerged('customer_update', 5, 1, $data);

        $log = $holder[0];
        $this->assertSame(['beginTransaction', 'insertOnDuplicate', 'commit'], self::names($log));
        $this->assertSame(json_encode($data), $log[1][1][0]['custom_data']);
        $this->assertSame(
            ['attempts' => '0', 'store' => 'VALUES', 'version' => 'version + 1'],
            self::exprMap($log[1][2])
        );
    }

    public function testUpsertMergedExistingRowSelectsForUpdateThenUpdatesCustomDataOnly(): void
    {
        $holder = $this->wireMerged(
            [2],
            ['id' => '9', 'custom_data' => '{"consentsData":{"consents":{"1":"True"},"messageId":4}}']
        );

        $this->resource->upsertMerged(
            'customer_update',
            5,
            1,
            ['consentsData' => ['consents' => [2 => 'False'], 'messageId' => null]]
        );

        $log = $holder[0];
        $this->assertSame(
            ['beginTransaction', 'insertOnDuplicate', 'forUpdate', 'fetchRow', 'update', 'commit'],
            self::names($log)
        );
        $this->assertTrue($log[2][1]);
        $update = $log[4];
        $this->assertSame(['custom_data'], array_keys($update[1]));
        $this->assertSame(
            ['consentsData' => ['consents' => [1 => 'True', 2 => 'False'], 'messageId' => 4]],
            json_decode($update[1]['custom_data'], true)
        );
        $this->assertSame(['id = ?' => 9], $update[2]);
    }

    public function testUpsertMergedWithNullIncomingKeepsQueuedData(): void
    {
        $queued = '{"consentsData":{"consents":{"1":"True"},"messageId":4}}';
        $holder = $this->wireMerged([2], ['id' => '9', 'custom_data' => $queued]);

        $this->resource->upsertMerged('customer_update', 5, 1, null);

        $update = $holder[0][4];
        $this->assertSame(json_decode($queued, true), json_decode($update[1]['custom_data'], true));
    }

    public function testUpsertMergedUndecodableQueuedDataIsReplaced(): void
    {
        $holder = $this->wireMerged([2], ['id' => '9', 'custom_data' => '{broken']);
        $data = ['email' => 'x@example.test'];

        $this->resource->upsertMerged('customer_update', 5, 1, $data);

        $this->assertSame($data, json_decode($holder[0][4][1]['custom_data'], true));
    }

    public function testUpsertMergedRetriesOnDeadlockWhenOwningTransaction(): void
    {
        $holder = $this->wireMerged([new DeadlockException('Deadlock found'), 1], null, 0);

        $this->resource->upsertMerged('customer_update', 5, 1, null);

        $this->assertSame(
            ['beginTransaction', 'insertOnDuplicate', 'rollBack', 'beginTransaction', 'insertOnDuplicate', 'commit'],
            self::names($holder[0])
        );
    }

    public function testUpsertMergedRetriesAtMostThreeTimes(): void
    {
        $deadlocks = [];
        for ($i = 0; $i < 5; $i++) {
            $deadlocks[] = new DeadlockException('Deadlock found');
        }
        $holder = $this->wireMerged($deadlocks, null, 0);

        try {
            $this->resource->upsertMerged('customer_update', 5, 1, null);
            $this->fail('CouldNotSaveException expected');
        } catch (CouldNotSaveException $ex) {
            $this->assertInstanceOf(DeadlockException::class, $ex->getPrevious());
        }

        $this->assertCount(4, array_filter(self::names($holder[0]), function ($name) {
            return 'insertOnDuplicate' === $name;
        }));
    }

    public function testUpsertMergedNestedDeadlockIsRethrownWithoutRetry(): void
    {
        $holder = $this->wireMerged([new DeadlockException('Deadlock found'), 1], null, 1);

        try {
            $this->resource->upsertMerged('customer_update', 5, 1, null);
            $this->fail('CouldNotSaveException expected');
        } catch (CouldNotSaveException $ex) {
            $this->assertInstanceOf(DeadlockException::class, $ex->getPrevious());
        }

        $this->assertSame(['beginTransaction', 'insertOnDuplicate', 'rollBack'], self::names($holder[0]));
    }

    public function testUpsertMergedNeverSelectsBeforeTheWrite(): void
    {
        $holder = $this->wireMerged([2], ['id' => '9', 'custom_data' => null]);

        $this->resource->upsertMerged('customer_add', 5, 1, ['email' => 'a@example.test']);

        $names = self::names($holder[0]);
        $this->assertLessThan(array_search('fetchRow', $names, true), array_search('insertOnDuplicate', $names, true));
    }
}
