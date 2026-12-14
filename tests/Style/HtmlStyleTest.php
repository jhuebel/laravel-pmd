<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Tests\Style;

use Jhuebel\Pmd\Document\Asset;
use Jhuebel\Pmd\Document\PmdDocument;
use Jhuebel\Pmd\Tests\Support\TestFont;
use PHPUnit\Framework\TestCase;

final class HtmlStyleTest extends TestCase
{
    private function doc(string $body, string $style): PmdDocument
    {
        return PmdDocument::make($body, ['title' => 'Hello'])->withStyle($style);
    }

    public function test_no_style_section_means_no_style_element_and_unchanged_output(): void
    {
        $html = PmdDocument::make('# Hi')->html();
        $this->assertStringNotContainsString('<style>', $html);
        $this->assertStringContainsString('<h1>Hi</h1>', $html);
        $this->assertStringContainsString('<style>', PmdDocument::make('# Hi')->html(['style' => true]));
        $this->assertStringNotContainsString('<style>', $this->doc('# Hi', 'h1 { color: #f00; }')->html(['style' => false]));
    }

    public function test_style_is_scoped_and_translated(): void
    {
        $html = $this->doc("# Hi\n\n::: note {#n .wide}\nText\n:::", 'body { font-size: 12pt; } h1.big, note.wide p { color: #f00; } #n { margin: 0 auto; } @page { size: A5; margin: 10mm; @bottom-center { content: counter(page) " / " counter(pages); } }')->html();
        $this->assertStringContainsString('.pmd{font-size:12pt}', $html);
        $this->assertStringContainsString('.pmd h1.big,.pmd .pmd-note.wide p{color:#ff0000}', $html);
        $this->assertStringContainsString('.pmd #n{margin-top:0;margin-bottom:0;margin-inline-start:auto;margin-inline-end:auto}', $html);
        $this->assertStringContainsString('@page{size:419.528pt 595.276pt;margin:28.346pt 28.346pt 28.346pt 28.346pt;@bottom-center{content:counter(page) " / " counter(pages)}}', $html);
        $this->assertStringContainsString('<aside id="n" class="pmd-note wide">', $html);
    }

    public function test_fonts_come_from_the_files_own_assets(): void
    {
        $font = Asset::fromBinary('f', 'font/ttf', TestFont::make('Hi'));
        $html = $this->doc('Hi', '@font-face { font-family: "F"; src: url(asset:f); font-weight: 700; font-style: italic; }')->withAsset($font)->html();
        $this->assertMatchesRegularExpression('/@font-face\{font-family:"F";src:url\(data:font\/ttf;base64,[A-Za-z0-9+\/=]+\);font-weight:700;font-style:italic\}/', $html);
        $this->assertDoesNotMatchRegularExpression('/url\((?!data:)/', $html);   // nothing is fetched from outside
    }

    public function test_style_cannot_break_out_of_the_style_element(): void
    {
        $html = $this->doc('Hi', '@page { @top-left { content: "</style><script>alert(1)</script>"; } }')->html();
        $this->assertSame(1, substr_count($html, '</style>'));
        $this->assertStringNotContainsString('<script>', $html);
    }

    public function test_typed_numbers_are_shown_as_the_style_says(): void
    {
        $body = "::: table\n:: column\n:: column {type=number decimals=2}\n\n| Item | Net |\n|:--|--:|\n| Toner | 1238.00 |\n| Return | -1234567.50 |\n:::";
        $html = $this->doc($body, 'table { number-decimal: ","; number-group: "."; number-minus: "−"; }')->html(['wrap' => true]);
        $this->assertStringContainsString('>1.238,00</td>', $html);
        $this->assertStringContainsString('>−1.234.567,50</td>', $html);
        $this->assertStringContainsString('>Net</th>', $html);                   // header cells are shown as written
        $this->assertStringContainsString('>1238.00</td>', PmdDocument::make($body)->html());   // no style: as written
    }

    public function test_a_bad_style_section_does_not_stop_the_document_showing(): void
    {
        $html = $this->doc('# Hi', 'h1 { colour: red }')->html();
        $this->assertStringContainsString('<h1>Hi</h1>', $html);
        $this->assertStringNotContainsString('<style>', $html);
    }
}
