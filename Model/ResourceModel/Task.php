<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Model\ResourceModel;

use ExpertSender\Ecdp\Api\Data\TaskInterface;
use ExpertSender\Ecdp\Service\Queue\CustomDataMerger;
use Magento\Framework\DB\Adapter\DeadlockException;
use Magento\Framework\DB\Adapter\LockWaitException;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Magento\Framework\Model\ResourceModel\Db\Context;
use Psr\Log\LoggerInterface;

/**
 * Owns all task queue SQL (plan D5). The cron never saves a model it read.
 */
class Task extends AbstractDb
{
    public const TABLE_NAME = 'endora_expertsender_tasks';
    public const UPSERT_CHUNK_SIZE = 500;
    public const MAX_LOCK_RETRIES = 3;

    /**
     * @var \ExpertSender\Ecdp\Service\Queue\CustomDataMerger|null
     */
    protected $merger;

    /**
     * @var \Psr\Log\LoggerInterface|null
     */
    protected $logger;

    /**
     * @param \Magento\Framework\Model\ResourceModel\Db\Context $context
     * @param \ExpertSender\Ecdp\Service\Queue\CustomDataMerger $merger
     * @param \Psr\Log\LoggerInterface $logger
     * @param string|null $connectionName
     */
    public function __construct(
        Context $context,
        CustomDataMerger $merger,
        LoggerInterface $logger,
        $connectionName = null
    ) {
        $this->merger = $merger;
        $this->logger = $logger;
        parent::__construct($context, $connectionName);
    }

    /**
     * {@inheritdoc}
     */
    protected function _construct()
    {
        $this->_init(self::TABLE_NAME, 'id');
    }

    /**
     * Queue (or re-queue) one order row. Never touches custom_data; the force flag is sticky.
     *
     * @param string $task
     * @param int $objectId
     * @param int $storeId
     * @param bool $force
     * @return void
     */
    public function upsert(string $task, int $objectId, int $storeId, bool $force = false): void
    {
        $this->getConnection()->insertOnDuplicate(
            $this->getMainTable(),
            [$this->buildRow($task, $objectId, $storeId, $force)],
            $this->getUpsertUpdateFields()
        );
    }

    /**
     * Queue (or re-queue) one customer row, merging its custom data per FR-027 (plan D15).
     *
     * Write first: the ODKU takes the row lock (or an insert-intention lock for a new key) before
     * anything is read, so two first inserts serialise instead of deadlocking on a gap lock.
     *
     * @param string $task
     * @param int $objectId
     * @param int $storeId
     * @param array|null $customData
     * @return void
     * @throws \Magento\Framework\Exception\CouldNotSaveException
     */
    public function upsertMerged(string $task, int $objectId, int $storeId, ?array $customData): void
    {
        $connection = $this->getConnection();
        $ownsTransaction = 0 === (int) $connection->getTransactionLevel();
        $retries = 0;

        while (true) {
            $connection->beginTransaction();

            try {
                $this->writeMerged($task, $objectId, $storeId, $customData);
                $connection->commit();

                return;
            } catch (\Throwable $ex) {
                $connection->rollBack();

                if ($ownsTransaction && $retries < self::MAX_LOCK_RETRIES && $this->isLockError($ex)) {
                    $retries++;
                    continue;
                }

                throw new CouldNotSaveException(
                    __(
                        'Could not queue ExpertSender task %1 for object %2: %3',
                        $task,
                        $objectId,
                        $ex->getMessage()
                    ),
                    $ex instanceof \Exception ? $ex : null
                );
            }
        }
    }

    /**
     * Queue many rows of one task type, e.g. from the re-sync command.
     *
     * @param string $task
     * @param array $objectIdToStoreId object id => store id
     * @param bool $force
     * @return int number of rows passed to the upsert
     */
    public function upsertMany(string $task, array $objectIdToStoreId, bool $force): int
    {
        // Ascending object_id: concurrent runs take the unique-key locks in the same order.
        ksort($objectIdToStoreId, SORT_NUMERIC);
        $count = 0;

        foreach (array_chunk($objectIdToStoreId, self::UPSERT_CHUNK_SIZE, true) as $chunk) {
            $rows = [];

            foreach ($chunk as $objectId => $storeId) {
                $rows[] = $this->buildRow($task, (int) $objectId, (int) $storeId, $force);
            }

            $this->getConnection()->insertOnDuplicate(
                $this->getMainTable(),
                $rows,
                $this->getUpsertUpdateFields()
            );
            $count += count($rows);
        }

        return $count;
    }

    /**
     * Plain insert for rows without object id (guest tasks are never merged, FR-021).
     *
     * @param string $task
     * @param array|null $customData
     * @param int $storeId
     * @return void
     */
    public function insert(string $task, ?array $customData, int $storeId): void
    {
        $this->getConnection()->insert(
            $this->getMainTable(),
            [
                TaskInterface::TASK => $task,
                TaskInterface::OBJECT_ID => null,
                TaskInterface::ATTEMPTS => 0,
                TaskInterface::CUSTOM_DATA => $this->encode($customData),
                TaskInterface::STORE => $storeId,
                TaskInterface::VERSION => 0,
                TaskInterface::FORCE_SEND => 0
            ]
        );
    }

    /**
     * @param string[] $taskTypes
     * @param int $afterId
     * @param int $limit
     * @return array[] raw rows ordered by id
     */
    public function fetchBatch(array $taskTypes, int $afterId, int $limit): array
    {
        $connection = $this->getConnection();
        $select = $connection->select()
            ->from($this->getMainTable())
            ->where(TaskInterface::TASK . ' IN (?)', $taskTypes)
            ->where(TaskInterface::ID . ' > ?', $afterId)
            ->order(TaskInterface::ID . ' ASC')
            ->limit($limit);

        return $connection->fetchAll($select);
    }

