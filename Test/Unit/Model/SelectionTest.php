<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Model;

use KramKit\DeliveryDate\Model\Selection;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SelectionTest extends TestCase
{
    public function testOptionalAndDateOnly(): void
    {
        self::assertNull(Selection::fromInput('', '', '', false, true));
        $selection = Selection::fromInput('2028-02-29', '', "  Café\r\n東京 ", true, true);
        self::assertSame("Café\n東京", $selection->note);
        self::assertSame('', $selection->slot);
        self::assertSame('2028-02-29', $selection->date);
    }

    public function testUnicodeLimitCountsCharacters(): void
    {
        $note = str_repeat('ñ', 250);
        self::assertSame($note, Selection::fromInput('2027-01-02', '11:00-12:00', $note, true, true)->note);
    }

    #[DataProvider('invalidInput')]
    public function testRejectsInvalidInput(string $date, string $slot, string $note, bool $required, bool $allow): void
    {
        $this->expectException(LocalizedException::class);
        Selection::fromInput($date, $slot, $note, $required, $allow);
    }

    public static function invalidInput(): iterable
    {
        yield 'required' => ['', '', '', true, true];
        yield 'slot only' => ['', '10:00-11:00', '', false, true];
        yield 'note only' => ['', '', 'Sample', false, true];
        yield 'wrong format' => ['2027-1-2', '', '', true, true];
        yield 'nonexistent date' => ['2027-02-29', '', '', true, true];
        yield 'malformed window' => ['2027-01-02', 'morning', '', true, true];
        yield 'over limit' => ['2027-01-02', '', str_repeat('東', 251), true, true];
        yield 'control' => ['2027-01-02', '', "note\0", false, true];
        yield 'malformed UTF-8' => ['2027-01-02', '', "note\xff", false, true];
        yield 'markup' => ['2027-01-02', '', '<b>note</b>', false, true];
        yield 'notes disabled' => ['2027-01-02', '', 'note', false, false];
    }
}
