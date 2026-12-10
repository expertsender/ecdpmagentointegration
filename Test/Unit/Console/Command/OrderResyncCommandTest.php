<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Test\Unit\Console\Command;

use ExpertSender\Ecdp\Console\Command\OrderResyncCommand;
use ExpertSender\Ecdp\Service\OrderResyncService;
use ExpertSender\Ecdp\Service\Resync\ResyncOptionsParser;
use ExpertSender\Ecdp\Service\Resync\ResyncResult;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class OrderResyncCommandTest extends TestCase
{
    /**
     * @var OrderResyncService|\PHPUnit\Framework\MockObject\MockObject
     */
    private $service;

    /**
     * @var array[] recorded run() arguments
     */
    private $runs = [];

    /**
     * @var CommandTester
     */
    private $tester;

    protected function setUp(): void
    {
        $this->runs = [];
        $this->service = $this->getMockBuilder(OrderResyncService::class)
            ->disableOriginalConstructor()
            ->getMock();
        $this->tester = new CommandTester(new OrderResyncCommand($this->service, new ResyncOptionsParser()));
    }

    /**
     * @param ResyncResult|\Exception $outcome
     * @return void
     */
    private function serviceReturns($outcome)
    {
        $runs = &$this->runs;
        $this->service->method('run')->willReturnCallback(
            function ($from, $to, $store, $dryRun, $force) use (&$runs, $outcome) {
                $runs[] = [$from, $to, $store, $dryRun, $force];
                if ($outcome instanceof \Exception) {
                    throw $outcome;
                }
                return $outcome;
            }
        );
    }

    /**
     * @param bool $dryRun
     * @param bool $withDeleted
     * @return ResyncResult
     */
    private function buildResult($dryRun, $withDeleted)
    {
        $result = new ResyncResult($dryRun);
        $result->addStore(1, 'default', 'Europe/Warsaw', 3, 2);
        $result->addStore(2, 'en', 'UTC', 1, 0);
        $result->setSkippedDeletedStore($withDeleted ? 4 : null);

        return $result;
    }

    public function testDryRunPrintsCounts()
    {
        $this->serviceReturns($this->buildResult(true, true));

        $code = $this->tester->execute(['--from' => '2026-01-01', '--to' => '2026-01-31', '--dry-run' => true]);
        $display = $this->tester->getDisplay();

        $this->assertSame(0, $code);
        $this->assertSame([['2026-01-01 00:00:00', '2026-01-31 23:59:59', null, true, false]], $this->runs);
        $this->assertNotFalse(
            strpos($display, 'Store default (Europe/Warsaw): 3 would be queued, 2 skipped (unmapped status)')
        );
        $this->assertNotFalse(strpos($display, 'Store en (UTC): 1 would be queued, 0 skipped (unmapped status)'));
        $this->assertNotFalse(strpos($display, 'Skipped (store no longer exists): 4'));
        $this->assertNotFalse(strpos($display, 'Total: 4 would be queued, 6 skipped'));
    }

    public function testRealRunPrintsSameCountsWithQueuedVerb()
    {
        $this->serviceReturns($this->buildResult(false, true));

        $code = $this->tester->execute(['--from' => '2026-01-01', '--to' => '2026-01-31']);
        $display = $this->tester->getDisplay();

        $this->assertSame(0, $code);
        $this->assertSame([['2026-01-01 00:00:00', '2026-01-31 23:59:59', null, false, false]], $this->runs);
        $this->assertNotFalse(
            strpos($display, 'Store default (Europe/Warsaw): 3 queued, 2 skipped (unmapped status)')
        );
        $this->assertNotFalse(strpos($display, 'Skipped (store no longer exists): 4'));
        $this->assertNotFalse(strpos($display, 'Total: 4 queued, 6 skipped'));
        $this->assertFalse(strpos($display, 'would be'));
    }

    public function testStoreOptionOmitsDeletedStoreLine()
    {
        $result = new ResyncResult(false);
        $result->addStore(2, 'en', 'UTC', 1, 1);
        $this->serviceReturns($result);

        $code = $this->tester->execute(['--from' => '2026-01-01', '--to' => '2026-01-31', '--store' => 'en']);
        $display = $this->tester->getDisplay();

        $this->assertSame(0, $code);
        $this->assertSame('en', $this->runs[0][2]);
        $this->assertFalse(strpos($display, 'store no longer exists'));
        $this->assertNotFalse(strpos($display, 'Total: 1 queued, 1 skipped'));
    }

    public function testForceIsPassed()
    {
        $this->serviceReturns($this->buildResult(false, false));

        $code = $this->tester->execute([
            '--from' => '2026-01-01 10:00:00',
            '--to' => '2026-01-02 10:00:00',
            '--store' => '1',
            '--force' => true
        ]);

        $this->assertSame(0, $code);
        $this->assertSame([['2026-01-01 10:00:00', '2026-01-02 10:00:00', '1', false, true]], $this->runs);
    }

    /**
     * @dataProvider invalidInputProvider
     * @param array $input
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidInputProvider')]
    public function testInvalidInputFailsWithoutRun(array $input)
    {
        $this->serviceReturns($this->buildResult(false, true));

        $code = $this->tester->execute($input);

        $this->assertSame(1, $code);
        $this->assertSame([], $this->runs);
        $this->assertNotSame('', trim($this->tester->getDisplay()));
    }

    /**
     * @return array
     */
    public static function invalidInputProvider(): array
    {
        return [
            'missing from' => [['--to' => '2026-01-31']],
            'missing to' => [['--from' => '2026-01-01']],
            'invalid date' => [['--from' => '2026-02-30', '--to' => '2026-03-31']],
            'from after to' => [['--from' => '2026-02-01', '--to' => '2026-01-31']]
        ];
    }

    public function testUnknownStoreFails()
    {
        $this->serviceReturns(new \InvalidArgumentException('Unknown store "nope"'));

        $code = $this->tester->execute(['--from' => '2026-01-01', '--to' => '2026-01-31', '--store' => 'nope']);

        $this->assertSame(1, $code);
        $this->assertNotFalse(strpos($this->tester->getDisplay(), 'Unknown store "nope"'));
    }

    public function testUserInputInErrorIsEscaped()
    {
        $this->serviceReturns(new \InvalidArgumentException('Unknown store "<info>x</info>"'));

        $code = $this->tester->execute(
            ['--from' => '2026-01-01', '--to' => '2026-01-31', '--store' => '<info>x</info>'],
            ['decorated' => false]
        );

        $this->assertSame(1, $code);
        // Escaped markup is printed literally instead of being interpreted as a style tag.
        $this->assertNotFalse(strpos($this->tester->getDisplay(), 'Unknown store "<info>x</info>"'));
    }

    public function testInvalidDateMarkupIsEscaped()
    {
        $this->serviceReturns($this->buildResult(false, false));

        $code = $this->tester->execute(['--from' => '<error>', '--to' => '2026-01-31'], ['decorated' => false]);

        $this->assertSame(1, $code);
        $this->assertSame([], $this->runs);
        $this->assertNotFalse(strpos($this->tester->getDisplay(), 'Invalid --from "<error>"'));
    }
}
