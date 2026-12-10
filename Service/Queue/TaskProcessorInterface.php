<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Service\Queue;

/**
 * Processes one normalised task row for TaskQueueRunner.
 */
interface TaskProcessorInterface
{
    public const OUTCOME_SENT_ADD = 'sent_add';
    public const OUTCOME_SENT_ADD_OR_REPLACE = 'sent_add_or_replace';
    public const OUTCOME_SKIPPED_UNCHANGED = 'skipped_unchanged';
    public const OUTCOME_SENT = 'sent';

    /**
     * @param array $taskRow id, task, object_id (int|null), attempts, version, store, force_send (ints),
     *                       custom_data (array|null)
     * @return string outcome label
     * @throws \ExpertSender\Ecdp\Exception\SyncException
     */
    public function processTask(array $taskRow): string;
}
