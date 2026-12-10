<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Test\Unit\Model\Consent;

use ExpertSender\Ecdp\Model\Consent\EcdpConsentValue;
use ExpertSender\Ecdp\Service\SettingsService;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The consent form posts the bare ECDP consent id (legacy forms posted "<id>_<label>"). The id must be a positive
 * integer on the ECDP consent list, whose label is used; with ECDP down only the unchanged id keeps its stored label.
 */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class EcdpConsentValueTest extends TestCase
{
    /**
     * @param array|\Exception $options
     * @return EcdpConsentValue
     */
    private function value($options)
    {
        $settings = $this->createMock(SettingsService::class);
        if ($options instanceof \Exception) {
            $settings->method('getCustomerConsentsOptions')->willThrowException($options);
        } else {
            $settings->method('getCustomerConsentsOptions')->with(1)->willReturn($options);
        }

        return new EcdpConsentValue($settings, $this->createMock(LoggerInterface::class));
    }

    /**
     * @return array
     */
    public static function postedProvider(): array
    {
        return [
            'bare id' => ['25', 25, 'Consent 25 in ECDP'],
            'legacy id_label' => ['25_Old label', 25, 'Consent 25 in ECDP'],
            'label with underscores' => ['1_Email_consent', 1, 'Email consent 2.2'],
        ];
    }

    /**
     * @dataProvider postedProvider
     * @param string $posted
     * @param int $id
     * @param string $label
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('postedProvider')]
    public function testResolvesIdAndCurrentEcdpLabel($posted, $id, $label): void
    {
        $value = $this->value([
            ['value' => 1, 'label' => 'Email consent 2.2'],
            ['value' => 25, 'label' => 'Consent 25 in ECDP'],
        ]);

        $this->assertSame([$id, $label], $value->resolve($posted, 1, 0, 'stored'));
    }

    /**
     * @return array
     */
    public static function invalidIdProvider(): array
    {
        return [
            'empty' => [''],
            'garbage' => ['abc'],
            'garbage with label' => ['abc_Email consent'],
            'zero' => ['0'],
            'negative' => ['-5'],
            'decimal' => ['2.5'],
            'trailing garbage' => ['25abc'],
        ];
    }

    /**
     * @dataProvider invalidIdProvider
     * @param string $posted
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidIdProvider')]
    public function testRejectsAnIdThatIsNotAPositiveInteger($posted): void
    {
        $settings = $this->createMock(SettingsService::class);
        $settings->expects($this->never())->method('getCustomerConsentsOptions');
        $value = new EcdpConsentValue($settings, $this->createMock(LoggerInterface::class));

        $this->expectException(LocalizedException::class);
        $value->resolve($posted, 1, 25, 'stored');
    }

    public function testRejectsAnIdMissingFromTheLoadedEcdpList(): void
    {
        $value = $this->value([['value' => 1, 'label' => 'Email consent 2.2']]);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('ExpertSender CDP consent ID 7 does not exist for this store.');
        $value->resolve('7', 1, 7, 'stored');
    }

    public function testUnchangedIdKeepsStoredLabelWhenEcdpIsUnavailable(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(2))->method('error');
        $settings = $this->createMock(SettingsService::class);
        $settings->method('getCustomerConsentsOptions')->willThrowException(new \Exception('ECDP down'));
        $value = new EcdpConsentValue($settings, $logger);

        $this->assertSame([25, 'stored'], $value->resolve('25', 1, 25, 'stored'));
        $this->assertSame([25, 'stored'], $value->resolve('25_Old label', 1, 25, 'stored'));
    }

    /**
     * @return array
     */
    public static function changedIdProvider(): array
    {
        return [
            'new consent' => ['25', 0, ''],
            'id changed' => ['26', 25, 'stored'],
            'id changed, legacy label posted' => ['26_Old label', 25, 'stored'],
        ];
    }

    /**
     * @dataProvider changedIdProvider
     * @param string $posted
     * @param int $storedId
     * @param string $storedLabel
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('changedIdProvider')]
    public function testChangedIdIsRejectedWhenEcdpIsUnavailable($posted, $storedId, $storedLabel): void
    {
        $value = $this->value(new \Exception('ECDP down'));

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('could not be loaded');
        $value->resolve($posted, 1, $storedId, $storedLabel);
    }
}
