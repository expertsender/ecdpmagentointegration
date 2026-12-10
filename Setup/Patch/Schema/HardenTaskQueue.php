<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Setup\Patch\Schema;

use ExpertSender\Ecdp\Model\ResourceModel\Task;
use ExpertSender\Ecdp\Setup\TaskQueueMigration;
use Magento\Framework\Setup\Patch\SchemaPatchInterface;
use Magento\Framework\Setup\SchemaSetupInterface;

/**
 * Converts legacy order tasks, removes duplicate tasks and adds UNIQUE (task, object_id) (plan D4).
 */
class HardenTaskQueue implements SchemaPatchInterface
{
    /**
     * @var \Magento\Framework\Setup\SchemaSetupInterface
     */
    private $schemaSetup;

    /**
     * @var \ExpertSender\Ecdp\Setup\TaskQueueMigration
     */
    private $migration;

    /**
     * @param \Magento\Framework\Setup\SchemaSetupInterface $schemaSetup
     * @param \ExpertSender\Ecdp\Setup\TaskQueueMigration $migration
     */
    public function __construct(SchemaSetupInterface $schemaSetup, TaskQueueMigration $migration)
    {
        $this->schemaSetup = $schemaSetup;
        $this->migration = $migration;
    }

    /**
     * {@inheritdoc}
     */
    public function apply()
    {
        $this->schemaSetup->startSetup();
        $this->migration->execute(
            $this->schemaSetup->getConnection(),
            $this->schemaSetup->getTable(Task::TABLE_NAME)
        );
        $this->schemaSetup->endSetup();

        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public static function getDependencies()
    {
        return [];
    }

    /**
     * {@inheritdoc}
     */
    public function getAliases()
    {
        return [];
    }
}
