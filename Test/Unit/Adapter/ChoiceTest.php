<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Adapter;

use KramKit\DeliveryDate\Model\Adapter\Choice;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Locale\ResolverInterface;
use PHPUnit\Framework\TestCase;

final class ChoiceTest extends TestCase
{
    public function testLocalizedOptionsKeepTheirCivilDateAndSlotIdentity(): void
    {
        $locale = $this->createStub(ResolverInterface::class);
        $locale->method('getLocale')->willReturn('fr_FR');
        $labels = (new Choice($locale))->labels([
            ['date' => '2028-04-21', 'reason' => 'blackout', 'slots' => []],
            ['date' => '2028-04-22', 'reason' => '', 'slots' => [['id' => '']]],
            ['date' => '2028-04-23', 'reason' => '', 'slots' => [['id' => '16:00-17:00']]],
        ]);

        self::assertSame(['2028-04-22|', '2028-04-23|16:00-17:00'], array_keys($labels));
        self::assertStringContainsString('avr.', $labels['2028-04-22|']);
        self::assertStringContainsString('16:00', $labels['2028-04-23|16:00-17:00']);
        self::assertSame(['2028-04-22', ''], Choice::split('2028-04-22|'));
        self::assertSame(['2028-04-23', '16:00-17:00'], Choice::split('2028-04-23|16:00-17:00'));
        self::assertSame(['', ''], Choice::split(''));
    }

    public function testRejectsNonChoiceInput(): void
    {
        $this->expectException(LocalizedException::class);
        Choice::split('2028-04-23|16:00-17:00|2028-04-24');
    }
}
