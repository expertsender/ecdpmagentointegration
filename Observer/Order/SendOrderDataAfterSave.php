<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Observer\Order;

use ExpertSender\Ecdp\Observer\AbstractTaskObserver;
use Magento\Framework\DB\Adapter\DeadlockException;
use Magento\Framework\DB\Adapter\LockWaitException;
use Magento\Framework\Event\Observer;

class SendOrderDataAfterSave extends AbstractTaskObserver
{
    /**
     * Every save queues the single order sync task (FR-010); a queue failure never breaks the save (plan D2),
     * except a deadlock or lock wait timeout: the upsert runs inside the sales transaction, which the database
     * has already rolled back (deadlock) or which must not commit half-done, so it is rethrown for the caller's
     * retry/rollback handling.
     *
     * {@inheritdoc}
     */
    public function execute(Observer $observer)
    {
        /**
         * @var \Magento\Sales\Model\Order
         */
        $order = $observer->getEvent()->getOrder();

        try {
            $this->taskService->createOrderSyncTask((int) $order->getEntityId(), (int) $order->getStoreId());
        } catch (\Throwable $ex) {
            if ($this->isLockError($ex)) {
                $this->logger->warning(
                    'Lock error while creating order synchronisation task, rethrowing to the sales transaction: '
                    . get_class($ex) . ': ' . $ex->getMessage(),
                    [
                        'orderId' => $order->getEntityId(),
                        'incrementId' => $order->getIncrementId(),
                        'error' => get_class($ex) . ': ' . $ex->getMessage(),
                        'exception' => $ex
                    ]
                );

                throw $ex;
            }

            $this->logger->error(
                'There was an error while creating order synchronisation task: ' . $ex->getMessage(),
                ['orderId' => $order->getEntityId(), 'exception' => $ex]
            );
        }
    }

    /**
     * @param \Throwable $ex
     * @return bool
     */
    private function isLockError(\Throwable $ex): bool
    {
        for ($current = $ex; null !== $current; $current = $current->getPrevious()) {
            if ($current instanceof DeadlockException || $current instanceof LockWaitException) {
                return true;
            }
        }

        return false;
    }
}
