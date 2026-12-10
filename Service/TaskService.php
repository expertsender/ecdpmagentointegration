<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Service;

use ExpertSender\Ecdp\Api\ConsentRepositoryInterface;
use ExpertSender\Ecdp\Api\Data\TaskInterface;
use ExpertSender\Ecdp\Model\Api\Dto\Customer\Consent;
use ExpertSender\Ecdp\Model\FormsConfig;
use ExpertSender\Ecdp\Model\ResourceModel\Task as TaskResource;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class TaskService
{
    /**
     * @var \ExpertSender\Ecdp\Api\ConsentRepositoryInterface
     */
    protected $consentRepository;

    /**
     * @var \Psr\Log\LoggerInterface
     */
    protected $logger;

    /**
     * @var \Magento\Store\Model\StoreManagerInterface
     */
    protected $storeManager;

    /**
     * @var \ExpertSender\Ecdp\Model\ResourceModel\Task
     */
    protected $taskResource;

    /**
     * @param \ExpertSender\Ecdp\Api\ConsentRepositoryInterface $consentRepository
     * @param \Psr\Log\LoggerInterface $logger
     * @param \Magento\Store\Model\StoreManagerInterface $storeManager
     * @param \ExpertSender\Ecdp\Model\ResourceModel\Task $taskResource
     */
    public function __construct(
        ConsentRepositoryInterface $consentRepository,
        LoggerInterface $logger,
        StoreManagerInterface $storeManager,
        TaskResource $taskResource
    ) {
        $this->consentRepository = $consentRepository;
        $this->logger = $logger;
        $this->storeManager = $storeManager;
        $this->taskResource = $taskResource;
    }

    /**
     * @param string $taskName
     * @param int|null $objectId
     * @param array|null $customData
     * @param int|null $storeId
     * @return bool
     */
    public function createTask(
        string $taskName,
        ?int $objectId,
        ?array $customData = null,
        ?int $storeId = null
    ) {
        if (null === $objectId && null === $customData) {
            return false;
        }

        if (null === $storeId) {
            $storeId = (int) $this->storeManager->getStore()->getId();
        }

        if (null === $objectId) {
            // Guest rows are identified by custom data and never merged (FR-021).
            $this->taskResource->insert($taskName, $customData, $storeId);

            return true;
        }

        // One row per (task, object_id); custom data merged per FR-027.
        $this->taskResource->upsertMerged($taskName, $objectId, $storeId, $customData);

        return true;
    }

    /**
     * Queue the single order sync task (FR-010): one row per order, version bumped on every call.
     *
     * @param int $orderId
     * @param int $storeId
     * @param bool $force send with AddOrReplace regardless of the stored hash (FR-044)
     * @return bool
     */
    public function createOrderSyncTask(int $orderId, int $storeId, bool $force = false)
    {
        $this->taskResource->upsert(TaskInterface::TASK_ORDER_SYNC, $orderId, $storeId, $force);

        return true;
    }

    /**
     * @deprecated Use createOrderSyncTask().
     * @param int $orderId
     * @param int|null $storeId
     * @return bool
     */
    public function createOrderAddTask(int $orderId, ?int $storeId = null)
    {
        return $this->createOrderSyncTask($orderId, $this->resolveStoreId($storeId));
    }

    /**
     * @deprecated Use createOrderSyncTask().
     * @param int $orderId
     * @param int|null $storeId
     * @return bool
     */
    public function createOrderUpdateTask(int $orderId, ?int $storeId = null)
    {
        return $this->createOrderSyncTask($orderId, $this->resolveStoreId($storeId));
    }

    /**
     * @param int $customerId
     * @param array|null $customData
     * @param int|null $storeId
     * @return bool
     */
    public function createCustomerAddTask(int $customerId, ?array $customData = null, ?int $storeId = null)
    {
        return $this->createTask(TaskInterface::TASK_CUSTOMER_ADD, $customerId, $customData, $storeId);
    }

    /**
     * @param int $customerId
     * @param array|null $customData
     * @param int|null $storeId
     * @return bool
     */
    public function createCustomerUpdateTask(int $customerId, ?array $customData = null, ?int $storeId = null)
    {
        return $this->createTask(TaskInterface::TASK_CUSTOMER_UPDATE, $customerId, $customData, $storeId);
    }

    /**
     * @param array $customData
     * @return bool
     */
    public function createGuestCustomerUpdateTask(array $customData)
    {
        return $this->createTask(TaskInterface::TASK_GUEST_CUSTOMER_UPDATE, null, $customData);
    }

    /**
     * @deprecated Use createOrderSyncTask().
     * @param int $orderId
     * @param int|null $storeId
     * @return bool
     */
    public function createOrderStatusUpdateTask(int $orderId, ?int $storeId = null)
    {
        return $this->createOrderSyncTask($orderId, $this->resolveStoreId($storeId));
    }

    /**
     * @param int|null $storeId
     * @return int
     */
    protected function resolveStoreId(?int $storeId): int
    {
        return null === $storeId ? (int) $this->storeManager->getStore()->getId() : $storeId;
    }

    /**
     * @param array $customData
     * @param array $consents
     * @param string $formType
     * @param int|null $messageId
     */
    public function addConsentsCustomData(array $customData, array $consents, string $formType, ?int $messageId = null)
    {
        $consentsArr = [];

        foreach ($consents as $consent) {
            try {
                if (is_array($consent)) {
                    $value = Consent::VALUE_FALSE;

                    if (true === $consent['value']) {
                        if (FormsConfig::FORM_TYPE_DOUBLE_OPT_IN === $formType) {
                            $value = Consent::VALUE_AWAITING_CONFIRMATION;
                        } else {
                            $value = Consent::VALUE_TRUE;
                        }
                    }
                    $consentsArr[$this->getEcdpConsentId($consent['id'])] = $value;
                } elseif (is_string($consent)) {
                    foreach (explode(',', $consent) as $consentId) {
                        $value = FormsConfig::FORM_TYPE_DOUBLE_OPT_IN === $formType ?
                            Consent::VALUE_AWAITING_CONFIRMATION : Consent::VALUE_TRUE;
                        $consentsArr[$this->getEcdpConsentId($consentId)] = $value;
                    }
                } else {
                    $value = FormsConfig::FORM_TYPE_DOUBLE_OPT_IN === $formType
                        ? Consent::VALUE_AWAITING_CONFIRMATION : Consent::VALUE_TRUE;
                    $consentsArr[$this->getEcdpConsentId($consent)] = $value;
                }
            } catch (\Exception $ex) {
                $this->logger->debug('Task service consent data error: ' . $ex->getMessage());
            }
        }

        $customData['consentsData'] = [
            'consents' => $consentsArr,
            'messageId' => $messageId
        ];

        return $customData;
    }

    /**
     * @return int
     */
    protected function getEcdpConsentId($consent)
    {
        $consentId = is_array($consent) ? (int) $consent['id'] : (int) $consent;
        $consentModel = $this->consentRepository->get($consentId);

        return $consentModel->getEcdpId();
    }
}
