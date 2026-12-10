<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Service;

use ExpertSender\Ecdp\Api\Data\TaskInterface;
use ExpertSender\Ecdp\Exception\PermanentSyncException;
use ExpertSender\Ecdp\Exception\SyncException;
use ExpertSender\Ecdp\Exception\TransientSyncException;
use ExpertSender\Ecdp\Exception\TransportException;
use ExpertSender\Ecdp\Model\Api\ApiResponse;
use ExpertSender\Ecdp\Model\Api\EcdpApi;
use ExpertSender\Ecdp\Model\Api\OrderApi;
use ExpertSender\Ecdp\Model\Config;
use ExpertSender\Ecdp\Model\ResourceModel\OrderSyncHash;
use ExpertSender\Ecdp\Service\Queue\FailureClassifier;
use ExpertSender\Ecdp\Service\Queue\TaskProcessorInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Processes `order_sync` tasks (plan D11, FR-012 decision table).
 */
class OrderService implements TaskProcessorInterface
{
    /**
     * @var \ExpertSender\Ecdp\Model\Api\OrderApi
     */
    protected $orderApi;

    /**
     * @var \ExpertSender\Ecdp\Service\DataConverter
     */
    protected $dataConverter;

    /**
     * @var \Magento\Sales\Api\OrderRepositoryInterface
     */
    protected $orderRepository;

    /**
     * @var \ExpertSender\Ecdp\Service\OrderPayloadBuilder
     */
    protected $payloadBuilder;

    /**
     * @var \ExpertSender\Ecdp\Model\ResourceModel\OrderSyncHash
     */
    protected $hashResource;

    /**
     * @var \ExpertSender\Ecdp\Service\Queue\FailureClassifier
     */
    protected $classifier;

    /**
     * @var \Psr\Log\LoggerInterface
     */
    protected $logger;

    /**
     * @var \ExpertSender\Ecdp\Model\Config
     */
    protected $config;

    /**
     * @param \ExpertSender\Ecdp\Model\Api\OrderApi $orderApi
     * @param \ExpertSender\Ecdp\Service\DataConverter $dataConverter
     * @param \Magento\Sales\Api\OrderRepositoryInterface $orderRepository
     * @param \ExpertSender\Ecdp\Service\OrderPayloadBuilder $payloadBuilder
     * @param \ExpertSender\Ecdp\Model\ResourceModel\OrderSyncHash $hashResource
     * @param \ExpertSender\Ecdp\Service\Queue\FailureClassifier $classifier
     * @param \Psr\Log\LoggerInterface $logger
     * @param \ExpertSender\Ecdp\Model\Config $config
     */
    public function __construct(
        OrderApi $orderApi,
        DataConverter $dataConverter,
        OrderRepositoryInterface $orderRepository,
        OrderPayloadBuilder $payloadBuilder,
        OrderSyncHash $hashResource,
        FailureClassifier $classifier,
        LoggerInterface $logger,
        Config $config
    ) {
        $this->orderApi = $orderApi;
        $this->dataConverter = $dataConverter;
        $this->orderRepository = $orderRepository;
        $this->payloadBuilder = $payloadBuilder;
        $this->hashResource = $hashResource;
        $this->classifier = $classifier;
        $this->logger = $logger;
        $this->config = $config;
    }

