<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Setup;

use ExpertSender\Ecdp\Api\Data\ConsentInterface;
use ExpertSender\Ecdp\Api\Data\FieldMappingInterface;
use ExpertSender\Ecdp\Api\Data\OrderStatusMappingInterface;
use ExpertSender\Ecdp\Model\ResourceModel\Consent;
use ExpertSender\Ecdp\Model\ResourceModel\Consent\FormElement;
use ExpertSender\Ecdp\Model\ResourceModel\FieldMapping;
use ExpertSender\Ecdp\Model\ResourceModel\OrderStatusMapping;
use ExpertSender\Ecdp\Model\ResourceModel\OrderSyncHash;
use ExpertSender\Ecdp\Model\ResourceModel\Task;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Ddl\Table;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Setup\SchemaSetupInterface;
use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\UpgradeSchemaInterface;

class UpgradeSchema implements UpgradeSchemaInterface
{
    /**
     * Same length as `task` in the 1.1.x db_schema.xml (plan D3).
     */
    private const TASK_LENGTH = 64;

    /**
     * @var \ExpertSender\Ecdp\Setup\TaskQueueMigration
     */
    private $taskQueueMigration;

    /**
     * @param \ExpertSender\Ecdp\Setup\TaskQueueMigration $taskQueueMigration
     */
    public function __construct(TaskQueueMigration $taskQueueMigration)
    {
        $this->taskQueueMigration = $taskQueueMigration;
    }

    /**
     * {@inheritdoc}
     */
    public function upgrade(SchemaSetupInterface $setup, ModuleContextInterface $context)
    {
        $installer = $setup;
        $installer->startSetup();

        if (version_compare($context->getVersion(), '1.0.1', '<')) {
            $this->addStoreIdColumn($installer, FieldMapping::TABLE_NAME);
            $this->addStoreIdColumn($installer, FormElement::TABLE_NAME);
            $this->addStoreIdColumn($installer, Consent::TABLE_NAME);
            $this->addStoreIdColumn($installer, OrderStatusMapping::TABLE_NAME);
            $this->addStoreIdColumn($installer, Task::TABLE_NAME);
            $installer->getConnection()->dropColumn(
                FormElement::TABLE_NAME,
                'store_ids'
            );
            $this->updateOrderStatusMappingUniqueIndex($installer);
            $this->addConsentEcdpLabelColumn($installer);
        }

        if (version_compare($context->getVersion(), '1.0.2', '<')) {
            $installer->getConnection()->addIndex(
                $installer->getTable(FieldMapping::TABLE_NAME),
                $installer->getIdxName(
                    $installer->getTable(FieldMapping::TABLE_NAME),
                    [FieldMappingInterface::ECDP_FIELD, FieldMappingInterface::STORE, FieldMappingInterface::ENTITY],
                    AdapterInterface::INDEX_TYPE_UNIQUE
                ),
                [FieldMappingInterface::ECDP_FIELD, FieldMappingInterface::STORE, FieldMappingInterface::ENTITY],
                AdapterInterface::INDEX_TYPE_UNIQUE
            );
        }

        if (version_compare($context->getVersion(), '1.0.3', '<')) {
            $this->updateConsentUniqueIndex($installer);
        }

        if (version_compare($context->getVersion(), '1.0.5', '<')) {
            $this->hardenTaskQueue($installer);
        }

        $installer->endSetup();
    }

    /**
     * Order sync queue (spec 001, plan D3/D4/D6). Column and table definitions are identical to the 1.1.x
     * db_schema.xml, so moving a shop from 1.0.8 to 1.1.x causes no schema change.
     *
     * Order matters: shrink `task` before the migration adds the UNIQUE (task, object_id) key, so the key
     * fits the 767-byte InnoDB limit on MySQL 5.6/5.7 with utf8mb4.
     *
     * @param \Magento\Framework\Setup\SchemaSetupInterface $installer
     * @return void
     * @throws \Magento\Framework\Exception\LocalizedException when a task name is longer than 64 characters or NULL
     * @throws \Throwable
     */
    private function hardenTaskQueue(SchemaSetupInterface $installer)
    {
        $connection = $installer->getConnection();
        $tasksTable = $installer->getTable(Task::TABLE_NAME);

        $maxLength = (int) $connection->fetchOne(
            'SELECT MAX(CHAR_LENGTH(task)) FROM ' . $connection->quoteIdentifier($tasksTable)
        );

        if ($maxLength > self::TASK_LENGTH) {
            throw new LocalizedException(
                __(
                    'Cannot shorten %1.task to %2 characters: the longest value has %3 characters. '
                    . 'Remove or shorten those rows, then run setup:upgrade again.',
                    $tasksTable,
                    self::TASK_LENGTH,
                    $maxLength
                )
            );
        }

        // InstallSchema always created `task` NOT NULL, so this only catches rows written by other code with a
        // non-strict SQL mode or a hand-edited table; MODIFY ... NOT NULL would otherwise turn them into ''.
        $nullTasks = (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM ' . $connection->quoteIdentifier($tasksTable) . ' WHERE task IS NULL'
        );

        if ($nullTasks > 0) {
            throw new LocalizedException(
                __(
                    'Cannot make %1.task NOT NULL: %2 row(s) have no task name. '
                    . 'Delete those rows, then run setup:upgrade again.',
                    $tasksTable,
                    $nullTasks
                )
            );
        }

        $connection->modifyColumn(
            $tasksTable,
            'task',
            [
                'type' => Table::TYPE_TEXT,
                'length' => self::TASK_LENGTH,
                'nullable' => false,
                'comment' => 'Task name'
            ]
        );

        if (!$connection->tableColumnExists($tasksTable, 'version')) {
            $connection->addColumn(
                $tasksTable,
                'version',
                [
                    'type' => Table::TYPE_INTEGER,
                    'unsigned' => true,
                    'nullable' => false,
                    'default' => 0,
                    'comment' => 'Row version'
                ]
            );
        }

        if (!$connection->tableColumnExists($tasksTable, 'force_send')) {
            $connection->addColumn(
                $tasksTable,
                'force_send',
                [
                    'type' => Table::TYPE_SMALLINT,
                    'unsigned' => true,
                    'nullable' => false,
                    'default' => 0,
                    'comment' => 'Force AddOrReplace'
                ]
            );
        }

        $hashTable = $installer->getTable(OrderSyncHash::TABLE_NAME);

        if (!$connection->isTableExists($hashTable)) {
            $table = $connection->newTable($hashTable)
                ->addColumn(
                    'order_id',
                    Table::TYPE_INTEGER,
                    null,
                    ['unsigned' => true, 'nullable' => false, 'primary' => true],
                    'Order entity ID'
                )->addColumn(
                    'store',
                    Table::TYPE_SMALLINT,
                    null,
                    ['unsigned' => true, 'nullable' => false],
                    'Store ID'
                )->addColumn(
                    'payload_hash',
                    Table::TYPE_TEXT,
                    64,
                    ['nullable' => false],
                    'Payload hash'
                )->addColumn(
                    'updated_at',
                    Table::TYPE_TIMESTAMP,
                    null,
                    ['nullable' => false, 'default' => Table::TIMESTAMP_INIT_UPDATE],
                    'Updated at'
                )->setComment('ExpertSender order sync payload hashes');

            $connection->createTable($table);
        }

        // Converts legacy order rows, merges and dedupes, then adds the UNIQUE (task, object_id) key.
        $this->taskQueueMigration->execute($connection, $tasksTable);
    }

