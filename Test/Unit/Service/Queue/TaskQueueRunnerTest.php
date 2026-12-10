<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Test\Unit\Service\Queue;

use ExpertSender\Ecdp\Exception\PermanentSyncException;
use ExpertSender\Ecdp\Exception\TransientSyncException;
use ExpertSender\Ecdp\Model\ResourceModel\Task as TaskResource;
use ExpertSender\Ecdp\Service\Queue\TaskProcessorInterface;
use ExpertSender\Ecdp\Service\Queue\TaskQueueRunner;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class TaskQueueRunnerTest extends TestCase
{
    /**
     * @var \ExpertSender\Ecdp\Model\ResourceModel\Task|\PHPUnit\Framework\MockObject\MockObject
     */
    private $resource;

    /**
     * @var array[] [level, message, context]
     */
    private $logs = [];

    /**
     * @var \Psr\Log\LoggerInterface|\PHPUnit\Framework\MockObject\MockObject
     */
    private $logger;

    /**
     * @var array[] fetchBatch calls
     */
    private $fetchCalls = [];

    protected function setUp(): void
    {
        $this->logs = [];
        $this->fetchCalls = [];
        $this->resource = $this->createMock(TaskResource::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $logs = &$this->logs;
        foreach (['error', 'warning', 'info', 'debug', 'notice', 'critical'] as $level) {
            $this->logger->method($level)->willReturnCallback(
                function ($message, array $context = []) use (&$logs, $level) {
                    $logs[] = [$level, $message, $context];
                }
            );
        }
    }

    /**
     * @param array[] $rows all rows in the queue (raw DB strings)
     */
    private function givenQueue(array $rows): void
    {
        $fetchCalls = &$this->fetchCalls;
        $this->resource->method('fetchBatch')->willReturnCallback(
            function ($types, $afterId, $limit) use ($rows, &$fetchCalls) {
                $fetchCalls[] = [$types, $afterId, $limit];
                $result = [];
                foreach ($rows as $row) {
                    if ((int) $row['id'] > $afterId && count($result) < $limit) {
                        $result[] = $row;
                    }
                }
                return $result;
            }
        );
    }

    private static function orderRow(int $id, int $attempts = 0, int $version = 0, ?string $customData = null): array
    {
        return [
            'id' => (string) $id,
            'task' => 'order_sync',
            'object_id' => (string) (100 + $id),
            'attempts' => (string) $attempts,
            'custom_data' => $customData,
            'store' => '1',
            'version' => (string) $version,
            'force_send' => '0',
        ];
    }

    private function processor(callable $callback): TaskProcessorInterface
    {
        $processor = $this->createMock(TaskProcessorInterface::class);
        $processor->method('processTask')->willReturnCallback($callback);
        return $processor;
    }

    private function runner(int $pageSize = 100, int $max = 500): TaskQueueRunner
    {
        return new TaskQueueRunner($this->resource, $this->logger, $pageSize, $max);
    }

    private function logsOf(string $level): array
    {
        return array_values(array_filter($this->logs, function ($log) use ($level) {
            return $log[0] === $level;
        }));
    }

    private static function sortedKeys(array $context): array
    {
        $keys = array_keys($context);
        sort($keys);
        return $keys;
    }

    private static function orderKeys(): array
    {
        $keys = [
            'marker', 'reason', 'task', 'task_id', 'attempts', 'order_id', 'increment_id', 'store_id',
            'response_code', 'response_body', 'error',
        ];
        sort($keys);
        return $keys;
    }

    private static function apiFailure(string $class, string $body): \Exception
    {
        return new $class(
            __('ECDP order sync failed'),
            [
                'reason' => 'api_transient',
                'order_id' => 101,
                'increment_id' => '000000101',
                'store_id' => 1,
                'response_code' => 500,
                'response_body' => $body,
            ]
        );
    }

    public function testPagesByAfterIdInIdOrder(): void
    {
        $this->givenQueue([self::orderRow(1), self::orderRow(2), self::orderRow(3)]);
        $this->resource->method('deleteIfVersion')->willReturn(true);
        $seen = [];

        $this->runner(2)->run(['order_sync'], $this->processor(function ($row) use (&$seen) {
            $seen[] = $row['id'];
            return 'sent_add';
        }), 5, 'order');

        $this->assertSame([1, 2, 3], $seen);
        $this->assertSame([0, 2, 3], array_map(function ($call) {
            return $call[1];
        }, $this->fetchCalls));
    }

    public function testRowNormalisation(): void
    {
        $this->givenQueue([[
            'id' => '7', 'task' => 'customer_update', 'object_id' => '55', 'attempts' => '1',
            'custom_data' => '{"consentsData":{"consents":{"1":"True"},"messageId":null}}',
            'store' => '2', 'version' => '4', 'force_send' => '1',
        ]]);
        $this->resource->method('deleteIfVersion')->willReturn(true);
        $received = null;

        $this->runner()->run(['customer_update'], $this->processor(function ($row) use (&$received) {
            $received = $row;
            return 'sent';
        }), 5, 'customer');

        $this->assertSame(7, $received['id']);
        $this->assertSame(55, $received['object_id']);
        $this->assertSame(1, $received['attempts']);
        $this->assertSame(2, $received['store']);
        $this->assertSame(4, $received['version']);
        $this->assertSame(1, $received['force_send']);
        $this->assertSame(['consentsData' => ['consents' => [1 => 'True'], 'messageId' => null]], $received['custom_data']);
    }

    public function testNullObjectIdStaysNull(): void
    {
        $row = self::orderRow(1);
        $row['object_id'] = null;
        $this->givenQueue([$row]);
        $this->resource->method('deleteIfVersion')->willReturn(true);
        $received = null;

        $this->runner()->run(['order_sync'], $this->processor(function ($row) use (&$received) {
            $received = $row;
            return 'sent';
        }), 5, 'order');

        $this->assertNull($received['object_id']);
    }

    public function testInvalidJsonIsOneErrorAndRowRemoved(): void
    {
        $this->givenQueue([self::orderRow(1, 0, 0, '{broken')]);
        $this->resource->expects($this->once())->method('deleteIfVersion')->with(1, 0)->willReturn(true);
        $this->resource->expects($this->never())->method('incrementAttemptsIfVersion');
        $processor = $this->createMock(TaskProcessorInterface::class);
        $processor->expects($this->never())->method('processTask');

        $this->runner()->run(['order_sync'], $processor, 5, 'order');

        $errors = $this->logsOf('error');
        $this->assertCount(1, $errors);
        $this->assertSame('payload_build_failed', $errors[0][2]['reason']);
    }

    public function testSuccessDeletesByVersion(): void
    {
        $this->givenQueue([self::orderRow(1, 0, 3)]);
        $this->resource->expects($this->once())->method('deleteIfVersion')->with(1, 3)->willReturn(true);

        $this->runner()->run(['order_sync'], $this->processor(function () {
            return 'sent_add';
        }), 5, 'order');

        $this->assertCount(0, $this->logsOf('error'));
        $this->assertCount(0, $this->logsOf('warning'));
    }

    public function testChangedDuringProcessingIsKeptWithoutError(): void
    {
        $this->givenQueue([self::orderRow(1)]);
        $this->resource->method('deleteIfVersion')->willReturn(false);
        $this->resource->expects($this->never())->method('incrementAttemptsIfVersion');

        $this->runner()->run(['order_sync'], $this->processor(function () {
            return 'sent_add';
        }), 5, 'order');

        $this->assertCount(0, $this->logsOf('error'));
        $this->assertCount(0, $this->logsOf('warning'));
        $this->assertCount(1, $this->logsOf('info'));
    }

    public function testTransientBelowMaxIncrementsAndWarnsWithFullContext(): void
    {
        $body = str_repeat('x', 200 * 1024);
        $this->givenQueue([self::orderRow(1, 1, 2)]);
        $this->resource->expects($this->once())->method('incrementAttemptsIfVersion')->with(1, 2)->willReturn(true);
        $this->resource->expects($this->never())->method('deleteIfVersion');

        $this->runner()->run(['order_sync'], $this->processor(function () use ($body) {
            throw self::apiFailure(TransientSyncException::class, $body);
        }), 5, 'order');

        $warnings = $this->logsOf('warning');
        $this->assertCount(1, $warnings);
        $this->assertCount(0, $this->logsOf('error'));
        $context = $warnings[0][2];
        $this->assertSame('retry', $context['marker']);
        $this->assertSame(self::orderKeys(), self::sortedKeys($context));
        $this->assertSame($body, $context['response_body']);
        $this->assertSame(2, $context['attempts']);
        $this->assertFalse(strpos($warnings[0][1], '[abandoned]'));
    }

    public function testTransientAtMaxIsExactlyOneAbandonedError(): void
    {
        $body = str_repeat('y', 200 * 1024);
        $this->givenQueue([self::orderRow(1, 4, 0)]);
        $this->resource->expects($this->never())->method('incrementAttemptsIfVersion');
        $this->resource->expects($this->once())->method('deleteIfVersion')->with(1, 0)->willReturn(true);

        $this->runner()->run(['order_sync'], $this->processor(function () use ($body) {
            throw self::apiFailure(TransientSyncException::class, $body);
        }), 5, 'order');

        $errors = $this->logsOf('error');
        $this->assertCount(1, $errors);
        $this->assertNotFalse(strpos($errors[0][1], '[abandoned]'));
        $context = $errors[0][2];
        $this->assertSame(self::orderKeys(), self::sortedKeys($context));
        $this->assertSame('abandoned', $context['marker']);
        $this->assertSame($body, $context['response_body']);
        $this->assertSame(500, $context['response_code']);
        $this->assertSame(5, $context['attempts']);
        $this->assertSame('000000101', $context['increment_id']);
    }

    public function testPermanentIsOneErrorWithoutIncrement(): void
    {
        $this->givenQueue([self::orderRow(1)]);
        $this->resource->expects($this->never())->method('incrementAttemptsIfVersion');
        $this->resource->expects($this->once())->method('deleteIfVersion')->willReturn(true);

        $this->runner()->run(['order_sync'], $this->processor(function () {
            throw self::apiFailure(PermanentSyncException::class, '{"error":"bad"}');
        }), 5, 'order');

        $this->assertCount(1, $this->logsOf('error'));
        $this->assertCount(0, $this->logsOf('warning'));
    }

    public function testSupersededOnAbandonIsWarningNotError(): void
    {
        $this->givenQueue([self::orderRow(1)]);
        $this->resource->method('deleteIfVersion')->willReturn(false);

        $this->runner()->run(['order_sync'], $this->processor(function () {
            throw self::apiFailure(PermanentSyncException::class, 'bad');
        }), 5, 'order');

        $this->assertCount(0, $this->logsOf('error'));
        $this->assertCount(1, $this->logsOf('warning'));
    }

    public function testTypeErrorIsHandledAndNextRowProcessed(): void
    {
        $this->givenQueue([self::orderRow(1), self::orderRow(2)]);
        $this->resource->method('incrementAttemptsIfVersion')->willReturn(true);
        $this->resource->method('deleteIfVersion')->willReturn(true);
        $seen = [];

        $this->runner()->run(['order_sync'], $this->processor(function ($row) use (&$seen) {
            $seen[] = $row['id'];
            if (1 === $row['id']) {
                throw new \TypeError('bad type');
            }
            return 'sent_add';
        }), 5, 'order');

        $this->assertSame([1, 2], $seen);
        $warnings = $this->logsOf('warning');
        $this->assertCount(1, $warnings);
        $this->assertSame('unexpected_error', $warnings[0][2]['reason']);
        $this->assertNotFalse(strpos($warnings[0][2]['error'], 'TypeError: bad type'));
        $this->assertSame(self::orderKeys(), self::sortedKeys($warnings[0][2]));
    }

    public function testBookkeepingFailureDoesNotStopTheRun(): void
    {
        $this->givenQueue([self::orderRow(1), self::orderRow(2)]);
        $this->resource->method('deleteIfVersion')->willReturnCallback(function ($id) {
            if (1 === $id) {
                throw new \RuntimeException('lock wait');
            }
            return true;
        });
        $seen = [];

        $this->runner()->run(['order_sync'], $this->processor(function ($row) use (&$seen) {
            $seen[] = $row['id'];
            return 'sent_add';
        }), 5, 'order');

        $this->assertSame([1, 2], $seen);
    }

    public function testMaxTasksPerRunIsRespected(): void
    {
        $rows = [];
        for ($i = 1; $i <= 10; $i++) {
            $rows[] = self::orderRow($i);
        }
        $this->givenQueue($rows);
        $this->resource->method('deleteIfVersion')->willReturn(true);
        $count = 0;

        $this->runner(3, 7)->run(['order_sync'], $this->processor(function () use (&$count) {
            $count++;
            return 'sent_add';
        }), 5, 'order');

        $this->assertSame(7, $count);
    }

    public function testCustomerContextCarriesCustomerId(): void
    {
        $this->givenQueue([[
            'id' => '1', 'task' => 'customer_update', 'object_id' => '55', 'attempts' => '0',
            'custom_data' => null, 'store' => '1', 'version' => '0', 'force_send' => '0',
        ]]);
        $this->resource->method('deleteIfVersion')->willReturn(true);

        $this->runner()->run(['customer_update'], $this->processor(function () {
            throw new PermanentSyncException(__('gone'), ['reason' => 'entity_missing']);
        }), 5, 'customer');

        $context = $this->logsOf('error')[0][2];
        $expected = [
            'marker', 'reason', 'task', 'task_id', 'attempts', 'customer_id', 'store_id', 'response_code',
            'response_body', 'error',
        ];
        sort($expected);
        $this->assertSame($expected, self::sortedKeys($context));
        $this->assertSame(55, $context['customer_id']);
    }

    public function testGuestContextCarriesGuestEmail(): void
    {
        $this->givenQueue([[
            'id' => '1', 'task' => 'guest_customer_update', 'object_id' => null, 'attempts' => '0',
            'custom_data' => '{"email":"g@example.test"}', 'store' => '1', 'version' => '0', 'force_send' => '0',
        ]]);
        $this->resource->method('deleteIfVersion')->willReturn(true);

        $this->runner()->run(['guest_customer_update'], $this->processor(function () {
            throw new PermanentSyncException(__('bad'), ['reason' => 'api_permanent']);
        }), 5, 'customer');

        $context = $this->logsOf('error')[0][2];
        $this->assertSame('g@example.test', $context['guest_email']);
        $this->assertArrayNotHasKey('customer_id', $context);
    }
}
