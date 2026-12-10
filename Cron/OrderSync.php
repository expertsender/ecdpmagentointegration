<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Cron;

use ExpertSender\Ecdp\Api\Data\TaskInterface;
use ExpertSender\Ecdp\Model\Config;
use ExpertSender\Ecdp\Service\OrderService;
use ExpertSender\Ecdp\Service\Queue\TaskQueueRunner;

class OrderSync
{
    /**
     * @var \ExpertSender\Ecdp\Service\Queue\TaskQueueRunner
     */
    protected $runner;

    /**
     * @var \ExpertSender\Ecdp\Service\OrderService
     */
    protected $orderService;

    /**
     * @var \ExpertSender\Ecdp\Model\Config
     */
    protected $config;

    /**
     * @param \ExpertSender\Ecdp\Service\Queue\TaskQueueRunner $runner
     * @param \ExpertSender\Ecdp\Service\OrderService $orderService
     * @param \ExpertSender\Ecdp\Model\Config $config
     */
    public function __construct(
        TaskQueueRunner $runner,
        OrderService $orderService,
        Config $config
    ) {
        $this->runner = $runner;
        $this->orderService = $orderService;
        $this->config = $config;
    }

    /**
     * @return void
     */
    public function execute()
    {
        $this->runner->run(
            [TaskInterface::TASK_ORDER_SYNC],
            $this->orderService,
            max(1, (int) $this->config->getOrderSyncMaxAttempts()),
            TaskQueueRunner::ENTITY_ORDER
        );
    }
}
