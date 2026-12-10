<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Test\Unit\ViewModel;

use ExpertSender\Ecdp\Api\ConsentRepositoryInterface;
use ExpertSender\Ecdp\Api\Data\ConsentFormElementInterface;
use ExpertSender\Ecdp\Api\Data\ConsentInterface;
use ExpertSender\Ecdp\Api\Data\TaskInterface;
use ExpertSender\Ecdp\Model\Api\Dto\Customer\Consent;
use ExpertSender\Ecdp\Model\Consent\FormElement\Form;
use ExpertSender\Ecdp\ViewModel\CustomerConsents;
use PHPUnit\Framework\TestCase;

/**
 * Consent Manage page: a value still queued for the customer (not yet sent) wins over the ECDP state,
 * so saving the page again before cron runs does not withdraw a pending consent.
 */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class CustomerConsentsTest extends TestCase
{
    /**
     * @param string|null $queued
     * @param string $inEcdp
     * @return bool
     */
    private function isAgreed($queued, $inEcdp)
    {
        $viewModel = $this->createPartialMock(CustomerConsents::class, ['getConsentTaskStatus', 'getCustomerConsents']);
        $viewModel->method('getConsentTaskStatus')->with(25)->willReturn($queued);
        $viewModel->method('getCustomerConsents')->willReturn([new Consent(25, $inEcdp)]);

        $consent = $this->createMock(ConsentInterface::class);
        $consent->method('getEcdpId')->willReturn(25);
        $repository = $this->createMock(ConsentRepositoryInterface::class);
        $repository->method('get')->with(3)->willReturn($consent);

        foreach (['form' => Form::PROFILE_EDIT_FORM, 'consentRepository' => $repository] as $name => $value) {
            $property = new \ReflectionProperty(CustomerConsents::class, $name);
            if (PHP_VERSION_ID < 80100) {
                $property->setAccessible(true);
            }
            $property->setValue($viewModel, $value);
        }

        $element = $this->createMock(ConsentFormElementInterface::class);
        $element->method('getConsentIds')->willReturn(['3']);

        return $viewModel->isAgreed($element);
    }

    /**
     * @return array
     */
    public static function stateProvider(): array
    {
        return [
            'queued True over ECDP False' => [Consent::VALUE_TRUE, Consent::VALUE_FALSE, true],
            'queued awaiting confirmation over ECDP False' => [Consent::VALUE_AWAITING_CONFIRMATION, Consent::VALUE_FALSE, true],
            'queued False over ECDP True' => [Consent::VALUE_FALSE, Consent::VALUE_TRUE, false],
            'nothing queued, ECDP True' => [null, Consent::VALUE_TRUE, true],
            'nothing queued, ECDP False' => [null, Consent::VALUE_FALSE, false],
        ];
    }

    /**
     * @dataProvider stateProvider
     * @param string|null $queued
     * @param string $inEcdp
     * @param bool $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('stateProvider')]
    public function testQueuedValueWinsOverEcdpState($queued, $inEcdp, $expected): void
    {
        $this->assertSame($expected, $this->isAgreed($queued, $inEcdp));
    }

    /**
     * @param int $id
     * @param string $value
     * @return TaskInterface
     */
    private function task($id, $value)
    {
        $task = $this->createMock(TaskInterface::class);
        $task->method('getId')->willReturn($id);
        $task->method('getCustomData')->willReturn(['consentsData' => ['consents' => [25 => $value], 'messageId' => null]]);

        return $task;
    }

    /**
     * @return array
     */
    public static function twoRowsProvider(): array
    {
        return [
            'newer row returned last' => [[[10, Consent::VALUE_FALSE], [11, Consent::VALUE_TRUE]], Consent::VALUE_TRUE],
            'newer row returned first' => [[[11, Consent::VALUE_TRUE], [10, Consent::VALUE_FALSE]], Consent::VALUE_TRUE],
            'newer row withdraws' => [[[10, Consent::VALUE_TRUE], [11, Consent::VALUE_FALSE]], Consent::VALUE_FALSE],
            'ids as strings' => [[['9', Consent::VALUE_TRUE], ['10', Consent::VALUE_FALSE]], Consent::VALUE_FALSE],
        ];
    }

    /**
     * Two queued rows (customer_add and customer_update) with conflicting values: the newer row (higher id) wins.
     *
     * @dataProvider twoRowsProvider
     * @param array $rows
     * @param string $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('twoRowsProvider')]
    public function testNewestQueuedRowWins($rows, $expected): void
    {
        $tasks = [];
        foreach ($rows as $row) {
            $tasks[] = $this->task($row[0], $row[1]);
        }
        $viewModel = $this->createPartialMock(CustomerConsents::class, ['getCustomerTasks']);
        $viewModel->method('getCustomerTasks')->willReturn($tasks);

        $this->assertSame($expected, $viewModel->getConsentTaskStatus(25));
        $this->assertNull($viewModel->getConsentTaskStatus(7));
    }
}
