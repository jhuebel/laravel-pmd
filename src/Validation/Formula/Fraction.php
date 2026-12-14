<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Validation\Formula;

/**
 * An exact fraction, for checking table formulas (SPEC 3.5). Digits are held as decimal strings,
 * so the arithmetic needs no extension and cannot overflow.
 */
final class Fraction
{
    /** Longest numerator or denominator the spec allows, in digits. */
    public const MAX_DIGITS = 18;

    private function __construct(
        public readonly int $sign,      // -1, 0 or 1
        public readonly string $num,    // magnitude, no leading zeros
        public readonly string $den,    // magnitude, at least 1
    ) {
    }

    public static function make(int $sign, string $num, string $den = '1'): self
    {
        $num = self::norm($num);
        if ($num === '0') {
            return new self(0, '0', '1');
        }
        $g = self::gcd($num, $den);
        if ($g !== '1') {
            $num = self::dDivmod($num, $g)[0];
            $den = self::dDivmod($den, $g)[0];
        }
        return new self($sign < 0 ? -1 : 1, $num, $den);
    }

    /** Parses `-12.50`, `3` and `0.125`. */
    public static function fromDecimal(string $s): self
    {
        if (!preg_match('/^(-?)([0-9]+)(?:\.([0-9]+))?$/', $s, $m)) {
            throw new \InvalidArgumentException("Not a number: $s");
        }
        $frac = $m[3] ?? '';
        return self::make($m[1] === '-' ? -1 : 1, $m[2] . $frac, '1' . str_repeat('0', strlen($frac)));
    }

    public function isZero(): bool
    {
        return $this->sign === 0;
    }

    /** True when the numerator and denominator are within the spec's limit. */
    public function fits(): bool
    {
        return strlen($this->num) <= self::MAX_DIGITS && strlen($this->den) <= self::MAX_DIGITS;
    }

    public function neg(): self
    {
        return new self(-$this->sign, $this->num, $this->den);
    }

    public function abs(): self
    {
        return new self($this->sign === 0 ? 0 : 1, $this->num, $this->den);
    }

    public function add(self $o): self
    {
        $a = self::signed($this->sign, self::dMul($this->num, $o->den));
        $b = self::signed($o->sign, self::dMul($o->num, $this->den));
        [$sign, $mag] = self::addSigned($a, $b);
        return self::make($sign, $mag, self::dMul($this->den, $o->den));
    }

    public function sub(self $o): self
    {
        return $this->add($o->neg());
    }

    public function mul(self $o): self
    {
        return self::make($this->sign * $o->sign, self::dMul($this->num, $o->num), self::dMul($this->den, $o->den));
    }

    /** Null when dividing by zero. */
    public function div(self $o): ?self
    {
        if ($o->isZero()) {
            return null;
        }
        return self::make($this->sign * $o->sign, self::dMul($this->num, $o->den), self::dMul($this->den, $o->num));
    }

    public function compare(self $o): int
    {
        $a = self::dMul($this->num, $o->den);
        $b = self::dMul($o->num, $this->den);
        if ($this->sign !== $o->sign) {
            return $this->sign <=> $o->sign;
        }
        return $this->sign * self::dCmp($a, $b);
    }

    /** Rounded to $n decimals, half way going away from zero. */
    public function round(int $n): self
    {
        return self::make($this->sign, $this->scaledInteger($n), '1' . str_repeat('0', $n));
    }

    /** The value written with exactly $n decimals, rounded as {@see round()} does. */
    public function format(int $n): string
    {
        $q = $this->scaledInteger($n);
        if ($n > 0) {
            $q = str_pad($q, $n + 1, '0', STR_PAD_LEFT);
            $q = substr($q, 0, -$n) . '.' . substr($q, -$n);
        }
        return ($this->sign < 0 && trim($q, '0.') !== '' ? '-' : '') . $q;
    }

