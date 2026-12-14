<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Style;

/** How a typed number is shown (LAYOUT.md 7.3). The body is not changed. */
final class NumberFormat
{
    /**
     * `-1234567.50` with `,` `.` and `−` becomes `−1.234.567,50`. Digits after the point are never
     * grouped, and no digit is added, dropped or changed.
     *
     * @param string|null $group null (or 'none') for no groups
     */
    public static function show(string $written, string $decimal = '.', ?string $group = null, string $minus = '-'): string
    {
        if (!preg_match('/^(-?)([0-9]+)(?:\.([0-9]+))?$/', $written, $m)) {
            return $written; // not a number: shown as written
        }
        $int = $m[2];
        if ($group !== null && $group !== 'none') {
            $int = strrev(implode($group === '' ? '' : strrev($group), str_split(strrev($int), 3)));
        }
        return ($m[1] === '-' ? $minus : '') . $int . (isset($m[3]) && $m[3] !== '' ? $decimal . $m[3] : '');
    }

    /** Shows a number cell with the properties computed for it. @param array<string,mixed> $computed */
    public static function forCell(string $written, array $computed): string
    {
        return self::show($written, $computed['number-decimal'], $computed['number-group'], $computed['number-minus']);
    }
}