    /**
     * @param \Magento\Framework\Setup\SchemaSetupInterface $installer
     * @param string $table
     * @return void
     */
    private function addStoreIdColumn(SchemaSetupInterface $installer, string $table)
    {
        if ($installer->tableExists($table)) {
            $installer->getConnection()->truncateTable($table);
            $connection = $installer->getConnection();

            $connection->addColumn(
                $installer->getTable($table),
                'store',
                [
                    'type' => Table::TYPE_SMALLINT,
                    'unsigned' => true,
                    'nullable' => false,
                    'comment' => 'Store ID'
                ]
            );

            $connection->addForeignKey(
                $installer->getFkName(
                    $table,
                    'store',
                    'store',
                    'store_id'
                ),
                $table,
                'store',
                'store',
                'store_id'
            );
        }
    }

    /**
     * @param \Magento\Framework\Setup\SchemaSetupInterface $installer
     * @return void
     */
    private function updateOrderStatusMappingUniqueIndex(SchemaSetupInterface $installer)
    {
        $installer->getConnection()->dropIndex(
            OrderStatusMapping::TABLE_NAME,
            $installer->getIdxName(
                $installer->getTable(OrderStatusMapping::TABLE_NAME),
                [OrderStatusMappingInterface::ECDP_ORDER_STATUS],
                AdapterInterface::INDEX_TYPE_UNIQUE
            )
        );

        $installer->getConnection()->addIndex(
            $installer->getTable(OrderStatusMapping::TABLE_NAME),
            $installer->getIdxName(
                $installer->getTable(OrderStatusMapping::TABLE_NAME),
                [OrderStatusMappingInterface::ECDP_ORDER_STATUS, OrderStatusMappingInterface::STORE],
                AdapterInterface::INDEX_TYPE_UNIQUE
            ),
            [OrderStatusMappingInterface::ECDP_ORDER_STATUS, OrderStatusMappingInterface::STORE],
            AdapterInterface::INDEX_TYPE_UNIQUE
        );
    }

    /**
     * @param \Magento\Framework\Setup\SchemaSetupInterface $installer
     * @return void
     */
    private function addConsentEcdpLabelColumn(SchemaSetupInterface $installer)
    {
        if ($installer->tableExists(Consent::TABLE_NAME)) {
            $connection = $installer->getConnection();

            $connection->addColumn(
                $installer->getTable(Consent::TABLE_NAME),
                'ecdp_label',
                [
                    'type' => Table::TYPE_TEXT,
                    'nullable' => false,
                    'comment' => 'ECDP Label'
                ]
            );
        }
    }

    /**
     * @param \Magento\Framework\Setup\SchemaSetupInterface $installer
     * @return void
     */
    private function updateConsentUniqueIndex(SchemaSetupInterface $installer)
    {
        $installer->getConnection()->dropIndex(
            Consent::TABLE_NAME,
            $installer->getIdxName(
                $installer->getTable(Consent::TABLE_NAME),
                [ConsentInterface::ECDP_ID],
                AdapterInterface::INDEX_TYPE_UNIQUE
            )
        );

        $installer->getConnection()->addIndex(
            $installer->getTable(Consent::TABLE_NAME),
            $installer->getIdxName(
                $installer->getTable(Consent::TABLE_NAME),
                [ConsentInterface::ECDP_ID, ConsentInterface::STORE],
                AdapterInterface::INDEX_TYPE_UNIQUE
            ),
            [ConsentInterface::ECDP_ID, ConsentInterface::STORE],
            AdapterInterface::INDEX_TYPE_UNIQUE
        );
    }
}
