<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Test\Unit\Service\Queue;

use ExpertSender\Ecdp\Model\Api\CustomerApi;
use ExpertSender\Ecdp\Model\Api\OrderApi;
use ExpertSender\Ecdp\Service\Queue\FailureClassifier;
use PHPUnit\Framework\TestCase;

#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class FailureClassifierTest extends TestCase
{
    private const EXISTS = '{"errors":[{"message":"Order with this identifier already exists"}]}';

    /**
     * @dataProvider classificationProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('classificationProvider')]
    public function testClassify(int $code, string $body, string $mode, string $expected): void
    {
        $this->assertSame($expected, (new FailureClassifier())->classify($code, $body, $mode));
    }

    public static function classificationProvider(): array
    {
        return [
            '201' => [201, '', 'Add', FailureClassifier::SUCCESS],
            '201 AddOrReplace' => [201, '', 'AddOrReplace', FailureClassifier::SUCCESS],
            '200' => [200, '{}', 'Add', FailureClassifier::TRANSIENT],
            '204' => [204, '', 'AddOrReplace', FailureClassifier::TRANSIENT],
            '302' => [302, '', 'Add', FailureClassifier::TRANSIENT],
            '400 exists Add' => [400, self::EXISTS, 'Add', FailureClassifier::ALREADY_EXISTS],
            '400 exists Add case-insensitive' => [400, 'Identifier Already Exists', 'Add', FailureClassifier::ALREADY_EXISTS],
            '400 exists AddOrReplace' => [400, self::EXISTS, 'AddOrReplace', FailureClassifier::PERMANENT],
            '400 exists AddOrUpdate' => [400, self::EXISTS, 'AddOrUpdate', FailureClassifier::PERMANENT],
            '400 other' => [400, '{"errors":[{"message":"invalid"}]}', 'Add', FailureClassifier::PERMANENT],
            '401' => [401, 'unauthorized', 'Add', FailureClassifier::TRANSIENT],
            '404' => [404, '', 'Add', FailureClassifier::TRANSIENT],
            '413' => [413, '', 'AddOrReplace', FailureClassifier::PERMANENT],
            '429' => [429, '', 'Add', FailureClassifier::TRANSIENT],
            '500' => [500, '', 'Add', FailureClassifier::TRANSIENT],
            '503' => [503, '', 'AddOrReplace', FailureClassifier::TRANSIENT],
            '100' => [100, '', 'Add', FailureClassifier::TRANSIENT],
        ];
    }

    public function testAddModeIsSharedByOrdersAndCustomers(): void
    {
        $this->assertSame(FailureClassifier::MODE_ADD, OrderApi::ORDER_MODE_ADD);
        $this->assertSame(FailureClassifier::MODE_ADD, CustomerApi::CUSTOMER_MODE_ADD);
    }
}
