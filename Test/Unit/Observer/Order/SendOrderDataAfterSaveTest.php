<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Test\Unit\Observer\Order;

use ExpertSender\Ecdp\Observer\Order\SendOrderDataAfterSave;
use ExpertSender\Ecdp\Service\TaskService;
use Magento\Framework\DB\Adapter\DeadlockException;
use Magento\Framework\DB\Adapter\LockWaitException;
use Magento\Framework\Event;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Event\Observer;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class SendOrderDataAfterSaveTest extends TestCase
{
    private function observer($order): Observer
    {
        return new Observer(['event' => new Event(['order' => $order])]);
    }

    private function order()
    {
        $order = $this->createMock(Order::class);
        $order->method('getEntityId')->willReturn('12');
        $order->method('getStoreId')->willReturn('3');
        $order->method('getIncrementId')->willReturn('000000012');
        $order->method('getState')->willReturn('new');
        $order->method('getStatus')->willReturn('pending');
        $order->method('getOrigData')->willReturn(null);
        return $order;
    }

    public function testQueuesSingleOrderSyncTask(): void
    {
        $taskService = $this->createMock(TaskService::class);
        $taskService->expects($this->once())->method('createOrderSyncTask')->with(12, 3)->willReturn(true);
        $taskService->expects($this->never())->method('createOrderAddTask');
        $taskService->expects($this->never())->method('createOrderUpdateTask');
        $taskService->expects($this->never())->method('createOrderStatusUpdateTask');

        (new SendOrderDataAfterSave($taskService, $this->createMock(LoggerInterface::class)))
            ->execute($this->observer($this->order()));
    }

    public function testThrowableIsLoggedAndSwallowed(): void
    {
        $taskService = $this->createMock(TaskService::class);
        $taskService->method('createOrderSyncTask')->willThrowException(new \RuntimeException('queue table missing'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            $this->callback(function ($message) {
                return false !== strpos($message, 'queue table missing');
            }),
            $this->callback(function ($context) {
                return '12' === $context['orderId'];
            })
        );

        (new SendOrderDataAfterSave($taskService, $logger))->execute($this->observer($this->order()));
    }

    /**
     * @return array
     */
    public static function lockErrorProvider(): array
    {
        return [
            'deadlock' => [new DeadlockException('Deadlock found when trying to get lock')],
            'lock wait' => [new LockWaitException('Lock wait timeout exceeded')],
            'wrapped deadlock' => [
                new CouldNotSaveException(__('wrapped'), new DeadlockException('Deadlock found'))
            ]
        ];
    }

    /**
     * @dataProvider lockErrorProvider
     * @param \Exception $lockError
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('lockErrorProvider')]
    public function testLockErrorsAreLoggedAsWarningAndRethrown($lockError): void
    {
        $taskService = $this->createMock(TaskService::class);
        $taskService->method('createOrderSyncTask')->willThrowException($lockError);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');
        $logger->expects($this->once())->method('warning')->with(
            $this->callback(function ($message) use ($lockError) {
                return false !== strpos($message, get_class($lockError))
                    && false !== strpos($message, $lockError->getMessage());
            }),
            $this->callback(function ($context) use ($lockError) {
                return '12' === $context['orderId']
                    && '000000012' === $context['incrementId']
                    && get_class($lockError) . ': ' . $lockError->getMessage() === $context['error']
                    && $lockError === $context['exception'];
            })
        );

        try {
            (new SendOrderDataAfterSave($taskService, $logger))->execute($this->observer($this->order()));
            $this->fail('Lock error expected');
        } catch (\Exception $ex) {
            $this->assertSame($lockError, $ex);
        }
    }
}
