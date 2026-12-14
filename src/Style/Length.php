<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Style;

use Jhuebel\Pmd\Exceptions\PmdException;

/**
 * Lengths and units (LAYOUT.md section 2). One unit is 1/1000 of a point, every computed length is
 * a whole number of units, and every division rounds half up. All arithmetic is on integers.
 *
 * A written length is kept as `[scaled, unit]` where `scaled` is the number times 10000.
 */
final class Length
{
    /** Written unit => [numerator, denominator] of units per written unit. */
    private const UNITS = [
        'pt' => [1000, 1],
        'in' => [72000, 1],
        'px' => [750, 1],
        'mm' => [360000, 127],
        'cm' => [3600000, 127],
    ];

    /**
     * Parses `12pt`, `-0.5em`, `50%` or a bare `0`. Returns [scaled, unit], with unit '' for 0.
     *
     * @return array{0: int, 1: string}|null null when it is not a length
     */
    public static function parse(string $s, bool $allowPercent = false): ?array
    {
        if (!preg_match('/^(-?)([0-9]+)(?:\.([0-9]{1,4}))?(pt|in|px|mm|cm|em|%)?$/', $s, $m)) {
            return null;
        }
        $unit = $m[4] ?? '';
        if ($unit === '' && ((int) $m[2] !== 0 || ($m[3] ?? '') !== '' && (int) $m[3] !== 0)) {
            return null; // only 0 may be written with no unit
        }
        if ($unit === '%' && !$allowPercent) {
            return null;
        }
        if (strlen($m[2]) > 9) {
            return null;
        }
        $scaled = (int) $m[2] * 10000 + (int) str_pad($m[3] ?? '', 4, '0');
        return [$m[1] === '-' ? -$scaled : $scaled, $unit];
    }

    /** A number with at most four decimals, as a scaled integer. */
    public static function parseNumber(string $s): ?int
    {
        if (!preg_match('/^(-?)([0-9]+)(?:\.([0-9]{1,4}))?$/', $s, $m) || strlen($m[2]) > 9) {
            return null;
        }
        $scaled = (int) $m[2] * 10000 + (int) str_pad($m[3] ?? '', 4, '0');
        return $m[1] === '-' ? -$scaled : $scaled;
    }

    /**
     * Converts to whole units, rounding half up.
     *
     * @param array{0: int, 1: string} $len
     * @param int $em the element's computed font size in units, for `em`
     * @param int|null $reference the length a percentage is of, in units
     */
    public static function toUnits(array $len, int $em = 0, ?int $reference = null): int
    {
        [$scaled, $unit] = $len;
        if ($unit === '') {
            return 0;
        }
        if ($unit === 'em') {
            [$n, $d] = [$em, 1];
        } elseif ($unit === '%') {
            if ($reference === null) {
                throw new PmdException('bad-style', 'A percentage has nothing to be a share of here');
            }
            [$n, $d] = [$reference, 100];
        } else {
            [$n, $d] = self::UNITS[$unit];
        }
        return self::divRound($scaled * $n, $d * 10000);
    }

    /** `a / b` rounded half up (towards positive infinity at .5), for any sign of a and a positive b. */
    public static function divRound(int $a, int $b): int
    {
        $n = 2 * $a + $b;
        $d = 2 * $b;
        $q = intdiv($n, $d);
        return ($n % $d !== 0 && $n < 0) ? $q - 1 : $q;
    }

    /** A number multiplied by a length in units, rounded half up (for a numeric line-height). */
    public static function scale(int $scaledNumber, int $units): int
    {
        return self::divRound($scaledNumber * $units, 10000);
    }
}
