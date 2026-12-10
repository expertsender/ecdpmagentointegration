<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Service;

use ExpertSender\Ecdp\Api\Data\TaskInterface;
use ExpertSender\Ecdp\Exception\EESException;
use ExpertSender\Ecdp\Exception\PermanentSyncException;
use ExpertSender\Ecdp\Exception\SyncException;
use ExpertSender\Ecdp\Exception\TransientSyncException;
use ExpertSender\Ecdp\Exception\TransportException;
use ExpertSender\Ecdp\Model\Api\ApiResponse;
use ExpertSender\Ecdp\Model\Api\CustomerApi;
use ExpertSender\Ecdp\Model\Api\Dto\Customer;
use ExpertSender\Ecdp\Model\Api\Dto\Customer\Consent;
use ExpertSender\Ecdp\Model\Api\Dto\Customer\ConsentsData;
use ExpertSender\Ecdp\Service\DataConverter;
use ExpertSender\Ecdp\Service\Queue\FailureClassifier;
use ExpertSender\Ecdp\Service\Queue\TaskProcessorInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Serialize\SerializerInterface;
use Psr\Log\LoggerInterface;

/**
 * Processes customer and guest customer tasks (plan D13).
 */
class CustomerService implements TaskProcessorInterface
{
    /**
     * @var \ExpertSender\Ecdp\Model\Api\CustomerApi
     */
    protected $customerApi;

    /**
     * @var \ExpertSender\Ecdp\Service\DataConverter
     */
    protected $dataConverter;

    /**
     * @var \Magento\Customer\Api\CustomerRepositoryInterface
     */
    protected $customerRepository;

    /**
     * @var \Magento\Framework\Serialize\SerializerInterface
     */
    protected $serializer;

    /**
     * @var \ExpertSender\Ecdp\Service\Queue\FailureClassifier
     */
    protected $classifier;

    /**
     * @var \Psr\Log\LoggerInterface
     */
    protected $logger;

    /**
     * @param \ExpertSender\Ecdp\Model\Api\CustomerApi $customerApi
     * @param \ExpertSender\Ecdp\Service\DataConverter $dataConverter
     * @param \Magento\Customer\Api\CustomerRepositoryInterface $customerRepository
     * @param \Magento\Framework\Serialize\SerializerInterface $serializer
     * @param \ExpertSender\Ecdp\Service\Queue\FailureClassifier $classifier
     * @param \Psr\Log\LoggerInterface $logger
     */
    public function __construct(
        CustomerApi $customerApi,
        DataConverter $dataConverter,
        CustomerRepositoryInterface $customerRepository,
        SerializerInterface $serializer,
        FailureClassifier $classifier,
        LoggerInterface $logger
    ) {
        $this->customerApi = $customerApi;
        $this->dataConverter = $dataConverter;
        $this->customerRepository = $customerRepository;
        $this->serializer = $serializer;
        $this->classifier = $classifier;
        $this->logger = $logger;
    }

    /**
     * {@inheritdoc}
     */
    public function processTask(array $taskRow): string
    {
        $task = isset($taskRow[TaskInterface::TASK]) ? $taskRow[TaskInterface::TASK] : null;
        $customData = isset($taskRow[TaskInterface::CUSTOM_DATA]) ? $taskRow[TaskInterface::CUSTOM_DATA] : null;

        if (TaskInterface::TASK_CUSTOMER_ADD === $task) {
            $this->sendNewCustomer((int) $taskRow[TaskInterface::OBJECT_ID], $customData);
        } elseif (TaskInterface::TASK_CUSTOMER_UPDATE === $task) {
            $this->sendCustomerUpdate((int) $taskRow[TaskInterface::OBJECT_ID], $customData);
        } elseif (TaskInterface::TASK_GUEST_CUSTOMER_UPDATE === $task) {
            $this->sendGuestCustomerUpdate((array) $customData, (int) $taskRow[TaskInterface::STORE]);
        } else {
            throw new PermanentSyncException(
                __('Unknown customer task type "%1"', (string) $task),
                ['reason' => SyncException::REASON_PAYLOAD_BUILD_FAILED, 'task' => $task]
            );
        }

        return self::OUTCOME_SENT;
    }

