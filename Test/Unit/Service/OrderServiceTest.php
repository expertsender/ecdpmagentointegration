<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Test\Unit\Service;

use ExpertSender\Ecdp\Exception\PermanentSyncException;
use ExpertSender\Ecdp\Exception\SyncException;
use ExpertSender\Ecdp\Exception\TransientSyncException;
use ExpertSender\Ecdp\Exception\TransportException;
use ExpertSender\Ecdp\Model\Api\ApiResponse;
use ExpertSender\Ecdp\Model\Api\Dto\Order as OrderDto;
use ExpertSender\Ecdp\Model\Api\OrderApi;
use ExpertSender\Ecdp\Model\Config;
use ExpertSender\Ecdp\Model\ResourceModel\OrderSyncHash;
use ExpertSender\Ecdp\Service\DataConverter;
use ExpertSender\Ecdp\Service\OrderPayloadBuilder;
use ExpertSender\Ecdp\Service\OrderService;
use ExpertSender\Ecdp\Service\Queue\FailureClassifier;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class OrderServiceTest extends TestCase
{
    private const EXISTS = '{"errors":[{"message":"Order with this identifier already exists"}]}';
    private const DATA = ['id' => '000000005', 'status' => 'paid'];
    private const HASH = 'current-hash';

    /** @var \PHPUnit\Framework\MockObject\MockObject */
    private $orderApi;
    /** @var \PHPUnit\Framework\MockObject\MockObject */
    private $dataConverter;
    /** @var \PHPUnit\Framework\MockObject\MockObject */
    private $orderRepository;
    /** @var \PHPUnit\Framework\MockObject\MockObject */
    private $payloadBuilder;
    /** @var \PHPUnit\Framework\MockObject\MockObject */
    private $hashResource;
    /** @var \PHPUnit\Framework\MockObject\MockObject */
    private $logger;
    /** @var string[] */
    private $postedModes = [];
    /** @var \ExpertSender\Ecdp\Service\OrderService */
    private $service;

    protected function setUp(): void
    {
        $this->postedModes = [];
        $this->orderApi = $this->createMock(OrderApi::class);
        $this->dataConverter = $this->createMock(DataConverter::class);
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->payloadBuilder = $this->createMock(OrderPayloadBuilder::class);
        $this->hashResource = $this->createMock(OrderSyncHash::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $config = $this->createMock(Config::class);
        $config->method('getApiKey')->willReturn('secret-key');

        $order = $this->createMock(Order::class);
        $order->method('getStoreId')->willReturn(1);
        $order->method('getIncrementId')->willReturn('000000005');
        $order->method('getStatus')->willReturn('processing');
        $this->orderRepository->method('get')->willReturn($order);

        $this->payloadBuilder->method('build')->willReturn(self::DATA);
        $this->payloadBuilder->method('hash')->willReturn(self::HASH);
        $this->dataConverter->method('orderToDto')->willReturn(new OrderDto());

        $this->service = new OrderService(
            $this->orderApi,
            $this->dataConverter,
            $this->orderRepository,
            $this->payloadBuilder,
            $this->hashResource,
            new FailureClassifier(),
            $this->logger,
            $config
        );
    }

    private static function row(bool $force = false): array
    {
        return [
            'id' => 1, 'task' => 'order_sync', 'object_id' => 5, 'attempts' => 0, 'version' => 0, 'store' => 1,
            'force_send' => $force ? 1 : 0, 'custom_data' => null,
        ];
    }

    private function mapped(bool $mapped = true): void
    {
        $this->dataConverter->method('getEcdpOrderStatus')->willReturn($mapped ? 'paid' : null);
    }

    private function storedHash(?string $hash): void
    {
        $this->hashResource->method('getHash')->with(5)->willReturn($hash);
    }

    /**
     * @param \ExpertSender\Ecdp\Model\Api\ApiResponse[]|\Throwable[] $responses in call order
     */
    private function responses(array $responses): void
    {
        $modes = &$this->postedModes;
        $this->orderApi->method('postOrderData')->willReturnCallback(
            function ($data, $mode, $storeId) use (&$modes, &$responses) {
                $modes[] = $mode;
                $this->assertSame(self::DATA, $data);
                $this->assertSame(1, $storeId);
                $next = array_shift($responses);
                if ($next instanceof \Throwable) {
                    throw $next;
                }
                return $next;
            }
        );
    }

    public function testNoHashAdd201StoresHash(): void
    {
        $this->mapped();
        $this->storedHash(null);
        $this->responses([new ApiResponse(201, '')]);
        $this->hashResource->expects($this->once())->method('saveHash')->with(5, 1, self::HASH);

        $this->assertSame('sent_add', $this->service->processTask(self::row()));
        $this->assertSame(['Add'], $this->postedModes);
    }

    public function testMappingResolvedOnceAndPassedToDtoBuild(): void
    {
        $converter = $this->createMock(DataConverter::class);
        $converter->expects($this->once())->method('getEcdpOrderStatus')->willReturn('paid');
        $converter->expects($this->once())->method('orderToDto')
            ->with($this->anything(), $this->identicalTo('paid'))
            ->willReturn(new OrderDto());
        $service = new OrderService(
            $this->orderApi,
            $converter,
            $this->orderRepository,
            $this->payloadBuilder,
            $this->hashResource,
            new FailureClassifier(),
            $this->logger,
            $this->createMock(Config::class)
        );
        $this->storedHash(self::HASH);

        $this->assertSame('skipped_unchanged', $service->processTask(self::row()));
    }

    public function testNoHashAlreadyExistsThenAddOrReplace201(): void
    {
        $this->mapped();
        $this->storedHash(null);
        $this->responses([new ApiResponse(400, self::EXISTS), new ApiResponse(201, '')]);
        $this->hashResource->expects($this->once())->method('saveHash')->with(5, 1, self::HASH);
        $this->logger->expects($this->once())->method('info');
        $this->logger->expects($this->never())->method('warning');
        $this->logger->expects($this->never())->method('error');

        $this->assertSame('sent_add_or_replace', $this->service->processTask(self::row()));
        $this->assertSame(['Add', 'AddOrReplace'], $this->postedModes);
    }

    public function testAlreadyExistsThenAddOrReplace400IsPermanent(): void
    {
        $this->mapped();
        $this->storedHash(null);
        $this->responses([new ApiResponse(400, self::EXISTS), new ApiResponse(400, '{"errors":["bad"]}')]);
        $this->hashResource->expects($this->never())->method('saveHash');

        try {
            $this->service->processTask(self::row());
            $this->fail('PermanentSyncException expected');
        } catch (PermanentSyncException $ex) {
            $this->assertSame(400, $ex->getContext()['response_code']);
            $this->assertSame('{"errors":["bad"]}', $ex->getContext()['response_body']);
        }
        $this->assertSame(['Add', 'AddOrReplace'], $this->postedModes);
    }

    public function testEqualHashMakesNoRequest(): void
    {
        $this->mapped();
        $this->storedHash(self::HASH);
        $this->orderApi->expects($this->never())->method('postOrderData');
        $this->hashResource->expects($this->never())->method('saveHash');

        $this->assertSame('skipped_unchanged', $this->service->processTask(self::row()));
    }

    public function testDifferentHashSendsAddOrReplace(): void
    {
        $this->mapped();
        $this->storedHash('old-hash');
        $this->responses([new ApiResponse(201, '')]);
        $this->hashResource->expects($this->once())->method('saveHash');

        $this->assertSame('sent_add_or_replace', $this->service->processTask(self::row()));
        $this->assertSame(['AddOrReplace'], $this->postedModes);
    }

    public function testForcedWithEqualHashSendsAddOrReplace(): void
    {
        $this->mapped();
        $this->storedHash(self::HASH);
        $this->responses([new ApiResponse(201, '')]);

        $this->assertSame('sent_add_or_replace', $this->service->processTask(self::row(true)));
        $this->assertSame(['AddOrReplace'], $this->postedModes);
    }

    public function testForcedWithoutHashSendsAddOrReplace(): void
    {
        $this->mapped();
        $this->storedHash(null);
        $this->responses([new ApiResponse(201, '')]);

        $this->service->processTask(self::row(true));
        $this->assertSame(['AddOrReplace'], $this->postedModes);
    }

    public function testUnmappedStatusIsPermanentWithoutBuildOrRequest(): void
    {
        $this->mapped(false);
        $this->dataConverter->expects($this->never())->method('orderToDto');
        $this->payloadBuilder->expects($this->never())->method('build');
        $this->orderApi->expects($this->never())->method('postOrderData');

        try {
            $this->service->processTask(self::row());
            $this->fail('PermanentSyncException expected');
        } catch (PermanentSyncException $ex) {
            $context = $ex->getContext();
            $keys = array_keys($context);
            sort($keys);
            $this->assertSame(['increment_id', 'magento_status', 'order_id', 'reason', 'store_id', 'task'], $keys);
            $this->assertSame('missing_status_mapping', $context['reason']);
            $this->assertSame(5, $context['order_id']);
            $this->assertSame('000000005', $context['increment_id']);
            $this->assertSame(1, $context['store_id']);
            $this->assertSame('processing', $context['magento_status']);
            $this->assertSame('order_sync', $context['task']);
        }
    }

    public function testMissingOrderIsPermanentAndDropsHash(): void
    {
        $repository = $this->createMock(OrderRepositoryInterface::class);
        $repository->method('get')->willThrowException(new NoSuchEntityException(__('nope')));
        $this->hashResource->expects($this->once())->method('deleteHash')->with(5);
        $service = new OrderService(
            $this->orderApi,
            $this->dataConverter,
            $repository,
            $this->payloadBuilder,
            $this->hashResource,
            new FailureClassifier(),
            $this->logger,
            $this->createMock(Config::class)
        );

        try {
            $service->processTask(self::row());
            $this->fail('PermanentSyncException expected');
        } catch (PermanentSyncException $ex) {
            $this->assertSame(SyncException::REASON_ENTITY_MISSING, $ex->getReason());
        }
    }

    public function testBuildFailureIsPermanent(): void
    {
        $this->mapped();
        $converter = $this->createMock(DataConverter::class);
        $converter->method('getEcdpOrderStatus')->willReturn('paid');
        // willReturnCallback: PHPUnit 6 willThrowException() accepts only \Exception, not \Error.
        $converter->method('orderToDto')->willReturnCallback(function () {
            throw new \TypeError('null given');
        });
        $service = new OrderService(
            $this->orderApi,
            $converter,
            $this->orderRepository,
            $this->payloadBuilder,
            $this->hashResource,
            new FailureClassifier(),
            $this->logger,
            $this->createMock(Config::class)
        );
        $this->orderApi->expects($this->never())->method('postOrderData');

        try {
            $service->processTask(self::row());
            $this->fail('PermanentSyncException expected');
        } catch (PermanentSyncException $ex) {
            $this->assertSame(SyncException::REASON_PAYLOAD_BUILD_FAILED, $ex->getReason());
            $this->assertNotFalse(strpos($ex->getContext()['error'], 'null given'));
        }
    }

    public function testDeletedStoreIsPermanentPayloadBuildFailure(): void
    {
        $this->mapped();
        $converter = $this->createMock(DataConverter::class);
        $converter->method('getEcdpOrderStatus')->willReturn('paid');
        $converter->method('orderToDto')->willThrowException(new NoSuchEntityException(__('Requested store is not found')));
        $service = new OrderService(
            $this->orderApi,
            $converter,
            $this->orderRepository,
            $this->payloadBuilder,
            $this->hashResource,
            new FailureClassifier(),
            $this->logger,
            $this->createMock(Config::class)
        );
        $this->orderApi->expects($this->never())->method('postOrderData');
        $this->hashResource->expects($this->never())->method('saveHash');

        try {
            $service->processTask(self::row());
            $this->fail('PermanentSyncException expected');
        } catch (PermanentSyncException $ex) {
            $context = $ex->getContext();
            $this->assertSame(SyncException::REASON_PAYLOAD_BUILD_FAILED, $ex->getReason());
            $this->assertSame(1, $context['store_id']);
            $this->assertSame('000000005', $context['increment_id']);
            $this->assertNotFalse(strpos($context['error'], 'Requested store is not found'));
        }
    }

    public function testTransportErrorIsTransient(): void
    {
        $this->mapped();
        $this->storedHash(null);
        $this->responses([new TransportException(__('timeout'), ['reason' => 'transport_error', 'error' => 'timeout'])]);

        try {
            $this->service->processTask(self::row());
            $this->fail('TransientSyncException expected');
        } catch (TransientSyncException $ex) {
            $this->assertSame(SyncException::REASON_TRANSPORT_ERROR, $ex->getReason());
            $this->assertSame('timeout', $ex->getContext()['error']);
        }
    }

    /**
     * @dataProvider failureProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('failureProvider')]
    public function testApiFailureClassification(int $code, string $expectedClass, string $reason): void
    {
        $body = str_repeat('{"detail":"z"}', 5000);
        $this->mapped();
        $this->storedHash('old');
        $this->responses([new ApiResponse($code, $body)]);
        $this->hashResource->expects($this->never())->method('saveHash');

        try {
            $this->service->processTask(self::row());
            $this->fail('SyncException expected');
        } catch (SyncException $ex) {
            $this->assertInstanceOf($expectedClass, $ex);
            $this->assertSame($reason, $ex->getReason());
            $this->assertSame($code, $ex->getContext()['response_code']);
            $this->assertSame($body, $ex->getContext()['response_body']);
        }
    }

    public static function failureProvider(): array
    {
        return [
            '400' => [400, PermanentSyncException::class, 'api_permanent'],
            '413' => [413, PermanentSyncException::class, 'api_permanent'],
            '401' => [401, TransientSyncException::class, 'api_transient'],
            '429' => [429, TransientSyncException::class, 'api_transient'],
            '500' => [500, TransientSyncException::class, 'api_transient'],
            '200' => [200, TransientSyncException::class, 'api_transient'],
        ];
    }
}
