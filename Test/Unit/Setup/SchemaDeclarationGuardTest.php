<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Test\Unit\Setup;

use PHPUnit\Framework\TestCase;

/**
 * The UNIQUE (task, object_id) key must stay outside declarative schema (plan D3, R1).
 */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class SchemaDeclarationGuardTest extends TestCase
{
    /**
     * @var string
     */
    private $schema;

    /**
     * @var array
     */
    private $whitelist;

    protected function setUp(): void
    {
        $etc = dirname(__DIR__, 3) . '/etc/';
        $this->schema = file_get_contents($etc . 'db_schema.xml');
        $this->whitelist = json_decode(file_get_contents($etc . 'db_schema_whitelist.json'), true);
    }

    public function testUniqueKeyNameIsNeitherDeclaredNorWhitelisted(): void
    {
        $whitelistJson = json_encode($this->whitelist);

        foreach (['ENDORA_EXPERTSENDER_TASKS_TASK_OBJECT_ID', 'ENDORA_EXPERTSENDER_TASKS_TASK_OBJECT_ID_TMP'] as $name) {
            $this->assertFalse(strpos($this->stripComments($this->schema), $name), $name . ' in db_schema.xml');
            $this->assertFalse(strpos($whitelistJson, $name), $name . ' in db_schema_whitelist.json');
        }
    }

    public function testNoUniqueConstraintOnTaskAndObjectId(): void
    {
        $table = $this->getTasksTable();

        foreach ($table->xpath('constraint[@xsi:type="unique"]') ?: [] as $constraint) {
            $columns = [];
            foreach ($constraint->column as $column) {
                $columns[] = (string) $column['name'];
            }
            sort($columns);
            $this->assertNotSame(['object_id', 'task'], $columns);
        }
    }

    public function testTaskColumnLengthIs64(): void
    {
        $columns = $this->getTasksTable()->xpath('column[@name="task"]');
        $this->assertCount(1, $columns);
        $this->assertSame('64', (string) $columns[0]['length']);
    }

    public function testWhitelistListsNewColumnsAndHashTable(): void
    {
        $tasks = $this->whitelist['endora_expertsender_tasks']['column'];
        $this->assertTrue($tasks['version']);
        $this->assertTrue($tasks['force_send']);

        $hashes = $this->whitelist['endora_expertsender_order_sync_hashes'];
        foreach (['order_id', 'store', 'payload_hash', 'updated_at'] as $column) {
            $this->assertTrue($hashes['column'][$column], $column);
        }
        $this->assertTrue($hashes['constraint']['PRIMARY']);
    }

    /**
     * @return \SimpleXMLElement
     */
    private function getTasksTable()
    {
        $xml = new \SimpleXMLElement($this->schema);
        $xml->registerXPathNamespace('xsi', 'http://www.w3.org/2001/XMLSchema-instance');
        $tables = $xml->xpath('table[@name="endora_expertsender_tasks"]');
        $this->assertCount(1, $tables);
        $tables[0]->registerXPathNamespace('xsi', 'http://www.w3.org/2001/XMLSchema-instance');

        return $tables[0];
    }

    private function stripComments(string $xml): string
    {
        return preg_replace('/<!--.*?-->/s', '', $xml);
    }
}