    /**
     * Mode Add; an "already exists" answer is upgraded to AddOrUpdate in the same call (FR-026).
     *
     * @param int $customerId
     * @param array|null $customData
     * @return bool
     * @throws \ExpertSender\Ecdp\Exception\SyncException
     */
    public function sendNewCustomer(
        int $customerId,
        ?array $customData = null
    ) {
        $context = ['task' => TaskInterface::TASK_CUSTOMER_ADD, 'customer_id' => $customerId];
        $customerDto = $this->getCustomerDto($customerId, $customData, $context);
        $context['store_id'] = (int) $customerDto->getMagentoStoreId();

        $mode = CustomerApi::CUSTOMER_MODE_ADD;
        $response = $this->send(function () use ($customerDto) {
            return $this->customerApi->addCustomer($customerDto);
        }, $context);
        $class = $this->classify($response, $mode);

        if (FailureClassifier::ALREADY_EXISTS === $class) {
            $this->logger->info(
                sprintf('ExpertSender ECDP customer %d already exists in ECDP, sending AddOrUpdate', $customerId),
                $context + ['response_code' => $response->getResponseCode(), 'response_body' => $response->getData()]
            );
            // Same DTO instance: identical customer data and consents.
            $mode = CustomerApi::CUSTOMER_MODE_ADD_OR_UPDATE;
            $response = $this->send(function () use ($customerDto) {
                return $this->customerApi->updateCustomer($customerDto);
            }, $context);
            $class = $this->classify($response, $mode);
        }

        return $this->handleResult($class, $response, $context);
    }

    /**
     * @param int $customerId
     * @param array|null $customData
     * @return bool
     * @throws \ExpertSender\Ecdp\Exception\SyncException
     */
    public function sendCustomerUpdate(
        int $customerId,
        ?array $customData = null
    ) {
        $context = ['task' => TaskInterface::TASK_CUSTOMER_UPDATE, 'customer_id' => $customerId];
        $customerDto = $this->getCustomerDto($customerId, $customData, $context);
        $context['store_id'] = (int) $customerDto->getMagentoStoreId();

        $response = $this->send(function () use ($customerDto) {
            return $this->customerApi->updateCustomer($customerDto);
        }, $context);

        return $this->handleResult(
            $this->classify($response, CustomerApi::CUSTOMER_MODE_ADD_OR_UPDATE),
            $response,
            $context
        );
    }

    /**
     * @param array $customData
     * @param int $storeId
     * @return bool
     * @throws \ExpertSender\Ecdp\Exception\SyncException
     */
    public function sendGuestCustomerUpdate(array $customData, int $storeId)
    {
        $email = isset($customData['email']) ? (string) $customData['email'] : '';
        $context = [
            'task' => TaskInterface::TASK_GUEST_CUSTOMER_UPDATE,
            'guest_email' => '' === $email ? null : $email,
            'store_id' => $storeId
        ];

        if ('' === $email) {
            throw new PermanentSyncException(
                __('Guest customer task has no email'),
                $context + ['reason' => SyncException::REASON_PAYLOAD_BUILD_FAILED]
            );
        }

        try {
            $customer = $this->customerRepository->get($email);
            $customerDto = $this->getCustomerDto((int) $customer->getId(), $customData, $context);
        } catch (NoSuchEntityException $ex) {
            $customerDto = $this->buildDto(function () use ($customData, $storeId) {
                return $this->dataConverter->guestCustomerToDto($customData, $storeId);
            }, $context);
        }

        $response = $this->send(function () use ($customerDto) {
            return $this->customerApi->updateCustomer($customerDto);
        }, $context);

        return $this->handleResult(
            $this->classify($response, CustomerApi::CUSTOMER_MODE_ADD_OR_UPDATE),
            $response,
            $context
        );
    }

    /**
     * @param string $email
     * @param int $storeId
     * @return \ExpertSender\Ecdp\Model\Api\Dto\Customer
     * @throws \ExpertSender\Ecdp\Exception\EESException
     */
    public function getCustomer(string $email, int $storeId)
    {
        $response = $this->customerApi->getCustomer($email, $storeId);

        if (CustomerApi::HTTP_SUCCESS !== $response->getResponseCode()) {
            throw new EESException(__('Customer fetch error | ' . $response->getData()));
        }

        return $this->getCustomerFromResponse($response);
    }

