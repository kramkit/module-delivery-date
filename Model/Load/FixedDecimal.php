<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Load;

use InvalidArgumentException;

/** @internal */
final class FixedDecimal
{
    public const SCALE = 10000;
    private const POUND_MASS_PER_UNIT = 45359237;
    private const KILOGRAM_MASS_PER_UNIT = Demand::MASS_SCALE / self::SCALE;

    public static function weightUnit(string $unit): string
    {
        return match (strtolower(trim($unit))) {
            'kg', 'kgs' => 'kgs',
            'lb', 'lbs' => 'lbs',
            default => throw new InvalidArgumentException('Use kgs or lbs as the Magento weight unit.'),
        };
    }

    public static function integer(string $value): int
    {
        if (preg_match('/\A[0-9]+\z/', $value) !== 1) {
            throw new InvalidArgumentException('Use a non-negative whole number.');
        }

        $digits = ltrim($value, '0') ?: '0';
        $number = (int)$digits;
        if ((string)$number !== $digits) {
            throw new InvalidArgumentException('The workload amount is too large.');
        }
        return $number;
    }

    public static function units(mixed $value): int
    {
        if (is_float($value)) {
            if (!is_finite($value) || $value < 0) {
                throw new InvalidArgumentException('Use a non-negative decimal number.');
            }
            $value = sprintf('%.4F', $value);
        }

        if ((!is_string($value) && !is_int($value))
            || preg_match('/\A([0-9]+)(?:\.([0-9]+))?\z/', (string)$value, $parts) !== 1
        ) {
            throw new InvalidArgumentException('Use a non-negative decimal number.');
        }

        $fraction = str_pad($parts[2] ?? '', 5, '0');
        $units = self::integer($parts[1] . substr($fraction, 0, 4));
        return self::add($units, (int)$fraction[4] >= 5 ? 1 : 0);
    }

    /** @return array{int, int} Quotient and remainder of the product divided by the given scale. */
    public static function product(int $left, int $right, int $scale = self::SCALE): array
    {
        $leftFraction = $left % $scale;
        $rightFraction = $right % $scale;
        $fraction = $leftFraction * $rightFraction;
        $whole = self::add(
            self::multiply(intdiv($left, $scale), $right),
            self::multiply($leftFraction, intdiv($right, $scale))
        );
        return [self::add($whole, intdiv($fraction, $scale)), $fraction % $scale];
    }

    /**
     * @param array{int, int} $left
     * @param array{int, int} $right
     * @return array{int, int}
     */
    public static function total(array $left, array $right): array
    {
        $remainder = $left[1] + $right[1];
        return [
            self::add(self::add($left[0], $right[0]), intdiv($remainder, self::SCALE)),
            $remainder % self::SCALE,
        ];
    }

    /** @param array{int, int} $amount The whole fixed-point units and their sub-unit remainder. */
    public static function kilograms(array $amount, string $weightUnit): int
    {
        [$whole, $fraction] = $amount;
        $multiplier = self::massPerUnit($weightUnit);
        return self::add(
            self::multiply($whole, $multiplier),
            self::round($fraction * $multiplier, self::SCALE)
        );
    }

    public static function formatMass(int $mass, string $weightUnit): string
    {
        if ($mass < 0) {
            throw new InvalidArgumentException('The workload mass must be non-negative.');
        }
        $mass = self::round($mass, self::massPerUnit($weightUnit));
        $whole = (string)intdiv($mass, self::SCALE);
        $fraction = rtrim(sprintf('%04d', $mass % self::SCALE), '0');
        return $fraction === '' ? $whole : $whole . '.' . $fraction;
    }

    public static function add(int $left, int $right): int
    {
        if ($left > PHP_INT_MAX - $right) {
            throw new InvalidArgumentException('The workload amount is too large.');
        }
        return $left + $right;
    }

    private static function multiply(int $left, int $right): int
    {
        if ($right > 0 && $left > intdiv(PHP_INT_MAX, $right)) {
            throw new InvalidArgumentException('The workload amount is too large.');
        }
        return $left * $right;
    }

    private static function massPerUnit(string $weightUnit): int
    {
        return $weightUnit === 'lbs' ? self::POUND_MASS_PER_UNIT : self::KILOGRAM_MASS_PER_UNIT;
    }

    private static function round(int $amount, int $scale): int
    {
        return intdiv($amount, $scale) + ($amount % $scale >= intdiv($scale + 1, 2) ? 1 : 0);
    }
}
