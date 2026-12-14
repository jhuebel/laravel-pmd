<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Validation\Formula;

use InvalidArgumentException;
use Jhuebel\Pmd\Support\Attributes;

/**
 * Checks the formulas of one `table` directive: that they read, that they name cells the table has
 * (`bad-formula`), and that every cell holds what its formula gives (`wrong-value`).
 */
final class FormulaChecker
{
    /** @var list<array{type: string, decimals: int, name: ?string, is: ?array}> */
    private array $cols = [];
    /** @var array<string,int> */
    private array $colIndex = [];
    /** @var array<string,int> */
    private array $rowIndex = [];
    /** @var list<array<string,mixed>> */
    private array $rows = [];
    /** @var list<?array> parsed row formulas */
    private array $rowFormulas = [];
    /** @var callable(string,string,?int):void */
    private $report;

    /**
     * @param list<array<string,mixed>> $columnLines the `column` leaf directives
     * @param array<string,mixed> $table the table block
     * @param callable(string,string,?int):void $report code, message, line
     */
    public function check(array $columnLines, array $table, callable $report): void
    {
        $this->report = $report;
        $this->rows = $table['body'];
        if ($columnLines === []) {
            return;
        }

        foreach ($columnLines as $i => $c) {
            /** @var ?Attributes $a */
            $a = $c['attrs'];
            $is = null;
            if ($a?->has('is')) {
                $is = $this->parse((string) $a->get('is'), $c['line']);
            }
            $type = $a?->get('type') ?? 'text';
            $this->cols[$i] = ['type' => $type, 'decimals' => (int) ($a?->get('decimals') ?? 0), 'name' => $a?->get('name'), 'is' => $is];
            if ($a?->has('name')) {
                $this->colIndex[(string) $a->get('name')] = $i;
            }
        }
        foreach ($this->rows as $r => $row) {
            $a = $row['attrs'];
            $this->rowFormulas[$r] = $a?->has('is') ? $this->parse((string) $a->get('is'), $row['line']) : null;
            if ($a?->has('name')) {
                $this->rowIndex[(string) $a->get('name')] = $r;
            }
        }

        // Names must exist.
        foreach ($this->cols as $i => $col) {
            if ($col['is'] !== null && !$this->names($col['is'], false, $columnLines[$i]['line'])) {
                $this->cols[$i]['is'] = null;
            }
        }
        foreach ($this->rowFormulas as $r => $f) {
            if ($f !== null && !$this->names($f, true, $this->rows[$r]['line'])) {
                $this->rowFormulas[$r] = null;
            }
        }

        foreach ($this->rows as $r => $row) {
            foreach ($row['cells'] as $c => $cell) {
                if ($cell['hidden'] || ($this->cols[$c]['type'] ?? '') !== 'number') {
                    continue;
                }
                if ($this->rowFormulas[$r] !== null) {
                    if ($cell['raw'] !== '') {
                        $this->verify($this->rowFormulas[$r], $r, $c, true);
                    }
                } elseif ($this->cols[$c]['is'] !== null && ($row['attrs']?->has('is') !== true)) {
                    $this->verify($this->cols[$c]['is'], $r, $c, false);
                }
            }
        }
    }

    private function parse(string $text, int $line): ?array
    {
        try {
            return Formula::parse($text);
        } catch (InvalidArgumentException $e) {
            ($this->report)('bad-formula', $e->getMessage() . " in \"$text\"", $line);
            return null;
        }
    }

    /** Checks that the names of a formula are cells of the table. */
    private function names(array $node, bool $isRow, int $line): bool
    {
        switch ($node[0]) {
            case 'cell':
                [, $name, $row] = $node;
                if ($row !== null) {
                    if (!isset($this->colIndex[$name]) || !isset($this->rowIndex[$row])) {
                        ($this->report)('bad-formula', "The table has no cell \"$name@$row\"", $line);
                        return false;
                    }
                    return $this->isNumber($this->colIndex[$name], $name, $line);
                }
                if ($isRow) {
                    if (!isset($this->rowIndex[$name])) {
                        ($this->report)('bad-formula', "The table has no row named \"$name\"", $line);
                        return false;
                    }
                    return true;
                }
                if (!isset($this->colIndex[$name])) {
                    ($this->report)('bad-formula', "The table has no column named \"$name\"", $line);
                    return false;
                }
                return $this->isNumber($this->colIndex[$name], $name, $line);
            case 'above':
                if (!$isRow) {
                    ($this->report)('bad-formula', '"above" belongs to a row formula', $line);
                    return false;
                }
                return true;
            case 'neg':
            case 'abs':
            case 'round':
                return $this->names($node[1], $isRow, $line);
            case 'bin':
                return $this->names($node[2], $isRow, $line) && $this->names($node[3], $isRow, $line);
        }
        return true;
    }