    /** round(|x| * 10^n), as a digit string. */
    private function scaledInteger(int $n): string
    {
        $scaled = self::dMul($this->num, '1' . str_repeat('0', $n));
        [$q, $r] = self::dDivmod($scaled, $this->den);
        if (self::dCmp(self::dMul($r, '2'), $this->den) >= 0) {
            $q = self::dAdd($q, '1');
        }
        return $q;
    }

    // --- Arithmetic on digit strings ----------------------------------------

    private static function norm(string $a): string
    {
        $a = ltrim($a, '0');
        return $a === '' ? '0' : $a;
    }

    private static function dCmp(string $a, string $b): int
    {
        return strlen($a) <=> strlen($b) ?: strcmp($a, $b) <=> 0;
    }

    private static function dAdd(string $a, string $b): string
    {
        $i = strlen($a) - 1;
        $j = strlen($b) - 1;
        $carry = 0;
        $out = '';
        while ($i >= 0 || $j >= 0 || $carry) {
            $s = ($i >= 0 ? (int) $a[$i--] : 0) + ($j >= 0 ? (int) $b[$j--] : 0) + $carry;
            $out .= (string) ($s % 10);
            $carry = intdiv($s, 10);
        }
        return self::norm(strrev($out));
    }

    /** a - b, with a >= b. */
    private static function dSub(string $a, string $b): string
    {
        $i = strlen($a) - 1;
        $j = strlen($b) - 1;
        $borrow = 0;
        $out = '';
        while ($i >= 0) {
            $d = (int) $a[$i--] - $borrow - ($j >= 0 ? (int) $b[$j--] : 0);
            $borrow = $d < 0 ? 1 : 0;
            $out .= (string) ($d + ($borrow ? 10 : 0));
        }
        return self::norm(strrev($out));
    }

    private static function dMul(string $a, string $b): string
    {
        if ($a === '0' || $b === '0') {
            return '0';
        }
        $la = strlen($a);
        $lb = strlen($b);
        $r = array_fill(0, $la + $lb, 0);
        for ($i = $la - 1; $i >= 0; $i--) {
            for ($j = $lb - 1; $j >= 0; $j--) {
                $p = (int) $a[$i] * (int) $b[$j] + $r[$i + $j + 1];
                $r[$i + $j + 1] = $p % 10;
                $r[$i + $j] += intdiv($p, 10);
            }
        }
        return self::norm(implode('', $r));
    }

    /** @return array{0: string, 1: string} quotient and remainder */
    private static function dDivmod(string $a, string $b): array
    {
        $q = '';
        $r = '0';
        foreach (str_split($a) as $d) {
            $r = self::norm($r . $d);
            $c = 0;
            while (self::dCmp($r, $b) >= 0) {
                $r = self::dSub($r, $b);
                $c++;
            }
            $q .= (string) $c;
        }
        return [self::norm($q), $r];
    }

    private static function gcd(string $a, string $b): string
    {
        while ($b !== '0') {
            [, $r] = self::dDivmod($a, $b);
            [$a, $b] = [$b, $r];
        }
        return $a;
    }

    /** @return array{0: int, 1: string} */
    private static function signed(int $sign, string $mag): array
    {
        return [$sign, $mag];
    }

    /**
     * @param array{0: int, 1: string} $a
     * @param array{0: int, 1: string} $b
     * @return array{0: int, 1: string}
     */
    private static function addSigned(array $a, array $b): array
    {
        [$sa, $ma] = $a;
        [$sb, $mb] = $b;
        if ($sa === 0) {
            return [$sb, $mb];
        }
        if ($sb === 0) {
            return [$sa, $ma];
        }
        if ($sa === $sb) {
            return [$sa, self::dAdd($ma, $mb)];
        }
        $c = self::dCmp($ma, $mb);
        if ($c === 0) {
            return [0, '0'];
        }
        return $c > 0 ? [$sa, self::dSub($ma, $mb)] : [$sb, self::dSub($mb, $ma)];
    }
}