    /**
     * @param int $customerId
     * @param array|null $customData
     * @param array $context
     * @return \ExpertSender\Ecdp\Model\Api\Dto\Customer
     * @throws \ExpertSender\Ecdp\Exception\PermanentSyncException
     */
    protected function getCustomerDto(
        int $customerId,
        ?array $customData = null,
        array $context = []
    ) {
        try {
            $customer = $this->customerRepository->getById($customerId);
        } catch (NoSuchEntityException $ex) {
            throw new PermanentSyncException(
                __('Customer %1 no longer exists', $customerId),
                $context + ['reason' => SyncException::REASON_ENTITY_MISSING],
                $ex
            );
        }

        return $this->buildDto(function () use ($customer, $customData) {
            return $this->dataConverter->customerToDto($customer, $customData);
        }, $context);
    }

    /**
     * @param callable $build
     * @param array $context
     * @return \ExpertSender\Ecdp\Model\Api\Dto\Customer
     * @throws \ExpertSender\Ecdp\Exception\PermanentSyncException
     */
    protected function buildDto(callable $build, array $context)
    {
        try {
            return $build();
        } catch (SyncException $ex) {
            throw $ex;
        } catch (\Throwable $ex) {
            throw new PermanentSyncException(
                __('Customer payload build failed: %1', $ex->getMessage()),
                $context + [
                    'reason' => SyncException::REASON_PAYLOAD_BUILD_FAILED,
                    'error' => get_class($ex) . ': ' . $ex->getMessage()
                ],
                $ex instanceof \Exception ? $ex : null
            );
        }
    }

    /**
     * @param callable $request
     * @param array $context
     * @return \ExpertSender\Ecdp\Model\Api\ApiResponse
     * @throws \ExpertSender\Ecdp\Exception\TransientSyncException
     */
    protected function send(callable $request, array $context): ApiResponse
    {
        try {
            return $request();
        } catch (TransportException $ex) {
            throw new TransientSyncException(
                __('ECDP customer request failed: %1', $ex->getMessage()),
                $context + $ex->getContext() + ['reason' => SyncException::REASON_TRANSPORT_ERROR],
                $ex
            );
        }
    }

    /**
     * @param \ExpertSender\Ecdp\Model\Api\ApiResponse $response
     * @param string $mode
     * @return string
     */
    protected function classify(ApiResponse $response, string $mode): string
    {
        return $this->classifier->classify((int) $response->getResponseCode(), (string) $response->getData(), $mode);
    }

    /**
     * @param string $class
     * @param \ExpertSender\Ecdp\Model\Api\ApiResponse $response
     * @param array $context
     * @return bool
     * @throws \ExpertSender\Ecdp\Exception\SyncException
     */
    protected function handleResult(string $class, ApiResponse $response, array $context): bool
    {
        if (FailureClassifier::SUCCESS === $class) {
            return true;
        }

        $context += [
            'response_code' => $response->getResponseCode(),
            'response_body' => $response->getData()
        ];

        if (FailureClassifier::PERMANENT === $class) {
            throw new PermanentSyncException(
                __('ECDP rejected customer data (HTTP %1)', $response->getResponseCode()),
                $context + ['reason' => SyncException::REASON_API_PERMANENT]
            );
        }

        throw new TransientSyncException(
            __('ECDP customer sync failed (HTTP %1)', $response->getResponseCode()),
            $context + ['reason' => SyncException::REASON_API_TRANSIENT]
        );
    }

    /**
     * @param \ExpertSender\Ecdp\Model\Api\ApiResponse $response
     * @return \ExpertSender\Ecdp\Model\Api\Dto\Customer
     */
    protected function getCustomerFromResponse(ApiResponse $response)
    {
        $data = $this->serializer->unserialize($response->getData());
        $data = $data['data'];
        $customerDto = new Customer();
        $customerDto->setEmail($data['email']);
        $consentsData = new ConsentsData();

        if (isset($data['consentsData'])) {
            $consentDtoArr = [];

            foreach ($data['consentsData']['consents'] as $consent) {
                $consentDtoArr[] = new Consent($consent['id'], $consent['value']);
            }

            $consentsData->setConsents($consentDtoArr);
        }

        return $customerDto->setConsentsData($consentsData);
    }
}
