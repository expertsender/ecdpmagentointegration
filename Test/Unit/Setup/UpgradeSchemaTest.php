<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Test\Unit\Setup;

use ExpertSender\Ecdp\Setup\TaskQueueMigration;
use ExpertSender\Ecdp\Setup\UpgradeSchema;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Ddl\Table;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use PHPUnit\Framework\TestCase;

/**
 * The 1.0.8 `< 1.0.5` block. Also the drift guard between the lines: the expected definitions below are the
 * 1.1.x etc/db_schema.xml ones (task varchar 64; version int unsigned default 0; force_send smallint unsigned
 * default 0; endora_expertsender_order_sync_hashes). Change both lines together.
 */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class UpgradeSchemaTest extends TestCase
{
    private const PREFIX = 'pfx_';

    /**
     * @var array[] recorded connection calls: [method, args]
     */
    private $calls = [];

    /**
     * @var \Magento\Framework\DB\Ddl\Table[]
     */
    private $createdTables = [];

    /**
     * @var AdapterInterface|\PHPUnit\Framework\MockObject\MockObject
     */
    private $connection;

    /**
     * @param string $version DB version before the upgrade
     * @param TaskQueueMigration $migration
     * @param int $maxLength MAX(CHAR_LENGTH(task))
     * @param int $nullTasks COUNT(*) WHERE task IS NULL
     * @param bool $schemaExists version/force_send columns and the hash table already exist
     * @return void
     */
    private function upgrade($version, $migration, $maxLength = 21, $nullTasks = 0, $schemaExists = false)
    {
        $this->calls = [];
        $this->createdTables = [];
        $calls = &$this->calls;
        $createdTables = &$this->createdTables;

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('quoteIdentifier')->willReturnCallback(function ($name) {
            return '`' . $name . '`';
        });
        $connection->method('fetchOne')->willReturnCallback(
            function ($sql) use (&$calls, $maxLength, $nullTasks) {
                $calls[] = ['fetchOne', [$sql]];
                return false !== strpos($sql, 'IS NULL') ? (string) $nullTasks : (string) $maxLength;
            }
        );
        $connection->method('tableColumnExists')->willReturn($schemaExists);
        $connection->method('isTableExists')->willReturn($schemaExists);
        $connection->method('newTable')->willReturnCallback(function ($name) {
            $table = new Table();
            $table->setName($name);
            return $table;
        });
        $connection->method('createTable')->willReturnCallback(function ($table) use (&$calls, &$createdTables) {
            $calls[] = ['createTable', [$table->getName()]];
            $createdTables[] = $table;
            return null;
        });
        foreach (['modifyColumn', 'addColumn'] as $method) {
            $connection->method($method)->willReturnCallback(function () use (&$calls, $method) {
                $calls[] = [$method, array_slice(func_get_args(), 0, 3)];
                return true;
            });
        }
        $this->connection = $connection;

        $setup = $this->createMock(SchemaSetupInterface::class);
        $setup->method('getConnection')->willReturn($connection);
        $setup->method('getTable')->willReturnCallback(function ($name) {
            return self::PREFIX . $name;
        });
        $context = $this->createMock(ModuleContextInterface::class);
        $context->method('getVersion')->willReturn($version);

        (new UpgradeSchema($migration))->upgrade($setup, $context);
    }

    /**
     * @return TaskQueueMigration|\PHPUnit\Framework\MockObject\MockObject
     */
    private function migration()
    {
        return $this->getMockBuilder(TaskQueueMigration::class)->disableOriginalConstructor()->getMock();
    }

    /**
     * @param string $method
     * @return array[] argument lists
     */
    private function argsOf($method)
    {
        $args = [];
        foreach ($this->calls as $call) {
            if ($method === $call[0]) {
                $args[] = $call[1];
            }
        }
        return $args;
    }

    /**
     * @param array $column normalised Ddl\Table column
     * @return array
     */
    private static function project(array $column)
    {
        return [
            'COLUMN_TYPE' => $column['COLUMN_TYPE'],
            'LENGTH' => $column['LENGTH'],
            'UNSIGNED' => $column['UNSIGNED'],
            'NULLABLE' => $column['NULLABLE'],
            'DEFAULT' => $column['DEFAULT'],
            'PRIMARY' => $column['PRIMARY'],
            'COMMENT' => $column['COMMENT']
        ];
    }

    public function testSkippedWhenAlreadyAt105(): void
    {
        $migration = $this->migration();
        $migration->expects($this->never())->method('execute');

        $this->upgrade('1.0.5', $migration);

        $this->assertSame([], $this->calls);
    }

    /**
     * @return array
     */
    public static function guardProvider(): array
    {
        return [
            'task longer than 64' => [65, 0, '65'],
            'task NULL' => [21, 2, '2 row(s)']
        ];
    }

    /**
     * @dataProvider guardProvider
     * @param int $maxLength
     * @param int $nullTasks
     * @param string $expectedText
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('guardProvider')]
    public function testGuardAbortsBeforeAnySchemaChange($maxLength, $nullTasks, $expectedText): void
    {
        $migration = $this->migration();
        $migration->expects($this->never())->method('execute');

        try {
            $this->upgrade('1.0.4', $migration, $maxLength, $nullTasks);
            $this->fail('LocalizedException expected');
        } catch (LocalizedException $ex) {
            $this->assertNotFalse(strpos($ex->getMessage(), self::PREFIX . 'endora_expertsender_tasks'));
            $this->assertNotFalse(strpos($ex->getMessage(), $expectedText));
        }

        $this->assertSame([], $this->argsOf('modifyColumn'));
        $this->assertSame([], $this->argsOf('addColumn'));
        $this->assertSame([], $this->argsOf('createTable'));
    }

    public function testUpgradeFrom104MatchesDeclarativeSchema(): void
    {
        $migration = $this->migration();
        $migration->expects($this->once())->method('execute')
            ->with($this->anything(), self::PREFIX . 'endora_expertsender_tasks');

        $this->upgrade('1.0.4', $migration);

        $tasks = self::PREFIX . 'endora_expertsender_tasks';
        $this->assertSame(
            [[
                $tasks,
                'task',
                ['type' => Table::TYPE_TEXT, 'length' => 64, 'nullable' => false, 'comment' => 'Task name']
            ]],
            $this->argsOf('modifyColumn')
        );
        $this->assertSame(
            [
                [
                    $tasks,
                    'version',
                    [
                        'type' => Table::TYPE_INTEGER,
                        'unsigned' => true,
                        'nullable' => false,
                        'default' => 0,
                        'comment' => 'Row version'
                    ]
                ],
                [
                    $tasks,
                    'force_send',
                    [
                        'type' => Table::TYPE_SMALLINT,
                        'unsigned' => true,
                        'nullable' => false,
                        'default' => 0,
                        'comment' => 'Force AddOrReplace'
                    ]
                ]
            ],
            $this->argsOf('addColumn')
        );

        $this->assertCount(1, $this->createdTables);
        $hashes = $this->createdTables[0];
        $this->assertSame(self::PREFIX . 'endora_expertsender_order_sync_hashes', $hashes->getName());
        $this->assertSame('ExpertSender order sync payload hashes', $hashes->getComment());
        $columns = array_map(function (array $column) {
            return self::project($column);
        }, $hashes->getColumns());
        $this->assertSame(
            [
                'ORDER_ID' => [
                    'COLUMN_TYPE' => Table::TYPE_INTEGER,
                    'LENGTH' => null,
                    'UNSIGNED' => true,
                    'NULLABLE' => false,
                    'DEFAULT' => false,
                    'PRIMARY' => true,
                    'COMMENT' => 'Order entity ID'
                ],
                'STORE' => [
                    'COLUMN_TYPE' => Table::TYPE_SMALLINT,
                    'LENGTH' => null,
                    'UNSIGNED' => true,
                    'NULLABLE' => false,
                    'DEFAULT' => false,
                    'PRIMARY' => false,
                    'COMMENT' => 'Store ID'
                ],
                'PAYLOAD_HASH' => [
                    'COLUMN_TYPE' => Table::TYPE_TEXT,
                    'LENGTH' => 64,
                    'UNSIGNED' => false,
                    'NULLABLE' => false,
                    'DEFAULT' => false,
                    'PRIMARY' => false,
                    'COMMENT' => 'Payload hash'
                ],
                'UPDATED_AT' => [
                    'COLUMN_TYPE' => Table::TYPE_TIMESTAMP,
                    'LENGTH' => null,
                    'UNSIGNED' => false,
                    'NULLABLE' => false,
                    'DEFAULT' => Table::TIMESTAMP_INIT_UPDATE,
                    'PRIMARY' => false,
                    'COMMENT' => 'Updated at'
                ]
            ],
            $columns
        );

        // The length change runs before the migration adds the unique key (plan D3).
        $methods = array_column($this->calls, 0);
        $this->assertSame(['fetchOne', 'fetchOne', 'modifyColumn'], array_slice($methods, 0, 3));
    }

    public function testRerunWithExistingSchemaOnlyRunsMigration(): void
    {
        $migration = $this->migration();
        $migration->expects($this->once())->method('execute')
            ->with($this->anything(), self::PREFIX . 'endora_expertsender_tasks');

        $this->upgrade('1.0.4', $migration, 21, 0, true);

        $this->assertSame([], $this->argsOf('addColumn'));
        $this->assertSame([], $this->argsOf('createTable'));
        $this->assertCount(1, $this->argsOf('modifyColumn'));
    }
}
