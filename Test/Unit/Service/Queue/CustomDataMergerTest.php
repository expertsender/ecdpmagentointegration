<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Test\Unit\Service\Queue;

use ExpertSender\Ecdp\Service\Queue\CustomDataMerger;
use PHPUnit\Framework\TestCase;

#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class CustomDataMergerTest extends TestCase
{
    /**
     * @var \ExpertSender\Ecdp\Service\Queue\CustomDataMerger
     */
    private $merger;

    protected function setUp(): void
    {
        $this->merger = new CustomDataMerger();
    }

    public function testIncomingNullKeepsQueued(): void
    {
        $queued = ['consentsData' => ['consents' => [1 => 'True'], 'messageId' => 5]];
        $this->assertSame($queued, $this->merger->merge($queued, null));
    }

    public function testQueuedNullTakesIncoming(): void
    {
        $incoming = ['consentsData' => ['consents' => [2 => 'False'], 'messageId' => null]];
        $this->assertSame($incoming, $this->merger->merge(null, $incoming));
    }

    public function testBothNullIsNull(): void
    {
        $this->assertNull($this->merger->merge(null, null));
    }

    /**
     * @dataProvider consentOverwriteProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('consentOverwriteProvider')]
    public function testConsentIdOverwrite($newValue): void
    {
        $queued = ['consentsData' => ['consents' => [1 => 'True', 2 => 'True'], 'messageId' => null]];
        $incoming = ['consentsData' => ['consents' => [2 => $newValue], 'messageId' => null]];

        $result = $this->merger->merge($queued, $incoming);

        $this->assertSame([1 => 'True', 2 => $newValue], $result['consentsData']['consents']);
    }

    public static function consentOverwriteProvider(): array
    {
        return [
            'withdrawal' => ['False'],
            'awaiting confirmation' => ['AwaitingConfirmation'],
            'boolean false' => [false],
            'boolean true' => [true],
        ];
    }

    public function testIntegerKeysAreNotRenumbered(): void
    {
        $queued = ['consentsData' => ['consents' => [7 => 'True'], 'messageId' => null]];
        $incoming = ['consentsData' => ['consents' => [3 => 'False'], 'messageId' => null]];

        $result = $this->merger->merge($queued, $incoming);

        $this->assertSame([7 => 'True', 3 => 'False'], $result['consentsData']['consents']);
    }

    public function testFr027ScenarioSubscribeAddressEditWithdraw(): void
    {
        $afterSubscribe = $this->merger->merge(
            null,
            ['consentsData' => ['consents' => [1 => 'True'], 'messageId' => 9]]
        );
        $afterAddressEdit = $this->merger->merge($afterSubscribe, null);
        $afterWithdraw = $this->merger->merge(
            $afterAddressEdit,
            ['consentsData' => ['consents' => [2 => 'False'], 'messageId' => null]]
        );

        $this->assertSame(
            ['consentsData' => ['consents' => [1 => 'True', 2 => 'False'], 'messageId' => 9]],
            $afterWithdraw
        );
    }

    public function testMessageIdNewestNonNullWins(): void
    {
        $queued = ['consentsData' => ['consents' => [], 'messageId' => 1]];
        $incoming = ['consentsData' => ['consents' => [], 'messageId' => 2]];

        $this->assertSame(2, $this->merger->merge($queued, $incoming)['consentsData']['messageId']);
    }

    public function testMessageIdMissingOrNullKeepsQueued(): void
    {
        $queued = ['consentsData' => ['consents' => [], 'messageId' => 1]];

        $this->assertSame(
            1,
            $this->merger->merge($queued, ['consentsData' => ['consents' => []]])['consentsData']['messageId']
        );
        $this->assertSame(
            1,
            $this->merger->merge(
                $queued,
                ['consentsData' => ['consents' => [], 'messageId' => null]]
            )['consentsData']['messageId']
        );
    }

    public function testOtherKeysNewestNonNullWins(): void
    {
        $queued = ['email' => 'old@example.test', 'source' => 'a', 'keep' => 'x'];
        $incoming = ['email' => 'new@example.test', 'source' => null, 'extra' => 'y'];

        $this->assertSame(
            ['email' => 'new@example.test', 'source' => 'a', 'keep' => 'x', 'extra' => 'y'],
            $this->merger->merge($queued, $incoming)
        );
    }

    public function testIncomingWithoutConsentsDataKeepsQueuedConsents(): void
    {
        $queued = ['consentsData' => ['consents' => [1 => 'True'], 'messageId' => 3]];

        $this->assertSame(
            ['consentsData' => ['consents' => [1 => 'True'], 'messageId' => 3], 'email' => 'a@example.test'],
            $this->merger->merge($queued, ['email' => 'a@example.test'])
        );
        $this->assertSame($queued, $this->merger->merge($queued, ['consentsData' => null]));
    }
}
