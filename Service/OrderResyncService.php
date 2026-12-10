<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Service;

use ExpertSender\Ecdp\Api\Data\OrderStatusMappingInterface;
use ExpertSender\Ecdp\Api\Data\TaskInterface;
use ExpertSender\Ecdp\Api\OrderStatusMappingRepositoryInterface;
use ExpertSender\Ecdp\Model\ResourceModel\Task as TaskResource;
use ExpertSender\Ecdp\Service\Resync\ResyncOptionsParser;
use ExpertSender\Ecdp\Service\Resync\ResyncResult;
use Magento\Framework\Api\SearchCriteriaBuilderFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * Queues order_sync tasks for orders in a date range (plan D12, FR-040 - FR-044).
 */
class OrderResyncService
{
    public const TIMEZONE_PATH = 'general/locale/timezone';
    public const PAGE_SIZE = 1000;

    /**
     * @var \Magento\Store\Api\StoreRepositoryInterface
     */
    protected $storeRepository;

    /**
     * @var \Magento\Framework\App\Config\ScopeConfigInterface
     */
    protected $scopeConfig;

    /**
     * @var \Magento\Framework\App\ResourceConnection
     */
    protected $resourceConnection;

    /**
     * @var \ExpertSender\Ecdp\Api\OrderStatusMappingRepositoryInterface
     */
    protected $statusMappingRepository;

    /**
     * @var \Magento\Framework\Api\SearchCriteriaBuilderFactory
     */
    protected $searchCriteriaBuilderFactory;

    /**
     * @var \ExpertSender\Ecdp\Service\Resync\ResyncOptionsParser
     */
    protected $parser;

    /**
     * @var \ExpertSender\Ecdp\Model\ResourceModel\Task
     */
    protected $taskResource;

    /**
     * @param \Magento\Store\Api\StoreRepositoryInterface $storeRepository
     * @param \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig
     * @param \Magento\Framework\App\ResourceConnection $resourceConnection
     * @param \ExpertSender\Ecdp\Api\OrderStatusMappingRepositoryInterface $statusMappingRepository
     * @param \Magento\Framework\Api\SearchCriteriaBuilderFactory $searchCriteriaBuilderFactory
     * @param \ExpertSender\Ecdp\Service\Resync\ResyncOptionsParser $parser
     * @param \ExpertSender\Ecdp\Model\ResourceModel\Task $taskResource
     */
    public function __construct(
        StoreRepositoryInterface $storeRepository,
        ScopeConfigInterface $scopeConfig,
        ResourceConnection $resourceConnection,
        OrderStatusMappingRepositoryInterface $statusMappingRepository,
        SearchCriteriaBuilderFactory $searchCriteriaBuilderFactory,
        ResyncOptionsParser $parser,
        TaskResource $taskResource
    ) {
        $this->storeRepository = $storeRepository;
        $this->scopeConfig = $scopeConfig;
        $this->resourceConnection = $resourceConnection;
        $this->statusMappingRepository = $statusMappingRepository;
        $this->searchCriteriaBuilderFactory = $searchCriteriaBuilderFactory;
        $this->parser = $parser;
        $this->taskResource = $taskResource;
    }

    /**
     * @param string $localFrom Y-m-d H:i:s (store-local, inclusive)
     * @param string $localTo Y-m-d H:i:s (store-local, inclusive)
     * @param string|null $store store id or code; null for all stores
     * @param bool $dryRun
     * @param bool $force
     * @return \ExpertSender\Ecdp\Service\Resync\ResyncResult
     * @throws \InvalidArgumentException unknown store
     */
    public function run(string $localFrom, string $localTo, ?string $store, bool $dryRun, bool $force): ResyncResult
    {
        $stores = $this->resolveStores($store);
        $result = new ResyncResult($dryRun);

        foreach ($stores as $storeModel) {
            $storeId = (int) $storeModel->getId();
            $timezone = $this->getTimezone(ScopeInterface::SCOPE_STORE, $storeId);
            $range = $this->parser->toUtcRange($localFrom, $localTo, $timezone);
            $mapped = $this->getMappedStatuses($storeId);

            $queued = empty($mapped) ? 0 : $this->queueStore($storeId, $range, $mapped, $dryRun, $force);
            $skipped = $this->countUnmapped($storeId, $range, $mapped);

            $result->addStore($storeId, (string) $storeModel->getCode(), $timezone, $queued, $skipped);
        }

        if (null === $store) {
            // Orders of deleted stores (store_id NULL) cannot be queued: the task table needs a store.
            $range = $this->parser->toUtcRange(
                $localFrom,
                $localTo,
                $this->getTimezone(ScopeConfigInterface::SCOPE_TYPE_DEFAULT, null)
            );
            $select = $this->baseSelect($range)->where('store_id IS NULL');
            $result->setSkippedDeletedStore($this->count($select));
        }

        return $result;
    }

