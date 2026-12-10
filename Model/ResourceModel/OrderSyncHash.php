<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Model\ResourceModel;

use Magento\Framework\Model\ResourceModel\Db\AbstractDb;

/**
 * Hash of the order data last accepted by ECDP (FR-011, plan D6). No model, no collection.
 */
class OrderSyncHash extends AbstractDb
{
    public const TABLE_NAME = 'endora_expertsender_order_sync_hashes';

    /**
     * {@inheritdoc}
     */
    protected function _construct()
    {
        $this->_init(self::TABLE_NAME, 'order_id');
    }

    /**
     * @param int $orderId
     * @return string|null
     */
    public function getHash(int $orderId): ?string
    {
        $connection = $this->getConnection();
        $hash = $connection->fetchOne(
            $connection->select()
                ->from($this->getMainTable(), ['payload_hash'])
                ->where('order_id = ?', $orderId)
        );

        return false === $hash || null === $hash ? null : (string) $hash;
    }

    /**
     * @param int $orderId
     * @param int $storeId
     * @param string $hash
     * @return void
     */
    public function saveHash(int $orderId, int $storeId, string $hash): void
    {
        $this->getConnection()->insertOnDuplicate(
            $this->getMainTable(),
            ['order_id' => $orderId, 'store' => $storeId, 'payload_hash' => $hash],
            ['store', 'payload_hash', 'updated_at' => new \Zend_Db_Expr('CURRENT_TIMESTAMP')]
        );
    }

    /**
     * @param int $orderId
     * @return void
     */
    public function deleteHash(int $orderId): void
    {
        $this->getConnection()->delete($this->getMainTable(), ['order_id = ?' => $orderId]);
    }
}
