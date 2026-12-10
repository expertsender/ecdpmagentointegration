<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Service\Queue;

use ExpertSender\Ecdp\Api\Data\TaskInterface;
use ExpertSender\Ecdp\Exception\PermanentSyncException;
use ExpertSender\Ecdp\Exception\SyncException;
use ExpertSender\Ecdp\Model\ResourceModel\Task as TaskResource;
use Psr\Log\LoggerInterface;

/**
 * Shared cron loop for order and customer tasks (plan D10).
 *
 * Rows are processed in id order (FR-023), removed only if their version is unchanged (FR-022),
 * and every removal that is not a success writes exactly one `error` entry (FR-033, FR-034).
 */
class TaskQueueRunner
{
    public const ENTITY_ORDER = 'order';
    public const ENTITY_CUSTOMER = 'customer';

    public const MARKER_ABANDONED = 'abandoned';
    public const MARKER_RETRY = 'retry';
    public const MARKER_SUPERSEDED = 'superseded';

    /**
     * @var \ExpertSender\Ecdp\Model\ResourceModel\Task
     */
    protected $taskResource;

    /**
     * @var \Psr\Log\LoggerInterface
     */
    protected $logger;

    /**
     * @var int
     */
    protected $pageSize;

    /**
     * @var int
     */
    protected $maxTasksPerRun;

    /**
     * @param \ExpertSender\Ecdp\Model\ResourceModel\Task $taskResource
     * @param \Psr\Log\LoggerInterface $logger Magento's default logger (system.log), not the API debug logger
     * @param int $pageSize
     * @param int $maxTasksPerRun
     */
    public function __construct(
        TaskResource $taskResource,
        LoggerInterface $logger,
        int $pageSize = 100,
        int $maxTasksPerRun = 500
    ) {
        $this->taskResource = $taskResource;
        $this->logger = $logger;
        $this->pageSize = max(1, $pageSize);
        $this->maxTasksPerRun = max(1, $maxTasksPerRun);
    }

    /**
     * @param string[] $taskTypes
     * @param \ExpertSender\Ecdp\Service\Queue\TaskProcessorInterface $processor
     * @param int $maxAttempts
     * @param string $entityLabel self::ENTITY_ORDER or self::ENTITY_CUSTOMER
     * @return void
     */
    public function run(array $taskTypes, TaskProcessorInterface $processor, int $maxAttempts, string $entityLabel): void
    {
        $afterId = 0;
        $done = 0;

        while ($done < $this->maxTasksPerRun) {
            $rows = $this->taskResource->fetchBatch(
                $taskTypes,
                $afterId,
                min($this->pageSize, $this->maxTasksPerRun - $done)
            );

            if (empty($rows)) {
                break;
            }

            foreach ($rows as $rawRow) {
                $afterId = (int) $rawRow[TaskInterface::ID];
                $done++;
                $this->processRow($rawRow, $processor, $maxAttempts, $entityLabel);

                if ($done >= $this->maxTasksPerRun) {
                    break;
                }
            }
        }
    }

    /**
     * @param array $rawRow
     * @param \ExpertSender\Ecdp\Service\Queue\TaskProcessorInterface $processor
     * @param int $maxAttempts
     * @param string $entityLabel
     * @return void
     */
    protected function processRow(
        array $rawRow,
        TaskProcessorInterface $processor,
        int $maxAttempts,
        string $entityLabel
    ): void {
        $row = $rawRow;

        try {
            try {
                $row = $this->normalizeRow($rawRow);
                $outcome = $processor->processTask($row);

                if (!$this->taskResource->deleteIfVersion($row[TaskInterface::ID], $row[TaskInterface::VERSION])) {
                    $this->logger->info(
                        sprintf(
                            'ExpertSender ECDP %s task %s #%d: %s, changed during processing, kept for the next run',
                            $entityLabel,
                            $row[TaskInterface::TASK],
                            $row[TaskInterface::ID],
                            $outcome
                        )
                    );
                }
            } catch (PermanentSyncException $ex) {
                $this->abandon($row, $ex, (int) $row[TaskInterface::ATTEMPTS] + 1, $entityLabel);
            } catch (\Throwable $ex) {
                // FR-024: any failure, including PHP errors, is retried up to max attempts.
                $attempts = (int) $row[TaskInterface::ATTEMPTS] + 1;

                if ($attempts >= $maxAttempts) {
                    $this->abandon($row, $ex, $attempts, $entityLabel);
                } elseif ($this->taskResource->incrementAttemptsIfVersion(
                    (int) $row[TaskInterface::ID],
                    (int) $row[TaskInterface::VERSION]
                )) {
                    $context = $this->buildContext($row, $ex, $attempts, $entityLabel, self::MARKER_RETRY);
                    $this->logger->warning($this->buildMessage(self::MARKER_RETRY, $entityLabel, $context), $context);
                } else {
                    $this->logger->info(
                        sprintf(
                            'ExpertSender ECDP %s task %s #%d failed, a newer change is queued; attempt not consumed',
                            $entityLabel,
                            $row[TaskInterface::TASK],
                            $row[TaskInterface::ID]
                        ),
                        $this->buildContext($row, $ex, (int) $row[TaskInterface::ATTEMPTS], $entityLabel, 'kept')
                    );
                }
            }
        } catch (\Throwable $bookkeepingError) {
            // A failure of the queue bookkeeping itself never stops the run (FR-024).
            $context = $this->buildContext(
                $row,
                $bookkeepingError,
                isset($row[TaskInterface::ATTEMPTS]) ? (int) $row[TaskInterface::ATTEMPTS] : 0,
                $entityLabel,
                'bookkeeping_error'
            );
            $this->logger->error(
                sprintf(
                    'ExpertSender ECDP %s task queue bookkeeping failed for task #%s: %s',
                    $entityLabel,
                    isset($row[TaskInterface::ID]) ? $row[TaskInterface::ID] : '?',
                    $bookkeepingError->getMessage()
                ),
                $context
            );
        }
    }