    /**
     * @param string|null $store
     * @return \Magento\Store\Api\Data\StoreInterface[]
     * @throws \InvalidArgumentException
     */
    public function resolveStores(?string $store): array
    {
        if (null === $store) {
            return array_values(array_filter($this->storeRepository->getList(), function ($storeModel) {
                return 0 !== (int) $storeModel->getId();
            }));
        }

        try {
            $storeModel = ctype_digit($store)
                ? $this->storeRepository->getById((int) $store)
                : $this->storeRepository->get($store);
        } catch (NoSuchEntityException $ex) {
            throw new \InvalidArgumentException(sprintf('Unknown store "%s"', $store), 0, $ex);
        }

        if (0 === (int) $storeModel->getId()) {
            throw new \InvalidArgumentException(sprintf('Unknown store "%s" (admin store has no orders)', $store));
        }

        return [$storeModel];
    }

    /**
     * Union of the Magento statuses mapped for the store.
     *
     * @param int $storeId
     * @return string[]
     */
    protected function getMappedStatuses(int $storeId): array
    {
        $criteria = $this->searchCriteriaBuilderFactory->create()
            ->addFilter(OrderStatusMappingInterface::STORE, $storeId)
            ->create();
        $statuses = [];

        foreach ($this->statusMappingRepository->getList($criteria)->getItems() as $mapping) {
            foreach ((array) $mapping->getMagentoOrderStatuses() as $status) {
                $status = trim((string) $status);
                if ('' !== $status) {
                    $statuses[$status] = $status;
                }
            }
        }

        return array_values($statuses);
    }

    /**
     * Keyset-paged by entity_id; each page is upserted (or only counted for a dry run).
     *
     * @param int $storeId
     * @param string[] $range
     * @param string[] $mapped
     * @param bool $dryRun
     * @param bool $force
     * @return int
     */
    protected function queueStore(int $storeId, array $range, array $mapped, bool $dryRun, bool $force): int
    {
        if ($dryRun) {
            return $this->count(
                $this->baseSelect($range)->where('store_id = ?', $storeId)->where('status IN (?)', $mapped)
            );
        }

        $connection = $this->getSalesConnection();
        $lastId = 0;
        $queued = 0;

        do {
            $select = $this->baseSelect($range, ['entity_id'])
                ->where('store_id = ?', $storeId)
                ->where('status IN (?)', $mapped)
                ->where('entity_id > ?', $lastId)
                ->order('entity_id ASC')
                ->limit(self::PAGE_SIZE);
            $ids = $connection->fetchCol($select);

            if (empty($ids)) {
                break;
            }

            $chunk = [];
            foreach ($ids as $id) {
                $chunk[(int) $id] = $storeId;
                $lastId = (int) $id;
            }

            $queued += $this->taskResource->upsertMany(TaskInterface::TASK_ORDER_SYNC, $chunk, $force);
        } while (count($ids) === self::PAGE_SIZE);

        return $queued;
    }

    /**
     * Orders not queued because their status has no mapping (FR-042, FR-002).
     *
     * @param int $storeId
     * @param string[] $range
     * @param string[] $mapped
     * @return int
     */
    protected function countUnmapped(int $storeId, array $range, array $mapped): int
    {
        $select = $this->baseSelect($range)->where('store_id = ?', $storeId);

        if (!empty($mapped)) {
            $select->where('(status NOT IN (?) OR status IS NULL)', $mapped);
        }

        return $this->count($select);
    }

    /**
     * @param string[] $range UTC bounds
     * @param array|null $columns null = COUNT(*)
     * @return \Magento\Framework\DB\Select
     */
    protected function baseSelect(array $range, ?array $columns = null)
    {
        $connection = $this->getSalesConnection();

        return $connection->select()
            ->from(
                $this->resourceConnection->getTableName('sales_order', 'sales'),
                null === $columns ? ['cnt' => new \Zend_Db_Expr('COUNT(*)')] : $columns
            )
            ->where('created_at >= ?', $range['from'])
            ->where('created_at <= ?', $range['to']);
    }

    /**
     * @param \Magento\Framework\DB\Select $select
     * @return int
     */
    protected function count($select): int
    {
        return (int) $this->getSalesConnection()->fetchOne($select);
    }

    /**
     * @return \Magento\Framework\DB\Adapter\AdapterInterface
     */
    protected function getSalesConnection()
    {
        return $this->resourceConnection->getConnection('sales');
    }

    /**
     * @param string $scopeType
     * @param int|null $scopeId
     * @return string
     */
    protected function getTimezone(string $scopeType, ?int $scopeId): string
    {
        $timezone = $this->scopeConfig->getValue(self::TIMEZONE_PATH, $scopeType, $scopeId);

        return $timezone ? (string) $timezone : 'UTC';
    }
}
