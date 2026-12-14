<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Validation\Formula;

use InvalidArgumentException;

/**
 * Parses a table formula by the grammar of SPEC 3.5.
 *
 * Nodes: [num, Fraction] [cell, name, ?row] [neg, node] [bin, op, l, r]
 *        [above, fn] [abs, node] [round, node, digits]
 */
final class Formula
{
    private int $pos = 0;
    private int $depth = 0;

    private function __construct(private readonly string $s)
    {
    }

    /** @throws InvalidArgumentException when the text is not a formula */
    public static function parse(string $source): array
    {
        if (strlen($source) > 255) {
            throw new InvalidArgumentException('A formula is at most 255 bytes long');
        }
        $p = new self($source);
        $node = $p->formula();
        $p->ws();
        if ($p->pos !== strlen($source)) {
            throw new InvalidArgumentException("Unexpected \"{$source[$p->pos]}\" in the formula");
        }
        return $node;
    }

    private function ws(): void
    {
        while (($this->s[$this->pos] ?? '') === ' ') {
            $this->pos++;
        }
    }

    private function peek(): string
    {
        $this->ws();
        return $this->s[$this->pos] ?? '';
    }

    private function formula(): array
    {
        if (++$this->depth > 32) {
            throw new InvalidArgumentException('The formula nests too deep');
        }
        $left = $this->term();
        while (($c = $this->peek()) === '+' || $c === '-') {
            $this->pos++;
            $left = ['bin', $c, $left, $this->term()];
        }
        $this->depth--;
        return $left;
    }

    private function term(): array
    {
        $left = $this->factor();
        while (($c = $this->peek()) === '*' || $c === '/') {
            $this->pos++;
            $left = ['bin', $c, $left, $this->factor()];
        }
        return $left;
    }

    private function factor(): array
    {
        $c = $this->peek();
        if ($c === '-') {
            $this->pos++;
            if (++$this->depth > 32) {
                throw new InvalidArgumentException('The formula nests too deep');
            }
            $n = ['neg', $this->factor()];
            $this->depth--;
            return $n;
        }
        if ($c === '(') {
            $this->pos++;
            $n = $this->formula();
            if ($this->peek() !== ')') {
                throw new InvalidArgumentException('Missing ")" in the formula');
            }
            $this->pos++;
            return $n;
        }
        if (preg_match('/\G([0-9]+)(\.[0-9]+)?/', $this->s, $m, 0, $this->pos)) {
            $this->pos += strlen($m[0]);
            if (strlen(str_replace('.', '', $m[0])) > Fraction::MAX_DIGITS) {
                throw new InvalidArgumentException('A number in the formula has more than 18 digits');
            }
            return ['num', Fraction::fromDecimal($m[0])];
        }
        if (preg_match('/\G[a-z][a-z0-9_]*/', $this->s, $m, 0, $this->pos)) {
            $name = $m[0];
            $this->pos += strlen($name);
            if ($this->peek() === '(' && in_array($name, ['sum', 'count', 'min', 'max', 'abs', 'round'], true)) {
                return $this->fn($name);
            }
            $row = null;
            if ($this->peek() === '@') {
                $this->pos++;
                $this->ws();
                if (!preg_match('/\G[a-z][a-z0-9_]*/', $this->s, $m2, 0, $this->pos)) {
                    throw new InvalidArgumentException('A row name must follow "@"');
                }
                $row = $m2[0];
                $this->pos += strlen($row);
            }
            return ['cell', $name, $row];
        }
        throw new InvalidArgumentException($c === '' ? 'The formula ends too soon' : "Unexpected \"$c\" in the formula");
    }

    private function fn(string $name): array
    {
        $this->pos++; // (
        if ($name === 'abs') {
            $n = $this->formula();
            $this->expect(')');
            return ['abs', $n];
        }
        if ($name === 'round') {
            $n = $this->formula();
            $this->expect(',');
            $this->ws();
            if (!preg_match('/\G[0-9]/', $this->s, $m, 0, $this->pos)) {
                throw new InvalidArgumentException('round needs a digit for its decimals');
            }
            $this->pos++;
            $this->expect(')');
            return ['round', $n, (int) $m[0]];
        }
        $this->ws();
        if (substr($this->s, $this->pos, 5) !== 'above') {
            throw new InvalidArgumentException("$name takes \"above\"");
        }
        $this->pos += 5;
        $this->expect(')');
        return ['above', $name];
    }

    private function expect(string $c): void
    {
        if ($this->peek() !== $c) {
            throw new InvalidArgumentException("Expected \"$c\" in the formula");
        }
        $this->pos++;
    }
}
