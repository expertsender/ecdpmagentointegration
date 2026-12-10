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
use ExpertSender\Ecdp\Model\Api\CustomerApi;
use ExpertSender\Ecdp\Model\Api\Dto\Customer as CustomerDto;
use ExpertSender\Ecdp\Service\CustomerService;
use ExpertSender\Ecdp\Service\DataConverter;
use ExpertSender\Ecdp\Service\Queue\FailureClassifier;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Serialize\SerializerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class CustomerServiceTest extends TestCase
{
    private const EXISTS = '{"errors":[{"message":"Customer with this identifier already exists"}]}';

    /** @var \PHPUnit\Framework\MockObject\MockObject */
    private $customerApi;
    /** @var \PHPUnit\Framework\MockObject\MockObject */
    private $dataConverter;
    /** @var \PHPUnit\Framework\MockObject\MockObject */
    private $repository;
    /** @var \PHPUnit\Framework\MockObject\MockObject */
    private $logger;
    /** @var \ExpertSender\Ecdp\Model\Api\Dto\Customer */
    private $dto;
    /** @var array[] [method, dto] */
    private $calls = [];
    /** @var \ExpertSender\Ecdp\Service\CustomerService */
    private $service;

    protected function setUp(): void
    {
        $this->calls = [];
        $this->customerApi = $this->createMock(CustomerApi::class);
        $this->dataConverter = $this->createMock(DataConverter::class);
        $this->repository = $this->createMock(CustomerRepositoryInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->dto = (new CustomerDto())->setEmail('c@example.test')->setMagentoStoreId(2);
        $this->dataConverter->method('customerToDto')->willReturn($this->dto);

        $this->service = new CustomerService(
            $this->customerApi,
            $this->dataConverter,
            $this->repository,
            $this->createMock(SerializerInterface::class),
            new FailureClassifier(),
            $this->logger
        );
    }

    private function customerExists(): void
    {
        $this->repository->method('getById')->willReturn($this->createMock(CustomerInterface::class));
    }

    /**
     * @param array $responses method => list of ApiResponse|\Throwable
     */
    private function responses(array $responses): void
    {
        $calls = &$this->calls;
        $queues = $responses;
        foreach (array_keys($responses) as $method) {
            $this->customerApi->method($method)->willReturnCallback(
                function ($dto) use (&$calls, &$queues, $method) {
                    $calls[] = [$method, $dto];
                    $next = array_shift($queues[$method]);
                    if ($next instanceof \Throwable) {
                        throw $next;
                    }
                    return $next;
                }
            );
        }
    }

    private static function sortedKeys(array $context): array
    {
        $keys = array_keys($context);
        sort($keys);
        return $keys;
    }

    public function testAdd201(): void
    {
        $this->customerExists();
        $this->responses(['addCustomer' => [new ApiResponse(201, '')]]);

        $this->assertTrue($this->service->sendNewCustomer(5));
        $this->assertSame(['addCustomer'], array_column($this->calls, 0));
    }

    public function testAddAlreadyExistsUpgradesToAddOrUpdateWithSameDto(): void
    {
        $this->customerExists();
        $this->responses([
            'addCustomer' => [new ApiResponse(400, self::EXISTS)],
            'updateCustomer' => [new ApiResponse(201, '')],
        ]);
        $this->logger->expects($this->once())->method('info');
        $this->logger->expects($this->never())->method('warning');
        $this->logger->expects($this->never())->method('error');

        $this->assertTrue($this->service->sendNewCustomer(5, ['consentsData' => ['consents' => [1 => 'True']]]));

        $this->assertSame(['addCustomer', 'updateCustomer'], array_column($this->calls, 0));
        $this->assertSame($this->calls[0][1], $this->calls[1][1]);
        $this->assertSame($this->dto, $this->calls[1][1]);
    }

    public function testAddExistsThenAddOrUpdate400IsPermanent(): void
    {
        $this->customerExists();
        $this->responses([
            'addCustomer' => [new ApiResponse(400, self::EXISTS)],
            'updateCustomer' => [new ApiResponse(400, self::EXISTS)],
        ]);

        try {
            $this->service->sendNewCustomer(5);
            $this->fail('PermanentSyncException expected');
        } catch (PermanentSyncException $ex) {
            $this->assertSame('api_permanent', $ex->getReason());
            $this->assertSame(self::EXISTS, $ex->getContext()['response_body']);
        }
    }

    /**
     * @dataProvider failureProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('failureProvider')]
    public function testUpdateFailureClassification(int $code, string $class, string $reason): void
    {
        $body = str_repeat('{"e":"long"}', 4000);
        $this->customerExists();
        $this->responses(['updateCustomer' => [new ApiResponse($code, $body)]]);

        try {
            $this->service->sendCustomerUpdate(5);
            $this->fail('SyncException expected');
        } catch (SyncException $ex) {
            $this->assertInstanceOf($class, $ex);
            $context = $ex->getContext();
            $this->assertSame($reason, $context['reason']);
            $this->assertSame(
                ['customer_id', 'reason', 'response_body', 'response_code', 'store_id', 'task'],
                self::sortedKeys($context)
            );
            $this->assertSame(5, $context['customer_id']);
            $this->assertSame(2, $context['store_id']);
            $this->assertSame('customer_update', $context['task']);
            $this->assertSame($code, $context['response_code']);
            $this->assertSame($body, $context['response_body']);
        }
    }

    public static function failureProvider(): array
    {
        return [
            '400' => [400, PermanentSyncException::class, 'api_permanent'],
            '413' => [413, PermanentSyncException::class, 'api_permanent'],
            '500' => [500, TransientSyncException::class, 'api_transient'],
            '429' => [429, TransientSyncException::class, 'api_transient'],
            '401' => [401, TransientSyncException::class, 'api_transient'],
        ];
    }

    public function testUpdateAlreadyExistsOnAddOrUpdateIsPermanent(): void
    {
        $this->customerExists();
        $this->responses(['updateCustomer' => [new ApiResponse(400, self::EXISTS)]]);

        $this->expectException(PermanentSyncException::class);
        $this->service->sendCustomerUpdate(5);
    }

    public function testMissingCustomerIsPermanentEntityMissing(): void
    {
        $this->repository->method('getById')->willThrowException(new NoSuchEntityException(__('gone')));
        $this->customerApi->expects($this->never())->method('updateCustomer');

        try {
            $this->service->sendCustomerUpdate(5);
            $this->fail('PermanentSyncException expected');
        } catch (PermanentSyncException $ex) {
            $this->assertSame('entity_missing', $ex->getReason());
            $this->assertSame(5, $ex->getContext()['customer_id']);
        }
    }

    public function testTransportErrorIsTransient(): void
    {
        $this->customerExists();
        $this->responses(['updateCustomer' => [new TransportException(__('timeout'), ['error' => 'timeout'])]]);

        try {
            $this->service->sendCustomerUpdate(5);
            $this->fail('TransientSyncException expected');
        } catch (TransientSyncException $ex) {
            $this->assertSame('transport_error', $ex->getReason());
        }
    }

    public function testGuestFallsBackToGuestDtoAndCarriesGuestEmail(): void
    {
        $this->repository->method('get')->willThrowException(new NoSuchEntityException(__('no account')));
        $guestDto = (new CustomerDto())->setEmail('g@example.test')->setMagentoStoreId(3);
        $this->dataConverter->expects($this->once())->method('guestCustomerToDto')
            ->with(['email' => 'g@example.test'], 3)->willReturn($guestDto);
        $this->responses(['updateCustomer' => [new ApiResponse(500, 'down')]]);

        try {
            $this->service->sendGuestCustomerUpdate(['email' => 'g@example.test'], 3);
            $this->fail('TransientSyncException expected');
        } catch (TransientSyncException $ex) {
            $context = $ex->getContext();
            $this->assertSame(
                ['guest_email', 'reason', 'response_body', 'response_code', 'store_id', 'task'],
                self::sortedKeys($context)
            );
            $this->assertSame('g@example.test', $context['guest_email']);
        }
        $this->assertSame($guestDto, $this->calls[0][1]);
    }

    public function testProcessTaskDispatchesByType(): void
    {
        $this->customerExists();
        $this->responses([
            'addCustomer' => [new ApiResponse(201, '')],
            'updateCustomer' => [new ApiResponse(201, ''), new ApiResponse(201, '')],
        ]);
        $this->repository->method('get')->willThrowException(new NoSuchEntityException(__('guest')));
        $this->dataConverter->method('guestCustomerToDto')->willReturn($this->dto);
        $row = ['id' => 1, 'object_id' => 5, 'store' => 1, 'custom_data' => null, 'attempts' => 0, 'version' => 0];

        $this->service->processTask(['task' => 'customer_add'] + $row);
        $this->service->processTask(['task' => 'customer_update'] + $row);
        $this->service->processTask(
            ['task' => 'guest_customer_update', 'object_id' => null, 'custom_data' => ['email' => 'g@x.test']] + $row
        );

        $this->assertSame(['addCustomer', 'updateCustomer', 'updateCustomer'], array_column($this->calls, 0));
    }
}