    /**
     * {@inheritdoc}
     */
    public function processTask(array $taskRow): string
    {
        $orderId = (int) $taskRow[TaskInterface::OBJECT_ID];
        $force = !empty($taskRow[TaskInterface::FORCE_SEND]);
        $context = [
            'task' => isset($taskRow[TaskInterface::TASK]) ? $taskRow[TaskInterface::TASK] : null,
            'order_id' => $orderId,
            'increment_id' => null,
            'store_id' => isset($taskRow[TaskInterface::STORE]) ? (int) $taskRow[TaskInterface::STORE] : null
        ];

        try {
            $order = $this->orderRepository->get($orderId);
        } catch (NoSuchEntityException $ex) {
            $this->hashResource->deleteHash($orderId);
            throw new PermanentSyncException(
                __('Order %1 no longer exists', $orderId),
                $context + ['reason' => SyncException::REASON_ENTITY_MISSING],
                $ex
            );
        }

        $storeId = (int) $order->getStoreId();
        $context['increment_id'] = $order->getIncrementId();
        $context['store_id'] = $storeId;

        // FR-002: no mapping, no request (checked before anything is built; resolved once, passed to the DTO).
        $ecdpStatus = $this->dataConverter->getEcdpOrderStatus($order);

        if (null === $ecdpStatus) {
            throw new PermanentSyncException(
                __('No ECDP status mapping for Magento order status "%1"', (string) $order->getStatus()),
                $context + [
                    'reason' => SyncException::REASON_MISSING_STATUS_MAPPING,
                    'magento_status' => $order->getStatus()
                ]
            );
        }

        try {
            $data = $this->payloadBuilder->build($this->dataConverter->orderToDto($order, $ecdpStatus));
        } catch (PermanentSyncException $ex) {
            throw $ex;
        } catch (\Throwable $ex) {
            throw new PermanentSyncException(
                __('Order %1 payload build failed: %2', $orderId, $ex->getMessage()),
                $context + [
                    'reason' => SyncException::REASON_PAYLOAD_BUILD_FAILED,
                    'error' => get_class($ex) . ': ' . $ex->getMessage()
                ],
                $ex instanceof \Exception ? $ex : null
            );
        }

        $hash = $this->payloadBuilder->hash($data, $storeId, $this->getTarget($storeId));
        $storedHash = $this->hashResource->getHash($orderId);

        if (!$force && $storedHash === $hash) {
            return self::OUTCOME_SKIPPED_UNCHANGED;
        }

        $mode = $force || null !== $storedHash ? OrderApi::ORDER_MODE_ADD_OR_REPLACE : OrderApi::ORDER_MODE_ADD;
        $response = $this->post($data, $mode, $storeId, $context);
        $class = $this->classify($response, $mode);

        if (FailureClassifier::ALREADY_EXISTS === $class) {
            // FR-012: not a failed attempt and not an error; replace in the same run.
            $this->logger->info(
                sprintf(
                    'ExpertSender ECDP order %s already exists in ECDP, sending AddOrReplace',
                    $context['increment_id']
                ),
                $context + [
                    'response_code' => $response->getResponseCode(),
                    'response_body' => $response->getData()
                ]
            );
            $mode = OrderApi::ORDER_MODE_ADD_OR_REPLACE;
            $response = $this->post($data, $mode, $storeId, $context);
            $class = $this->classify($response, $mode);
        }

        if (FailureClassifier::SUCCESS === $class) {
            $this->hashResource->saveHash($orderId, $storeId, $hash);

            return OrderApi::ORDER_MODE_ADD === $mode ? self::OUTCOME_SENT_ADD : self::OUTCOME_SENT_ADD_OR_REPLACE;
        }

        $failureContext = $context + [
            'response_code' => $response->getResponseCode(),
            'response_body' => $response->getData()
        ];

        if (FailureClassifier::PERMANENT === $class) {
            throw new PermanentSyncException(
                __('ECDP rejected order %1 (HTTP %2)', $context['increment_id'], $response->getResponseCode()),
                $failureContext + ['reason' => SyncException::REASON_API_PERMANENT]
            );
        }

        throw new TransientSyncException(
            __('ECDP order %1 sync failed (HTTP %2)', $context['increment_id'], $response->getResponseCode()),
            $failureContext + ['reason' => SyncException::REASON_API_TRANSIENT]
        );
    }

    /**
     * @param array $data
     * @param string $mode
     * @param int $storeId
     * @param array $context
     * @return \ExpertSender\Ecdp\Model\Api\ApiResponse
     * @throws \ExpertSender\Ecdp\Exception\TransientSyncException
     */
    protected function post(array $data, string $mode, int $storeId, array $context): ApiResponse
    {
        try {
            return $this->orderApi->postOrderData($data, $mode, $storeId);
        } catch (TransportException $ex) {
            throw new TransientSyncException(
                __('ECDP order request failed: %1', $ex->getMessage()),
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
     * Destination of the stored hash: a new API key or unit changes every hash (plan D6). The key is
     * only ever hashed, never stored or logged.
     *
     * @param int $storeId
     * @return string
     */
    protected function getTarget(int $storeId): string
    {
        return hash('sha256', (string) $this->config->getApiKey($storeId)) . '|' . EcdpApi::ECDP_BASE_URL;
    }
}
