<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Test\Unit\Setup;

use ExpertSender\Ecdp\Setup\TaskQueueMigration;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\DuplicateException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class TaskQueueMigrationTest extends TestCase
{
    private const TABLE = 'pfx_endora_expertsender_tasks';
    private const UNIQUE_NAME = 'ENDORA_EXPERTSENDER_TASKS_TASK_OBJECT_ID';

    /**
     * @var array[] ordered log of [method, args]
     */
    private $calls = [];

    /**
     * @var int
     */
    private $indexListCall = 0;

    protected function setUp(): void
    {
        $this->calls = [];
        $this->indexListCall = 0;
    }

    /**
     * @param array[] $indexLists returned by successive getIndexList() calls (last one repeats)
     * @param array $groups duplicate groups
     * @param array $groupRows map "task|object_id" => rows
     * @param \Throwable|null $failOnQuery
     * @param array $orphanCounts legacy order rows without object_id, per task
     * @param array $laterGroups duplicate groups found by every later pass (rows written after the commit)
     * @param \Throwable|null $failFirstUniqueAdd thrown by the first unique addIndex() call
     * @return \Magento\Framework\DB\Adapter\AdapterInterface|\PHPUnit\Framework\MockObject\MockObject
     */
    private function createConnection(
        array $indexLists,
        array $groups = [],
        array $groupRows = [],
        ?\Throwable $failOnQuery = null,
        array $orphanCounts = [],
        array $laterGroups = [],
        ?\Throwable $failFirstUniqueAdd = null
    ) {
        $connection = $this->createMock(AdapterInterface::class);
        $calls = &$this->calls;
        $indexListCall = &$this->indexListCall;

        $connection->method('quoteIdentifier')->willReturnCallback(function ($name) {
            return '`' . $name . '`';
        });
        $connection->method('quote')->willReturnCallback(function ($value) {
            $values = is_array($value) ? $value : [$value];
            return implode(', ', array_map(function ($v) {
                return "'" . $v . "'";
            }, $values));
        });
        $connection->method('getIndexList')->willReturnCallback(
            function ($table) use (&$calls, &$indexListCall, $indexLists) {
                $calls[] = ['getIndexList', [$table]];
                $index = min($indexListCall, count($indexLists) - 1);
                $indexListCall++;
                return $indexLists[$index];
            }
        );
        $connection->method('getIndexName')->willReturnCallback(function ($table, $fields, $type) use (&$calls) {
            $calls[] = ['getIndexName', [$table, $fields, $type]];
            return strtoupper($table . '_' . implode('_', $fields));
        });
        $uniqueAdds = 0;
        $connection->method('addIndex')->willReturnCallback(
            function () use (&$calls, &$uniqueAdds, $failFirstUniqueAdd) {
                $args = func_get_args();
                $calls[] = ['addIndex', $args];
                if (AdapterInterface::INDEX_TYPE_UNIQUE === $args[3]) {
                    $uniqueAdds++;
                    if (1 === $uniqueAdds && null !== $failFirstUniqueAdd) {
                        throw $failFirstUniqueAdd;
                    }
                }
                return 1;
            }
        );
        foreach (['dropIndex', 'beginTransaction', 'commit', 'rollBack', 'delete', 'update'] as $method) {
            $connection->method($method)->willReturnCallback(function () use (&$calls, $method) {
                $calls[] = [$method, func_get_args()];
                return 1;
            });
        }
        $connection->method('query')->willReturnCallback(function ($sql) use (&$calls, $failOnQuery) {
            $calls[] = ['query', [$sql]];
            if (null !== $failOnQuery && false !== strpos($sql, 'DELETE d')) {
                throw $failOnQuery;
            }
            return null;
        });
        $connection->method('fetchPairs')->willReturnCallback(function ($sql) use (&$calls, $orphanCounts) {
            $calls[] = ['fetchPairs', [$sql]];
            return $orphanCounts;
        });
        $groupPasses = 0;
        $connection->method('fetchAll')->willReturnCallback(
            function ($sql, $bind = []) use (&$calls, &$groupPasses, $groups, $laterGroups, $groupRows) {
                $calls[] = ['fetchAll', [$sql, $bind]];
                if (false !== strpos($sql, 'HAVING COUNT(*) > 1')) {
                    $groupPasses++;
                    return 1 === $groupPasses ? $groups : $laterGroups;
                }
                $key = $bind[0] . '|' . $bind[1];
                return isset($groupRows[$key]) ? $groupRows[$key] : [];
            }
        );

        return $connection;
    }

    private function methodSequence(): array
    {
        $sequence = [];
        foreach ($this->calls as $call) {
            if (in_array($call[0], ['getIndexList', 'getIndexName', 'fetchAll', 'fetchPairs'], true)) {
                continue;
            }
            $label = $call[0];
            if ('query' === $label) {
                $label = 0 === strpos($call[1][0], 'INSERT') ? 'query:convert' : 'query:dedupe';
            }
            $sequence[] = $label;
        }
        return $sequence;
    }

    private function callsOf(string $method): array
    {
        return array_values(array_filter($this->calls, function ($call) use ($method) {
            return $call[0] === $method;
        }));
    }

    private static function index(string $name, string $type, array $columns): array
    {
        return ['KEY_NAME' => $name, 'INDEX_TYPE' => $type, 'COLUMNS_LIST' => $columns];
    }

    public function testStatementOrderOnFirstRun(): void
    {
        $primary = self::index('PRIMARY', 'primary', ['id']);
        $tmp = self::index(TaskQueueMigration::TMP_INDEX_NAME, 'index', ['task', 'object_id']);
        $unique = self::index(self::UNIQUE_NAME, 'unique', ['task', 'object_id']);
        $connection = $this->createConnection([
            ['PRIMARY' => $primary],
            ['PRIMARY' => $primary, TaskQueueMigration::TMP_INDEX_NAME => $tmp],
            ['PRIMARY' => $primary, TaskQueueMigration::TMP_INDEX_NAME => $tmp, self::UNIQUE_NAME => $unique],
        ]);

        (new TaskQueueMigration())->execute($connection, self::TABLE);

        $this->assertSame(
            [
                'addIndex',
                'beginTransaction',
                'query:convert',
                'delete',
                'query:dedupe',
                'commit',
                'beginTransaction',
                'query:dedupe',
                'commit',
                'addIndex',
                'dropIndex',
            ],
            $this->methodSequence()
        );

        $addIndex = $this->callsOf('addIndex');
        $this->assertSame(
            [self::TABLE, TaskQueueMigration::TMP_INDEX_NAME, ['task', 'object_id'], AdapterInterface::INDEX_TYPE_INDEX],
            array_slice($addIndex[0][1], 0, 4)
        );
        $this->assertSame(
            [self::TABLE, self::UNIQUE_NAME, ['task', 'object_id'], AdapterInterface::INDEX_TYPE_UNIQUE],
            array_slice($addIndex[1][1], 0, 4)
        );
        $this->assertSame(
            [self::TABLE, TaskQueueMigration::TMP_INDEX_NAME],
            array_slice($this->callsOf('dropIndex')[0][1], 0, 2)
        );
    }

    public function testIndexNameUsesUnprefixedTableName(): void
    {
        $connection = $this->createConnection([[]]);

        (new TaskQueueMigration())->execute($connection, self::TABLE);

        $nameCalls = $this->callsOf('getIndexName');
        $this->assertCount(1, $nameCalls);
        $this->assertSame(
            ['endora_expertsender_tasks', ['task', 'object_id'], AdapterInterface::INDEX_TYPE_UNIQUE],
            $nameCalls[0][1]
        );
    }

    public function testExistingTempKeyIsReusedNotReAdded(): void
    {
        $tmp = self::index(TaskQueueMigration::TMP_INDEX_NAME, 'index', ['task', 'object_id']);
        $unique = self::index(self::UNIQUE_NAME, 'unique', ['task', 'object_id']);
        $connection = $this->createConnection([
            [TaskQueueMigration::TMP_INDEX_NAME => $tmp],
            [TaskQueueMigration::TMP_INDEX_NAME => $tmp],
            [TaskQueueMigration::TMP_INDEX_NAME => $tmp, self::UNIQUE_NAME => $unique],
        ]);

        (new TaskQueueMigration())->execute($connection, self::TABLE);

        $addIndex = $this->callsOf('addIndex');
        $this->assertCount(1, $addIndex);
        $this->assertSame(AdapterInterface::INDEX_TYPE_UNIQUE, $addIndex[0][1][3]);
        $this->assertCount(1, $this->callsOf('dropIndex'));
    }

    public function testUniqueIndexDetectedByShapeUnderAnotherName(): void
    {
        $other = self::index('SOME_OTHER_NAME', 'unique', ['task', 'object_id']);
        $connection = $this->createConnection([['SOME_OTHER_NAME' => $other]]);

        (new TaskQueueMigration())->execute($connection, self::TABLE);

        $this->assertCount(0, $this->callsOf('addIndex'));
        $this->assertCount(0, $this->callsOf('dropIndex'));
        $this->assertSame(
            ['beginTransaction', 'query:convert', 'delete', 'query:dedupe', 'commit'],
            $this->methodSequence()
        );
    }

    public function testConvertSqlFiltersLegacyTypesAndNotNullObjectId(): void
    {
        $connection = $this->createConnection([[]]);

        (new TaskQueueMigration())->execute($connection, self::TABLE);

        $sql = $this->callsOf('query')[0][1][0];
        $this->assertNotFalse(strpos($sql, "INSERT INTO `" . self::TABLE . "`"));
        $this->assertNotFalse(strpos($sql, "SELECT 'order_sync', l.object_id, 0, NULL, MAX(l.store), 0, 0"));
        $this->assertNotFalse(strpos($sql, "l.task IN ('order_add', 'order_update', 'order_status_update')"));
        $this->assertNotFalse(strpos($sql, 'l.object_id IS NOT NULL'));
        $this->assertNotFalse(strpos($sql, 'NOT EXISTS'));
        $this->assertNotFalse(strpos($sql, 'GROUP BY l.object_id'));

        $delete = $this->callsOf('delete')[0][1];
        $this->assertSame(self::TABLE, $delete[0]);
        $this->assertSame(
            ['task IN (?)' => ['order_add', 'order_update', 'order_status_update']],
            $delete[1]
        );
    }

    public function testDedupeUsesMultiTableJoinKeepingHighestId(): void
    {
        $connection = $this->createConnection([[]]);

        (new TaskQueueMigration())->execute($connection, self::TABLE);

        $sql = $this->callsOf('query')[1][1][0];
        $this->assertSame(
            'DELETE d FROM `' . self::TABLE . '` d JOIN `' . self::TABLE . '` k'
            . ' ON k.task = d.task AND k.object_id = d.object_id AND k.id > d.id',
            $sql
        );
        $this->assertFalse(strpos($sql, ' IN ('));
    }

    public function testDuplicateGroupQueryExcludesNullObjectId(): void
    {
        $connection = $this->createConnection([[]]);

        (new TaskQueueMigration())->execute($connection, self::TABLE);

        $sql = $this->callsOf('fetchAll')[0][1][0];
        $this->assertNotFalse(strpos($sql, 'WHERE object_id IS NOT NULL GROUP BY task, object_id'));
    }

    public function testCustomerDuplicateGroupIsMergedIntoHighestId(): void
    {
        $connection = $this->createConnection(
            [[]],
            [['task' => 'customer_update', 'object_id' => '5']],
            [
                'customer_update|5' => [
                    ['id' => '10', 'custom_data' => '{"consentsData":{"consents":{"1":"True"},"messageId":null}}'],
                    ['id' => '12', 'custom_data' => '{"consentsData":{"consents":{"2":"False"},"messageId":null}}'],
                ],
            ]
        );

        (new TaskQueueMigration())->execute($connection, self::TABLE);

        $updates = $this->callsOf('update');
        $this->assertCount(1, $updates);
        $this->assertSame(self::TABLE, $updates[0][1][0]);
        $this->assertSame(['id = ?' => 12], $updates[0][1][2]);
        $this->assertSame(
            ['consentsData' => ['consents' => [1 => 'True', 2 => 'False'], 'messageId' => null]],
            json_decode($updates[0][1][1]['custom_data'], true)
        );
        $this->assertSame(
            [
                'addIndex',
                'beginTransaction',
                'query:convert',
                'delete',
                'update',
                'query:dedupe',
                'commit',
                'beginTransaction',
                'query:dedupe',
                'commit',
                'addIndex',
            ],
            $this->methodSequence()
        );
    }

    public function testMalformedJsonDoesNotThrowAndIsLogged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');
        $connection = $this->createConnection(
            [[]],
            [['task' => 'customer_update', 'object_id' => '5']],
            [
                'customer_update|5' => [
                    ['id' => '10', 'custom_data' => '{"consentsData":{"consents":{"1":"True"},"messageId":null}}'],
                    ['id' => '12', 'custom_data' => '{not json'],
                ],
            ]
        );

        (new TaskQueueMigration($logger))->execute($connection, self::TABLE);

        $updates = $this->callsOf('update');
        $this->assertCount(1, $updates);
        $this->assertSame(
            ['consentsData' => ['consents' => [1 => 'True'], 'messageId' => null]],
            json_decode($updates[0][1][1]['custom_data'], true)
        );
    }

    public function testOrderDuplicateGroupWithoutDataIsNotUpdated(): void
    {
        $connection = $this->createConnection(
            [[]],
            [['task' => 'order_sync', 'object_id' => '1']],
            ['order_sync|1' => [['id' => '1', 'custom_data' => null], ['id' => '2', 'custom_data' => null]]]
        );

        (new TaskQueueMigration())->execute($connection, self::TABLE);

        $this->assertCount(0, $this->callsOf('update'));
    }

    public function testRollbackWhenStatementThrows(): void
    {
        $connection = $this->createConnection([[]], [], [], new \RuntimeException('boom'));

        try {
            (new TaskQueueMigration())->execute($connection, self::TABLE);
            $this->fail('Exception expected');
        } catch (\RuntimeException $ex) {
            $this->assertSame('boom', $ex->getMessage());
        }

        $sequence = $this->methodSequence();
        $this->assertSame('rollBack', end($sequence));
        $this->assertNotContains('commit', $sequence);
        $this->assertCount(1, $this->callsOf('addIndex'));
    }

    public function testOrphanLegacyRowsAreCountedLoggedAndDeleted(): void
    {
        $unique = self::index(self::UNIQUE_NAME, 'unique', ['task', 'object_id']);
        $tmp = self::index(TaskQueueMigration::TMP_INDEX_NAME, 'index', ['task', 'object_id']);
        $connection = $this->createConnection(
            [[TaskQueueMigration::TMP_INDEX_NAME => $tmp, self::UNIQUE_NAME => $unique]],
            [],
            [],
            null,
            ['order_add' => '2', 'order_status_update' => '1']
        );
        $logged = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->willReturnCallback(
            function ($message, $context) use (&$logged) {
                $logged = [$message, $context];
            }
        );

        (new TaskQueueMigration($logger))->execute($connection, self::TABLE);

        $sql = $this->callsOf('fetchPairs')[0][1][0];
        $this->assertNotFalse(strpos($sql, 'object_id IS NULL'));
        $this->assertNotFalse(strpos($sql, "'order_add', 'order_update', 'order_status_update'"));
        $this->assertNotFalse(strpos($logged[0], 'deleting 3 legacy order task row(s)'));
        $this->assertSame(['order_add' => 2, 'order_status_update' => 1], $logged[1]['counts_by_task']);
        // The legacy delete still covers every legacy row, NULL object_id included.
        $delete = $this->callsOf('delete')[0][1];
        $this->assertSame(['task IN (?)' => ['order_add', 'order_update', 'order_status_update']], $delete[1]);
    }

    public function testNoOrphanLegacyRowsLogsNothing(): void
    {
        $unique = self::index(self::UNIQUE_NAME, 'unique', ['task', 'object_id']);
        $tmp = self::index(TaskQueueMigration::TMP_INDEX_NAME, 'index', ['task', 'object_id']);
        $connection = $this->createConnection([[TaskQueueMigration::TMP_INDEX_NAME => $tmp, self::UNIQUE_NAME => $unique]]);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        (new TaskQueueMigration($logger))->execute($connection, self::TABLE);
    }

    public function testLateDuplicatesAreMergedAndDeletedBeforeUniqueKey(): void
    {
        $connection = $this->createConnection(
            [[]],
            [],
            [
                'customer_update|5' => [
                    ['id' => '20', 'custom_data' => '{"consentsData":{"consents":{"1":"True"},"messageId":null}}'],
                    ['id' => '21', 'custom_data' => '{"consentsData":{"consents":{"2":"False"},"messageId":null}}'],
                ],
            ],
            null,
            [],
            [['task' => 'customer_update', 'object_id' => '5']]
        );

        (new TaskQueueMigration())->execute($connection, self::TABLE);

        $this->assertSame(
            [
                'addIndex',
                'beginTransaction',
                'query:convert',
                'delete',
                'query:dedupe',
                'commit',
                'beginTransaction',
                'update',
                'query:dedupe',
                'commit',
                'addIndex',
            ],
            $this->methodSequence()
        );
        $updates = $this->callsOf('update');
        $this->assertSame(['id = ?' => 21], $updates[0][1][2]);
        $this->assertSame(
            ['consentsData' => ['consents' => [1 => 'True', 2 => 'False'], 'messageId' => null]],
            json_decode($updates[0][1][1]['custom_data'], true)
        );
    }

    /**
     * @return array
     */
    public static function duplicateKeyErrorProvider(): array
    {
        $pdo = new \PDOException('SQLSTATE[23000]: Integrity constraint violation');
        $pdo->errorInfo = ['23000', 1062, "Duplicate entry 'customer_update-5'"];

        return [
            'adapter duplicate' => [new DuplicateException("Duplicate entry 'customer_update-5' for key")],
            'statement wrapping pdo' => [new \Zend_Db_Statement_Exception('Integrity constraint violation', 0, $pdo)],
            'message only' => [
                new \Zend_Db_Statement_Exception(
                    "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'order_sync-9' for key"
                )
            ]
        ];
    }

    /**
     * @dataProvider duplicateKeyErrorProvider
     * @param \Exception $duplicate
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('duplicateKeyErrorProvider')]
    public function testDuplicateKeyErrorDedupesAgainAndRetriesOnce($duplicate): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');
        $connection = $this->createConnection([[]], [], [], null, [], [], $duplicate);

        (new TaskQueueMigration($logger))->execute($connection, self::TABLE);

        $this->assertSame(
            [
                'addIndex',
                'beginTransaction',
                'query:convert',
                'delete',
                'query:dedupe',
                'commit',
                'beginTransaction',
                'query:dedupe',
                'commit',
                'addIndex',
                'beginTransaction',
                'query:dedupe',
                'commit',
                'addIndex',
            ],
            $this->methodSequence()
        );
    }

    public function testOtherErrorOnUniqueKeyIsRethrownWithoutRetry(): void
    {
        $failure = new \RuntimeException('Too many keys specified');
        $connection = $this->createConnection([[]], [], [], null, [], [], $failure);

        try {
            (new TaskQueueMigration())->execute($connection, self::TABLE);
            $this->fail('RuntimeException expected');
        } catch (\RuntimeException $ex) {
            $this->assertSame($failure, $ex);
        }

        $unique = array_filter($this->callsOf('addIndex'), function ($call) {
            return AdapterInterface::INDEX_TYPE_UNIQUE === $call[1][3];
        });
        $this->assertCount(1, $unique);
    }
}
