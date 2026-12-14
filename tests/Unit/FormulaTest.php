<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Tests\Unit;

use Jhuebel\Pmd\Document\PmdDocument;
use Jhuebel\Pmd\Validation\Formula\Fraction;
use PHPUnit\Framework\TestCase;

final class FormulaTest extends TestCase
{
    public function test_exact_arithmetic(): void
    {
        $third = Fraction::fromDecimal('1')->div(Fraction::fromDecimal('3'));
        $this->assertSame('1.00', $third->mul(Fraction::fromDecimal('3'))->format(2));
        $this->assertSame('0.13', Fraction::fromDecimal('0.125')->format(2));
        $this->assertSame('-0.13', Fraction::fromDecimal('-0.125')->format(2));
        $this->assertSame('0.00', Fraction::fromDecimal('-0.001')->format(2));
        $this->assertSame('1238.00', Fraction::fromDecimal('1238')->format(2));
        $this->assertSame('-0.05', Fraction::fromDecimal('-0.05')->format(2));
        $this->assertSame('284.24', Fraction::fromDecimal('1292')->mul(Fraction::fromDecimal('0.22'))->format(2));
        $this->assertNull(Fraction::fromDecimal('1')->div(Fraction::fromDecimal('0')));
    }

    private function table(string $rows, string $cols = ":: column\n:: column {type=number decimals=2}\n"): PmdDocument
    {
        return PmdDocument::make("::: table\n$cols\n| Item | Amount |\n|:--|--:|\n$rows\n:::");
    }

    public function test_sum_and_named_rows(): void
    {
        $doc = $this->table("| A | 54.00 |\n| B | 1238.00 |\n| Sub | 1292.00 | {name=sub is=\"sum(above)\"}\n| VAT | 284.24 | {name=vat is=\"round(sub * 0.22, 2)\"}\n| Total | 1576.24 | {is=\"sub + vat\"}");
        $this->assertSame([], $doc->validate());
    }

    public function test_wrong_value_is_reported(): void
    {
        $doc = $this->table("| A | 54.00 |\n| Sub | 55.00 | {is=\"sum(above)\"}");
        $this->assertSame(['wrong-value'], array_map(fn ($e) => $e->code, $doc->validate()));
    }

    public function test_division_by_zero_has_no_value(): void
    {
        $cols = ":: column {name=x type=number decimals=2}\n:: column {name=y type=number decimals=2 is=\"x / 0\"}\n";
        $empty = PmdDocument::make("::: table\n$cols\n| X | Y |\n|--|--|\n| 1.00 | |\n:::");
        $full = PmdDocument::make("::: table\n$cols\n| X | Y |\n|--|--|\n| 1.00 | 0.00 |\n:::");
        $this->assertSame([], $empty->validate());
        $this->assertSame('wrong-value', $full->validate()[0]->code);
    }

    public function test_column_formula(): void
    {
        $cols = ":: column\n:: column {name=q type=number}\n:: column {name=p type=number decimals=2}\n:: column {name=net type=number decimals=2 is=\"q * p\"}\n";
        $ok = PmdDocument::make("::: table\n$cols\n| I | Q | P | N |\n|:--|--:|--:|--:|\n| a | 12 | 4.50 | 54.00 |\n:::");
        $bad = PmdDocument::make("::: table\n$cols\n| I | Q | P | N |\n|:--|--:|--:|--:|\n| a | 12 | 4.50 | 55.00 |\n:::");
        $this->assertSame([], $ok->validate());
        $this->assertSame('wrong-value', $bad->validate()[0]->code);
    }

    public function test_unknown_names_and_syntax_are_bad_formula(): void
    {
        foreach (['nope * 2', '1 +', 'sum(below)', 'above'] as $f) {
            $cols = ":: column {name=a type=number}\n:: column {name=b type=number is=\"$f\"}\n";
            $doc = PmdDocument::make("::: table\n$cols\n| A | B |\n|--|--|\n| 1 | 2 |\n:::");
            $this->assertSame('bad-formula', $doc->validate()[0]->code ?? null, $f);
        }
    }
}
