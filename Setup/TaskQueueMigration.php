<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Setup;

use ExpertSender\Ecdp\Api\Data\TaskInterface;
use ExpertSender\Ecdp\Service\Queue\CustomDataMerger;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\DuplicateException;
use Psr\Log\LoggerInterface;

/**
 * Hardens the task queue table (plan D4). Shared by the 1.1.0 schema patch and the 1.0.8 UpgradeSchema.
 *
 * Every step is idempotent, so a run that failed half-way can be repeated.
 */
class TaskQueueMigration
{
    public const TASKS_TABLE = 'endora_expertsender_tasks';
    public const TMP_INDEX_NAME = 'ENDORA_EXPERTSENDER_TASKS_TASK_OBJECT_ID_TMP';
    public const KEY_COLUMNS = ['task', 'object_id'];

    /**
     * @var \Psr\Log\LoggerInterface|null
     */
    protected $logger;

    /**
     * @var \ExpertSender\Ecdp\Service\Queue\CustomDataMerger
     */
    protected $merger;

    /**
     * @param \Psr\Log\LoggerInterface|null $logger
     * @param \ExpertSender\Ecdp\Service\Queue\CustomDataMerger|null $merger
     */
    public function __construct(?LoggerInterface $logger = null, ?CustomDataMerger $merger = null)
    {
        $this->logger = $logger;
        $this->merger = $merger ?: new CustomDataMerger();
    }

    /**
     * @param \Magento\Framework\DB\Adapter\AdapterInterface $connection
     * @param string $tasksTable table name with the DB prefix applied
     * @return void
     * @throws \Throwable
     */
    public function execute(AdapterInterface $connection, string $tasksTable): void
    {
        // Step 0: non-unique helper key, so NOT EXISTS and the self-join do not scan the table per row.
        if (null === $this->findKeyIndex($connection, $tasksTable, false)) {
            $connection->addIndex(
                $tasksTable,
                self::TMP_INDEX_NAME,
                self::KEY_COLUMNS,
                AdapterInterface::INDEX_TYPE_INDEX
            );
        }

        $connection->beginTransaction();

        try {
            $this->convertLegacyOrderRows($connection, $tasksTable);
            $this->mergeDuplicateGroups($connection, $tasksTable);
            $this->deleteDuplicates($connection, $tasksTable);
            $connection->commit();
        } catch (\Throwable $ex) {
            $connection->rollBack();
            throw $ex;
        }

        // Step 3: unique (task, object_id), named from the unprefixed table name on every install.
        if (null === $this->findKeyIndex($connection, $tasksTable, true)) {
            // Rows written by live traffic after the commit above (setup:upgrade without maintenance mode)
            // may have added duplicates again: merge and dedupe once more right before the key.
            $this->dedupe($connection, $tasksTable);

            try {
                $this->addUniqueIndex($connection, $tasksTable);
            } catch (\Throwable $ex) {
                if (!$this->isDuplicateKeyError($ex)) {
                    throw $ex;
                }

                if (null !== $this->logger) {
                    $this->logger->warning(
                        'ExpertSender ECDP queue migration: duplicates appeared while adding the unique'
                        . ' (task, object_id) key; deduplicating again and retrying once',
                        ['table' => $tasksTable, 'error' => get_class($ex) . ': ' . $ex->getMessage()]
                    );
                }

                $this->dedupe($connection, $tasksTable);
                $this->addUniqueIndex($connection, $tasksTable);
            }
        }

        // Step 4: drop the helper key.
        foreach ($connection->getIndexList($tasksTable) as $index) {
            if (strtoupper((string) $index['KEY_NAME']) === self::TMP_INDEX_NAME) {
                $connection->dropIndex($tasksTable, $index['KEY_NAME']);
                break;
            }
        }
    }

    /**
     * Steps 2a and 2b in their own transaction.
     *
     * @param \Magento\Framework\DB\Adapter\AdapterInterface $connection
     * @param string $table
     * @return void
     * @throws \Throwable
     */
    protected function dedupe(AdapterInterface $connection, string $table): void
    {
        $connection->beginTransaction();

        try {
            $this->mergeDuplicateGroups($connection, $table);
            $this->deleteDuplicates($connection, $table);
            $connection->commit();
        } catch (\Throwable $ex) {
            $connection->rollBack();
            throw $ex;
        }
    }