    /**
     * @param array $row
     * @param \Throwable $ex
     * @param int $attempts
     * @param string $entityLabel
     * @return void
     */
    protected function abandon(array $row, \Throwable $ex, int $attempts, string $entityLabel): void
    {
        if ($this->taskResource->deleteIfVersion((int) $row[TaskInterface::ID], (int) $row[TaskInterface::VERSION])) {
            $context = $this->buildContext($row, $ex, $attempts, $entityLabel, self::MARKER_ABANDONED);
            $this->logger->error($this->buildMessage(self::MARKER_ABANDONED, $entityLabel, $context), $context);

            return;
        }

        $context = $this->buildContext($row, $ex, $attempts, $entityLabel, self::MARKER_SUPERSEDED);
        $this->logger->warning(
            sprintf(
                'ExpertSender ECDP %s task %s #%d: failure on superseded version, newer change kept: %s',
                $entityLabel,
                $context['task'],
                $context['task_id'],
                $context['reason']
            ),
            $context
        );
    }

    /**
     * @param array $rawRow
     * @return array
     * @throws \ExpertSender\Ecdp\Exception\PermanentSyncException
     */
    protected function normalizeRow(array $rawRow): array
    {
        $row = $rawRow;

        foreach ([
            TaskInterface::ID,
            TaskInterface::ATTEMPTS,
            TaskInterface::VERSION,
            TaskInterface::STORE,
            TaskInterface::FORCE_SEND
        ] as $key) {
            $row[$key] = isset($rawRow[$key]) ? (int) $rawRow[$key] : 0;
        }

        $row[TaskInterface::OBJECT_ID] = isset($rawRow[TaskInterface::OBJECT_ID])
            ? (int) $rawRow[TaskInterface::OBJECT_ID] : null;
        $row[TaskInterface::CUSTOM_DATA] = null;

        if (isset($rawRow[TaskInterface::CUSTOM_DATA]) && '' !== $rawRow[TaskInterface::CUSTOM_DATA]) {
            $decoded = json_decode($rawRow[TaskInterface::CUSTOM_DATA], true);

            if (!is_array($decoded)) {
                throw new PermanentSyncException(
                    __('Task custom data is not valid JSON'),
                    [
                        'reason' => SyncException::REASON_PAYLOAD_BUILD_FAILED,
                        'error' => 'Undecodable custom_data: ' . $rawRow[TaskInterface::CUSTOM_DATA]
                    ]
                );
            }

            $row[TaskInterface::CUSTOM_DATA] = $decoded;
        }

        return $row;
    }

    /**
     * Full log context (FR-033). The response body is never truncated.
     *
     * @param array $row
     * @param \Throwable $ex
     * @param int $attempts
     * @param string $entityLabel
     * @param string $marker
     * @return array
     */
    protected function buildContext(array $row, \Throwable $ex, int $attempts, string $entityLabel, string $marker): array
    {
        $exContext = $ex instanceof SyncException ? $ex->getContext() : [];
        $objectId = isset($row[TaskInterface::OBJECT_ID]) && '' !== $row[TaskInterface::OBJECT_ID]
            ? (int) $row[TaskInterface::OBJECT_ID] : null;
        $storeId = isset($row[TaskInterface::STORE]) ? (int) $row[TaskInterface::STORE] : null;

        $context = [
            'marker' => $marker,
            'reason' => isset($exContext['reason']) ? $exContext['reason'] : SyncException::REASON_UNEXPECTED_ERROR,
            'task' => isset($row[TaskInterface::TASK]) ? $row[TaskInterface::TASK] : null,
            'task_id' => isset($row[TaskInterface::ID]) ? (int) $row[TaskInterface::ID] : null,
            'attempts' => $attempts
        ];

        if (self::ENTITY_ORDER === $entityLabel) {
            $context['order_id'] = $objectId;
            $context['increment_id'] = null;
        } elseif (null === $objectId) {
            $customData = isset($row[TaskInterface::CUSTOM_DATA]) && is_array($row[TaskInterface::CUSTOM_DATA])
                ? $row[TaskInterface::CUSTOM_DATA] : [];
            $context['guest_email'] = isset($customData['email']) ? $customData['email'] : null;
        } else {
            $context['customer_id'] = $objectId;
        }

        $context['store_id'] = $storeId;
        $context['response_code'] = null;
        $context['response_body'] = null;

        foreach ($exContext as $key => $value) {
            // The row already knows some fields (e.g. store_id); an unknown (null) value never hides them.
            if ('marker' === $key || (null === $value && isset($context[$key]))) {
                continue;
            }
            $context[$key] = $value;
        }

        $context['error'] = get_class($ex) . ': ' . $ex->getMessage()
            . (isset($exContext['error']) ? ' | ' . $exContext['error'] : '');

        return $context;
    }

    /**
     * @param string $marker
     * @param string $entityLabel
     * @param array $context
     * @return string
     */
    protected function buildMessage(string $marker, string $entityLabel, array $context): string
    {
        return sprintf(
            'ExpertSender ECDP [%s] %s task %s #%s: %s',
            $marker,
            $entityLabel,
            $context['task'],
            $context['task_id'],
            $context['reason']
        );
    }
}