    /**
     * @param int $id
     * @param int $version
     * @return bool true when the row was deleted, false when it changed meanwhile (FR-022)
     */
    public function deleteIfVersion(int $id, int $version): bool
    {
        return $this->getConnection()->delete(
            $this->getMainTable(),
            [TaskInterface::ID . ' = ?' => $id, TaskInterface::VERSION . ' = ?' => $version]
        ) > 0;
    }

    /**
     * Consumes an attempt only for the version that failed; never changes the version.
     *
     * @param int $id
     * @param int $version
     * @return bool
     */
    public function incrementAttemptsIfVersion(int $id, int $version): bool
    {
        return $this->getConnection()->update(
            $this->getMainTable(),
            [TaskInterface::ATTEMPTS => new \Zend_Db_Expr(TaskInterface::ATTEMPTS . ' + 1')],
            [TaskInterface::ID . ' = ?' => $id, TaskInterface::VERSION . ' = ?' => $version]
        ) > 0;
    }

    /**
     * @param string $task
     * @param int $objectId
     * @param int $storeId
     * @param array|null $customData
     * @return void
     */
    protected function writeMerged(string $task, int $objectId, int $storeId, ?array $customData): void
    {
        $connection = $this->getConnection();
        $table = $this->getMainTable();
        $row = $this->buildRow($task, $objectId, $storeId, false);
        $row[TaskInterface::CUSTOM_DATA] = $this->encode($customData);

        $affected = $connection->insertOnDuplicate(
            $table,
            [$row],
            [
                TaskInterface::ATTEMPTS => new \Zend_Db_Expr('0'),
                TaskInterface::VERSION => new \Zend_Db_Expr(TaskInterface::VERSION . ' + 1'),
                TaskInterface::STORE
            ]
        );

        // 1 = inserted with the incoming data. Anything else: the row existed and is now locked by us.
        if (1 === (int) $affected) {
            return;
        }

        $existing = $connection->fetchRow(
            $connection->select()
                ->from($table, [TaskInterface::ID, TaskInterface::CUSTOM_DATA])
                ->where(TaskInterface::TASK . ' = ?', $task)
                ->where(TaskInterface::OBJECT_ID . ' = ?', $objectId)
                ->forUpdate(true)
        );

        if (empty($existing)) {
            return;
        }

        $merged = $this->getMerger()->merge(
            $this->decodeQueued($existing, $task, $objectId),
            $customData
        );

        $connection->update(
            $table,
            [TaskInterface::CUSTOM_DATA => $this->encode($merged)],
            [TaskInterface::ID . ' = ?' => (int) $existing[TaskInterface::ID]]
        );
    }

    /**
     * @param array $existing
     * @param string $task
     * @param int $objectId
     * @return array|null
     */
    protected function decodeQueued(array $existing, string $task, int $objectId): ?array
    {
        $raw = $existing[TaskInterface::CUSTOM_DATA];

        if (null === $raw || '' === $raw) {
            return null;
        }

        $decoded = json_decode($raw, true);

        if (!is_array($decoded)) {
            if (null !== $this->logger) {
                $this->logger->warning(
                    'ExpertSender ECDP queued custom_data is not valid JSON; replaced by the new data',
                    [
                        'task' => $task,
                        'task_id' => (int) $existing[TaskInterface::ID],
                        'object_id' => $objectId,
                        'custom_data' => $raw
                    ]
                );
            }

            return null;
        }

        return $decoded;
    }

    /**
     * @param \Throwable $ex
     * @return bool
     */
    protected function isLockError(\Throwable $ex): bool
    {
        for ($current = $ex; null !== $current; $current = $current->getPrevious()) {
            if ($current instanceof DeadlockException || $current instanceof LockWaitException) {
                return true;
            }

            if ($current instanceof \PDOException) {
                $info = $current->errorInfo;
                if ('40001' === (string) $current->getCode()
                    || (is_array($info) && isset($info[1]) && in_array((int) $info[1], [1205, 1213], true))
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return \ExpertSender\Ecdp\Service\Queue\CustomDataMerger
     */
    protected function getMerger(): CustomDataMerger
    {
        if (null === $this->merger) {
            $this->merger = new CustomDataMerger();
        }

        return $this->merger;
    }

    /**
     * @param string $task
     * @param int $objectId
     * @param int $storeId
     * @param bool $force
     * @return array
     */
    protected function buildRow(string $task, int $objectId, int $storeId, bool $force): array
    {
        return [
            TaskInterface::TASK => $task,
            TaskInterface::OBJECT_ID => $objectId,
            TaskInterface::ATTEMPTS => 0,
            TaskInterface::CUSTOM_DATA => null,
            TaskInterface::STORE => $storeId,
            TaskInterface::VERSION => 0,
            TaskInterface::FORCE_SEND => $force ? 1 : 0
        ];
    }

    /**
     * @return array insertOnDuplicate update fields; custom_data is never part of it
     */
    protected function getUpsertUpdateFields(): array
    {
        return [
            TaskInterface::ATTEMPTS => new \Zend_Db_Expr('0'),
            TaskInterface::VERSION => new \Zend_Db_Expr(TaskInterface::VERSION . ' + 1'),
            TaskInterface::STORE,
            TaskInterface::FORCE_SEND => new \Zend_Db_Expr('GREATEST(force_send, VALUES(force_send))')
        ];
    }

    /**
     * @param array|null $data
     * @return string|null
     */
    protected function encode(?array $data): ?string
    {
        return null === $data ? null : json_encode($data);
    }
}