    /**
     * @param \Magento\Framework\DB\Adapter\AdapterInterface $connection
     * @param string $table
     * @return void
     */
    protected function addUniqueIndex(AdapterInterface $connection, string $table): void
    {
        $connection->addIndex(
            $table,
            $connection->getIndexName(
                self::TASKS_TABLE,
                self::KEY_COLUMNS,
                AdapterInterface::INDEX_TYPE_UNIQUE
            ),
            self::KEY_COLUMNS,
            AdapterInterface::INDEX_TYPE_UNIQUE
        );
    }

    /**
     * MySQL error 1062 (duplicate entry) while the unique key is built, as the adapter or PDO reports it.
     *
     * @param \Throwable $ex
     * @return bool
     */
    protected function isDuplicateKeyError(\Throwable $ex): bool
    {
        for ($current = $ex; null !== $current; $current = $current->getPrevious()) {
            if ($current instanceof DuplicateException) {
                return true;
            }

            if ($current instanceof \PDOException) {
                $info = $current->errorInfo;
                if (is_array($info) && isset($info[1]) && 1062 === (int) $info[1]) {
                    return true;
                }
            }

            if (false !== stripos($current->getMessage(), 'Duplicate entry')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Step 1: one order_sync row per order that had legacy rows, then delete the legacy rows (FR-051).
     *
     * @param \Magento\Framework\DB\Adapter\AdapterInterface $connection
     * @param string $table
     * @return void
     */
    protected function convertLegacyOrderRows(AdapterInterface $connection, string $table): void
    {
        $quotedTable = $connection->quoteIdentifier($table);
        $legacy = $connection->quote($this->getLegacyOrderTasks());
        $sync = $connection->quote(TaskInterface::TASK_ORDER_SYNC);

        $this->logOrphanLegacyRows($connection, $quotedTable, $legacy);

        $connection->query(
            'INSERT INTO ' . $quotedTable
            . ' (task, object_id, attempts, custom_data, store, version, force_send)'
            . ' SELECT ' . $sync . ', l.object_id, 0, NULL, MAX(l.store), 0, 0 FROM ' . $quotedTable . ' l'
            . ' WHERE l.task IN (' . $legacy . ') AND l.object_id IS NOT NULL'
            . ' AND NOT EXISTS (SELECT 1 FROM ' . $quotedTable . ' s'
            . ' WHERE s.task = ' . $sync . ' AND s.object_id = l.object_id)'
            . ' GROUP BY l.object_id'
        );

        $connection->delete($table, ['task IN (?)' => $this->getLegacyOrderTasks()]);
    }

    /**
     * Legacy order rows without an order id cannot be converted; they are deleted with the rest, but counted.
     *
     * @param \Magento\Framework\DB\Adapter\AdapterInterface $connection
     * @param string $quotedTable
     * @param string $quotedLegacyTasks
     * @return void
     */
    protected function logOrphanLegacyRows(
        AdapterInterface $connection,
        string $quotedTable,
        string $quotedLegacyTasks
    ): void {
        $counts = (array) $connection->fetchPairs(
            'SELECT task, COUNT(*) FROM ' . $quotedTable
            . ' WHERE task IN (' . $quotedLegacyTasks . ') AND object_id IS NULL GROUP BY task'
        );
        $counts = array_map('intval', $counts);
        $total = array_sum($counts);

        if ($total > 0 && null !== $this->logger) {
            $this->logger->warning(
                sprintf(
                    'ExpertSender ECDP queue migration: deleting %d legacy order task row(s) without an order id;'
                    . ' they cannot be converted to order_sync',
                    $total
                ),
                ['counts_by_task' => $counts]
            );
        }
    }

    /**
     * Step 2a: fold custom_data of every duplicate group, in id order, into its highest-id row (FR-027).
     *
     * @param \Magento\Framework\DB\Adapter\AdapterInterface $connection
     * @param string $table
     * @return void
     */
    protected function mergeDuplicateGroups(AdapterInterface $connection, string $table): void
    {
        $quotedTable = $connection->quoteIdentifier($table);
        $groups = $connection->fetchAll(
            'SELECT task, object_id FROM ' . $quotedTable
            . ' WHERE object_id IS NOT NULL GROUP BY task, object_id HAVING COUNT(*) > 1'
        );

        foreach ($groups as $group) {
            $rows = $connection->fetchAll(
                'SELECT id, custom_data FROM ' . $quotedTable
                . ' WHERE task = ? AND object_id = ? ORDER BY id ASC',
                [$group['task'], (int) $group['object_id']]
            );

            if (count($rows) < 2) {
                continue;
            }

            $merged = null;
            $decoded = null;

            foreach ($rows as $row) {
                $decoded = $this->decode($row, $group);
                $merged = $this->merger->merge($merged, $decoded);
            }

            $survivor = end($rows);

            // $decoded holds the survivor's own data: write only when the fold changed it.
            if ($merged !== $decoded || $this->isUndecodable($survivor)) {
                $connection->update(
                    $table,
                    ['custom_data' => null === $merged ? null : json_encode($merged)],
                    ['id = ?' => (int) $survivor['id']]
                );
            }
        }
    }

    /**
     * Step 2b: keep the highest id per (task, object_id). Multi-table form: MySQL 5.6 rejects
     * DELETE ... WHERE id IN (subquery on the same table). NULL object_id rows never match the join.
     *
     * @param \Magento\Framework\DB\Adapter\AdapterInterface $connection
     * @param string $table
     * @return void
     */
    protected function deleteDuplicates(AdapterInterface $connection, string $table): void
    {
        $quotedTable = $connection->quoteIdentifier($table);

        $connection->query(
            'DELETE d FROM ' . $quotedTable . ' d JOIN ' . $quotedTable . ' k'
            . ' ON k.task = d.task AND k.object_id = d.object_id AND k.id > d.id'
        );
    }

    /**
     * @param \Magento\Framework\DB\Adapter\AdapterInterface $connection
     * @param string $table
     * @param bool $uniqueOnly
     * @return array|null
     */
    protected function findKeyIndex(AdapterInterface $connection, string $table, bool $uniqueOnly): ?array
    {
        foreach ($connection->getIndexList($table) as $index) {
            if (array_values($index['COLUMNS_LIST']) !== self::KEY_COLUMNS) {
                continue;
            }

            if (!$uniqueOnly || AdapterInterface::INDEX_TYPE_UNIQUE === strtolower((string) $index['INDEX_TYPE'])) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Undecodable JSON is treated as null and logged, so the upgrade never fails on data (plan R14).
     *
     * @param array $row
     * @param array $group
     * @return array|null
     */
    protected function decode(array $row, array $group): ?array
    {
        if (null === $row['custom_data'] || '' === $row['custom_data']) {
            return null;
        }

        $decoded = json_decode($row['custom_data'], true);

        if (!is_array($decoded)) {
            if (null !== $this->logger) {
                $this->logger->warning(
                    'ExpertSender ECDP task queue migration: undecodable custom_data treated as empty',
                    [
                        'task_id' => (int) $row['id'],
                        'task' => $group['task'],
                        'object_id' => (int) $group['object_id'],
                        'custom_data' => $row['custom_data']
                    ]
                );
            }

            return null;
        }

        return $decoded;
    }

    /**
     * @param array $row
     * @return bool
     */
    protected function isUndecodable(array $row): bool
    {
        return null !== $row['custom_data'] && '' !== $row['custom_data']
            && !is_array(json_decode($row['custom_data'], true));
    }

    /**
     * @return string[]
     */
    protected function getLegacyOrderTasks(): array
    {
        return [
            TaskInterface::TASK_ORDER_ADD,
            TaskInterface::TASK_ORDER_UPDATE,
            TaskInterface::TASK_ORDER_STATUS_UPDATE
        ];
    }
}
