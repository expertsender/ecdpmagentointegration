<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Test\Unit\Ui;

use ExpertSender\Ecdp\Service\SettingsService;
use ExpertSender\Ecdp\Ui\Component\Consent\Form\Column\EcdpId\Options;
use Magento\Framework\App\RequestInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Option values are the bare ECDP consent ids, so the stored ecdp_id preselects its option on edit.
 */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class ConsentEcdpIdOptionsTest extends TestCase
{
    public function testOptionValuesAreTheStoredEcdpIds(): void
    {
        $settings = $this->createMock(SettingsService::class);
        $settings->method('getCustomerConsentsOptions')->with(1)->willReturn([
            ['value' => 1, 'label' => 'Email consent 2.2'],
            ['value' => 25, 'label' => 'Consent 25'],
        ]);
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->with('store')->willReturn('1');

        $options = (new Options($settings, $this->createMock(LoggerInterface::class), $request))->toOptionArray();

        $this->assertSame(
            [['value' => '1', 'label' => 'Email consent 2.2'], ['value' => '25', 'label' => 'Consent 25']],
            $options
        );
    }
}