    private function isNumber(int $col, string $name, int $line): bool
    {
        if (($this->cols[$col]['type'] ?? '') !== 'number') {
            ($this->report)('bad-formula', "The column \"$name\" is not a number column", $line);
            return false;
        }
        return true;
    }

    private function verify(array $formula, int $r, int $c, bool $isRow): void
    {
        $line = $this->rows[$r]['line'];
        $raw = $this->rows[$r]['cells'][$c]['raw'];
        try {
            $value = $this->eval($formula, $r, $c, $isRow);
            $decimals = $this->cols[$c]['decimals'];
            if ($value !== null) {
                $rounded = $value->round($decimals);
                if (!$rounded->fits()) {
                    throw new InvalidArgumentException('A rounded result has more than 18 digits');
                }
            }
        } catch (InvalidArgumentException $e) {
            ($this->report)('bad-formula', $e->getMessage(), $line);
            return;
        }
        if ($value === null) {
            if ($raw !== '') {
                ($this->report)('wrong-value', "The formula has no value, so the cell must be empty, not \"$raw\"", $line);
            }
            return;
        }
        $expected = $value->format($decimals);
        if ($raw !== $expected) {
            ($this->report)('wrong-value', "The cell holds \"$raw\" but its formula gives \"$expected\"", $line);
        }
    }

    /** @return ?Fraction null when there is no value */
    private function eval(array $n, int $r, int $c, bool $isRow): ?Fraction
    {
        $v = match ($n[0]) {
            'num' => $n[1],
            'cell' => $this->cellValue($n, $r, $c, $isRow),
            'neg' => $this->eval($n[1], $r, $c, $isRow)?->neg(),
            'abs' => $this->eval($n[1], $r, $c, $isRow)?->abs(),
            'round' => $this->eval($n[1], $r, $c, $isRow)?->round($n[2]),
            'above' => $this->above($n[1], $r, $c),
            'bin' => $this->binary($n, $r, $c, $isRow),
        };
        if ($v !== null && !$v->fits()) {
            throw new InvalidArgumentException('A value in the formula is too large');
        }
        return $v;
    }

    private function binary(array $n, int $r, int $c, bool $isRow): ?Fraction
    {
        $a = $this->eval($n[2], $r, $c, $isRow);
        $b = $this->eval($n[3], $r, $c, $isRow);
        if ($a === null || $b === null) {
            return null;
        }
        return match ($n[1]) {
            '+' => $a->add($b),
            '-' => $a->sub($b),
            '*' => $a->mul($b),
            '/' => $a->div($b),
        };
    }

    private function cellValue(array $n, int $r, int $c, bool $isRow): ?Fraction
    {
        [, $name, $row] = $n;
        if ($row !== null) {
            return $this->at($this->rowIndex[$row], $this->colIndex[$name]);
        }
        return $isRow ? $this->at($this->rowIndex[$name], $c) : $this->at($r, $this->colIndex[$name]);
    }

    private function at(int $r, int $c): ?Fraction
    {
        $cell = $this->rows[$r]['cells'][$c] ?? null;
        if ($cell === null || $cell['hidden'] || $cell['raw'] === '') {
            return null;
        }
        try {
            return Fraction::fromDecimal($cell['raw']);
        } catch (InvalidArgumentException) {
            return null; // reported as bad-cell
        }
    }

    private function above(string $fn, int $r, int $c): ?Fraction
    {
        $start = 0;
        for ($k = $r - 1; $k >= 0; $k--) {
            if ($this->rowFormulas[$k] !== null || ($this->rows[$k]['attrs']?->has('is') ?? false)) {
                $start = $k + 1;
                break;
            }
        }
        $values = [];
        for ($k = $start; $k < $r; $k++) {
            $v = $this->at($k, $c);
            if ($v !== null) {
                $values[] = $v;
            }
        }
        switch ($fn) {
            case 'sum':
                $sum = Fraction::make(0, '0');
                foreach ($values as $v) {
                    $sum = $sum->add($v);
                }
                return $sum;
            case 'count':
                return Fraction::make(1, (string) count($values));
            default:
                if ($values === []) {
                    return null;
                }
                $best = $values[0];
                foreach ($values as $v) {
                    if (($fn === 'min' && $v->compare($best) < 0) || ($fn === 'max' && $v->compare($best) > 0)) {
                        $best = $v;
                    }
                }
                return $best;
        }
    }
}
