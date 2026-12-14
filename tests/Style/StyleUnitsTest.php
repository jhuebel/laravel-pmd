<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Tests\Style;

use Jhuebel\Pmd\Exceptions\PmdException;
use Jhuebel\Pmd\Style\CssParser;
use Jhuebel\Pmd\Style\Length;
use Jhuebel\Pmd\Style\NumberFormat;
use Jhuebel\Pmd\Style\PageLabels;
use Jhuebel\Pmd\Style\Selector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StyleUnitsTest extends TestCase
{
    public function test_lengths_are_whole_units_rounded_half_up(): void
    {
        $u = fn (string $s, int $em = 11000) => Length::toUnits(Length::parse($s, true), $em, 200000);
        $this->assertSame(595276, $u('210mm'));   // the A4 width the spec's samples record
        $this->assertSame(841890, $u('297mm'));
        $this->assertSame(70866, $u('25mm'));
        $this->assertSame(500, $u('0.5pt'));
        $this->assertSame(9000, $u('12px'));
        $this->assertSame(72000, $u('1in'));
        $this->assertSame(16500, $u('1.5em'));
        $this->assertSame(-125, $u('-0.125pt'));
        $this->assertSame(100000, $u('50%'));
        $this->assertSame(0, $u('0'));
    }

    public function test_rounding_is_half_up_for_every_sign(): void
    {
        for ($a = -60; $a <= 60; $a++) {
            for ($b = 1; $b <= 9; $b++) {
                $this->assertSame((int) floor($a / $b + 0.5), Length::divRound($a, $b), "$a / $b");
            }
        }
    }

    #[DataProvider('badLengths')]
    public function test_bad_lengths(string $s): void
    {
        $this->assertNull(Length::parse($s));
    }

    public static function badLengths(): iterable
    {
        yield ['12'];          // only 0 has no unit
        yield ['12 pt'];
        yield ['1.23456pt'];   // at most four decimals
        yield ['50%'];         // not where percentages are not allowed
        yield ['3ex'];
    }

    public function test_page_labels(): void
    {
        $this->assertSame('mcmxciv', PageLabels::format(1994, 'lower-roman'));
        $this->assertSame('4000', PageLabels::format(4000, 'upper-roman'));
        $labels = PageLabels::assign(5, [1 => ['style' => 'lower-roman', 'start' => null], 3 => ['style' => 'decimal', 'start' => 1]]);
        $this->assertSame(['i', 'ii', '1', '2', '3'], array_column($labels, 'label'));
        $this->assertSame(2, PageLabels::lastInRun($labels, 0));
        $this->assertSame(3, PageLabels::lastInRun($labels, 2));
        $this->assertSame(['1', '2', '3'], array_column(PageLabels::assign(3, []), 'label'));
    }

    public function test_numbers_are_shown_as_the_style_says(): void
    {
        $this->assertSame('−1.234.567,50', NumberFormat::show('-1234567.50', ',', '.', '−'));
        $this->assertSame('1 238.00', NumberFormat::show('1238.00', '.', ' '));
        $this->assertSame('123', NumberFormat::show('123', '.', ','));
        $this->assertSame('0.12345', NumberFormat::show('0.12345', '.', ','));   // digits after the point are never grouped
        $this->assertSame('not a number', NumberFormat::show('not a number', ',', '.'));
    }

    public function test_selectors_and_specificity(): void
    {
        $this->assertSame(101, Selector::parse('h1.cover')->specificity());   // 1 class, 1 type
        $this->assertSame(10100, Selector::parse('#a.b')->specificity());
        $this->assertSame(2, Selector::parse('blockquote p')->specificity());
        $this->assertCount(2, Selector::parseList('h1, h2.x'));
    }

    #[DataProvider('outsideTheSubset')]
    public function test_anything_outside_the_subset_is_bad_style(string $css): void
    {
        try {
            (new CssParser())->parse($css);
            $this->fail("Accepted: $css");
        } catch (PmdException $e) {
            $this->assertSame('bad-style', $e->errorCode);
        }
    }

    public static function outsideTheSubset(): iterable
    {
        yield 'unknown property' => ['p { colour: #000 }'];
        yield 'bad value' => ['p { font-size: 12 }'];
        yield 'pseudo-class' => ['a:hover { color: #000 }'];
        yield 'child combinator' => ['ul > li { color: #000 }'];
        yield 'attribute selector' => ['a[href] { color: #000 }'];
        yield 'at-rule' => ['@media print { p { color: #000 } }'];
        yield 'important' => ['p { color: #000 !important }'];
        yield 'left margin' => ['p { margin-left: 1pt }'];
        yield 'unquoted family' => ['p { font-family: Serif }'];
        yield 'named colour' => ['p { color: red }'];
        yield 'first has no size' => ['@page :first { size: A4 }'];
        yield 'margin box property' => ['@page { @top-left { margin: 0 } }'];
        yield 'bad counter style' => ['@page { @top-left { content: counter(page, greek) } }'];
        yield 'mark with digit' => ['table { number-group: "1" }'];
        yield 'page label range' => ['p { page-label: decimal 1000000 }'];
        yield 'font-face without src' => ['@font-face { font-family: "A" }'];
    }

    public function test_cascade_and_defaults_parse(): void
    {
        $s = (new CssParser())->parse('@page { size: letter landscape; margin: 1in 2in; @top-center { content: meta(title) " " counter(page, upper-roman); } } p.a, #b { margin: 0 auto; padding: 1pt 2pt; border: 1pt solid #abc; }');
        $this->assertSame([[110000, 'in'], [85000, 'in']], $s->pages[0]['decls']['size']);
        $this->assertSame('auto', $s->rules[0]['decls']['margin-inline-start']);
        $this->assertSame(['solid', ['len', 10000, 'pt'], '#aabbcc'], $s->rules[0]['decls']['border-top']);
        $this->assertSame([['meta', 'title'], ['text', ' '], ['page', 'upper-roman']], $s->pages[0]['boxes']['top-center']['content']);
    }
}
