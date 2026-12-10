<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Cron;

use ExpertSender\Ecdp\Api\Data\TaskInterface;
use ExpertSender\Ecdp\Model\Config;
use ExpertSender\Ecdp\Service\CustomerService;
use ExpertSender\Ecdp\Service\Queue\TaskQueueRunner;

class CustomerSync
{
    /**
     * @var \ExpertSender\Ecdp\Service\Queue\TaskQueueRunner
     */
    protected $runner;

    /**
     * @var \ExpertSender\Ecdp\Service\CustomerService
     */
    protected $customerService;

    /**
     * @var \ExpertSender\Ecdp\Model\Config
     */
    protected $config;

    /**
     * @param \ExpertSender\Ecdp\Service\Queue\TaskQueueRunner $runner
     * @param \ExpertSender\Ecdp\Service\CustomerService $customerService
     * @param \ExpertSender\Ecdp\Model\Config $config
     */
    public function __construct(
        TaskQueueRunner $runner,
        CustomerService $customerService,
        Config $config
    ) {
        $this->runner = $runner;
        $this->customerService = $customerService;
        $this->config = $config;
    }

    /**
     * @return void
     */
    public function execute()
    {
        $this->runner->run(
            [
                TaskInterface::TASK_CUSTOMER_ADD,
                TaskInterface::TASK_CUSTOMER_UPDATE,
                TaskInterface::TASK_GUEST_CUSTOMER_UPDATE
            ],
            $this->customerService,
            max(1, (int) $this->config->getCustomerSyncMaxAttempts()),
            TaskQueueRunner::ENTITY_CUSTOMER
        );
    }
}
