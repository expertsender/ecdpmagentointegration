<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Test\Unit\Service\Resync;

use ExpertSender\Ecdp\Service\Resync\ResyncOptionsParser;
use PHPUnit\Framework\TestCase;

#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class ResyncOptionsParserTest extends TestCase
{
    /**
     * @var ResyncOptionsParser
     */
    private $parser;

    protected function setUp(): void
    {
        $this->parser = new ResyncOptionsParser();
    }

    public function testDateOnlyRangeCoversWholeDays()
    {
        $this->assertSame(
            ['from' => '2026-01-01 00:00:00', 'to' => '2026-01-31 23:59:59'],
            $this->parser->parseRange('2026-01-01', '2026-01-31')
        );
    }

    public function testDateTimeRangeIsKept()
    {
        $this->assertSame(
            ['from' => '2026-01-01 10:15:00', 'to' => '2026-01-01 12:00:30'],
            $this->parser->parseRange('2026-01-01 10:15:00', '2026-01-01 12:00:30')
        );
    }

    public function testMixedFormatsAndSameDay()
    {
        $this->assertSame(
            ['from' => '2026-03-05 00:00:00', 'to' => '2026-03-05 23:59:59'],
            $this->parser->parseRange('2026-03-05', '2026-03-05')
        );
        $this->assertSame(
            ['from' => '2026-03-05 08:00:00', 'to' => '2026-03-06 23:59:59'],
            $this->parser->parseRange(' 2026-03-05 08:00:00 ', '2026-03-06')
        );
    }

    /**
     * @dataProvider invalidProvider
     * @param string $from
     * @param string $to
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidProvider')]
    public function testInvalidInputThrows($from, $to)
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->parser->parseRange($from, $to);
    }

    /**
     * @return array
     */
    public static function invalidProvider(): array
    {
        return [
            'impossible date' => ['2026-02-30', '2026-03-01'],
            'unpadded date' => ['2026-1-1', '2026-01-31'],
            'garbage' => ['yesterday', '2026-01-31'],
            'empty' => ['', '2026-01-31'],
            'bad to' => ['2026-01-01', '31.01.2026'],
            'bad time' => ['2026-01-01 25:00:00', '2026-01-31'],
            'time without seconds' => ['2026-01-01 10:00', '2026-01-31'],
            'from after to' => ['2026-02-01', '2026-01-31'],
            'from after to same day' => ['2026-01-31 12:00:00', '2026-01-31 11:59:59']
        ];
    }

    public function testFromAfterToMessage()
    {
        try {
            $this->parser->parseRange('2026-02-01', '2026-01-31');
            $this->fail('Expected exception');
        } catch (\InvalidArgumentException $ex) {
            $this->assertNotFalse(strpos($ex->getMessage(), '--from'));
            $this->assertNotFalse(strpos($ex->getMessage(), 'after'));
        }
    }

    public function testInvalidMessageNamesOption()
    {
        try {
            $this->parser->parseRange('2026-01-01', '2026-02-30');
            $this->fail('Expected exception');
        } catch (\InvalidArgumentException $ex) {
            $this->assertNotFalse(strpos($ex->getMessage(), '--to'));
            $this->assertNotFalse(strpos($ex->getMessage(), '2026-02-30'));
        }
    }

    public function testToUtcRangeWarsawWinter()
    {
        $this->assertSame(
            ['from' => '2025-12-31 23:00:00', 'to' => '2026-01-31 22:59:59'],
            $this->parser->toUtcRange('2026-01-01 00:00:00', '2026-01-31 23:59:59', 'Europe/Warsaw')
        );
    }

    public function testToUtcRangeWarsawSummer()
    {
        $this->assertSame(
            ['from' => '2026-06-30 22:00:00', 'to' => '2026-07-31 21:59:59'],
            $this->parser->toUtcRange('2026-07-01 00:00:00', '2026-07-31 23:59:59', 'Europe/Warsaw')
        );
    }

    public function testToUtcRangeAcrossDstChange()
    {
        // 2026-03-29: Warsaw switches from UTC+1 to UTC+2.
        $this->assertSame(
            ['from' => '2026-03-27 23:00:00', 'to' => '2026-03-29 21:59:59'],
            $this->parser->toUtcRange('2026-03-28 00:00:00', '2026-03-29 23:59:59', 'Europe/Warsaw')
        );
    }

    public function testToUtcRangeUtcIsIdentity()
    {
        $this->assertSame(
            ['from' => '2026-01-01 00:00:00', 'to' => '2026-01-31 23:59:59'],
            $this->parser->toUtcRange('2026-01-01 00:00:00', '2026-01-31 23:59:59', 'UTC')
        );
    }

    public function testToUtcRangeInvalidTimezoneThrows()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->parser->toUtcRange('2026-01-01 00:00:00', '2026-01-31 23:59:59', 'Mars/Olympus');
    }
}
