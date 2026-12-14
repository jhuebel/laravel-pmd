<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Tests\Style;

use Jhuebel\Pmd\Document\Asset;
use Jhuebel\Pmd\Document\PmdDocument;
use Jhuebel\Pmd\Style\FontInfo;
use Jhuebel\Pmd\Tests\Support\TestFont;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StyleCheckerTest extends TestCase
{
    private const FACE = '@font-face { font-family: "T"; src: url(asset:t); font-weight: 400; font-style: normal; }';

    /** A document with the test font, whose glyphs are the letters of "Helo wrd" and the digits. */
    private function doc(string $body, string $style = '', array $meta = ['title' => 'T'], ?string $fontChars = null): PmdDocument
    {
        $font = Asset::fromBinary('t', 'font/ttf', TestFont::make($fontChars ?? 'Helo wrd.0123456789 /•'));
        return PmdDocument::make($body, $meta)->withAsset($font)->withStyle(self::FACE . ' body { font-family: "T"; } ' . $style);
    }

    /** @return list<string> */
    private function codes(PmdDocument $d): array
    {
        return array_values(array_unique(array_map(fn ($e) => $e->code, $d->validate())));
    }

    public function test_a_good_document_is_valid(): void
    {
        $this->assertSame([], $this->doc('Hello world.')->validate());
    }

    public function test_font_reading(): void
    {
        $f = FontInfo::parse(TestFont::make('Aé€', [], 2048));
        $this->assertSame(2048, $f->unitsPerEm);
        $this->assertSame(800, $f->ascender);
        $this->assertSame(-200, $f->descender);
        $this->assertTrue($f->hasGlyph(ord('A')));
        $this->assertTrue($f->hasGlyph(0xE9));
        $this->assertTrue($f->hasGlyph(0x20AC));
        $this->assertFalse($f->hasGlyph(ord('B')));
    }

    public function test_missing_glyph(): void
    {
        $this->assertSame(['missing-glyph'], $this->codes($this->doc('Hello Z')));
    }

    public function test_every_family_is_tried_in_order(): void
    {
        $other = Asset::fromBinary('o', 'font/ttf', TestFont::make('Z'));
        $d = $this->doc('Hello Z', 'body { font-family: "T", "O"; } @font-face { font-family: "O"; src: url(asset:o); }')->withAsset($other);
        $this->assertSame([], $d->validate());
    }

    public function test_no_font_for_an_unmatched_style(): void
    {
        $this->assertSame(['no-font'], $this->codes($this->doc('Hello **world**')));          // no bold face
        $this->assertSame(['no-font'], $this->codes($this->doc('Hello', 'body { font-family: "Nope"; }')));
    }

    public function test_bold_is_found_when_a_bold_face_exists(): void
    {
        $bold = Asset::fromBinary('b', 'font/ttf', TestFont::make('Helo wrd'));
        $d = $this->doc('Hello **world**', '@font-face { font-family: "T"; src: url(asset:b); font-weight: 700; }')->withAsset($bold);
        $this->assertSame([], $d->validate());
    }

    #[DataProvider('badFonts')]
    public function test_bad_fonts(Asset $asset): void
    {
        $d = PmdDocument::make('Hello', ['title' => 'T'])->withAsset($asset)->withStyle(self::FACE . ' body { font-family: "T"; }');
        $this->assertContains('bad-font', $this->codes($d));
    }

    public static function badFonts(): iterable
    {
        yield 'not a font' => [Asset::fromBinary('t', 'font/ttf', 'hello, I am not a font')];
        yield 'wrong media type' => [Asset::fromBinary('t', 'font/woff2', TestFont::make('Helo'))];
        yield 'variable font' => [Asset::fromBinary('t', 'font/ttf', TestFont::make('Helo', ['fvar']))];
        yield 'colour font' => [Asset::fromBinary('t', 'font/ttf', TestFont::make('Helo', ['COLR']))];
        yield 'collection' => [Asset::fromBinary('t', 'font/ttf', 'ttcf' . str_repeat("\0", 20))];
    }

    public function test_unsupported_script(): void
    {
        $d = $this->doc("Hello \u{0645}", '', ['title' => 'T'], 'Helo wrd' . "\u{0645}");
        $this->assertSame(['unsupported-script'], $this->codes($d));
    }

    public function test_scripts_in_scope_are_accepted(): void
    {
        $text = "Hello \u{03b1}\u{0431}\u{05d0}\u{4e2d}\u{3042}\u{30a2}\u{d55c}";
        $this->assertSame([], $this->doc($text, '', ['title' => 'T'], 'Helo ' . mb_substr($text, 6))->validate());
    }

    public function test_reserved_names(): void
    {
        $this->assertSame(['reserved-name'], $this->codes($this->doc("::: p\nHello\n:::")));
        $this->assertContains('reserved-name', $this->codes($this->doc('Hello :em[world]{.x}.', 'em { font-style: normal; }')));
        // A table directive is the table element itself, so it is allowed. Header cells are bold by default.
        $this->assertSame([], $this->doc("::: table\n:: column\n\n| Hello |\n|--|\n| world |\n:::", 'th { font-weight: 400; }')->validate());
        $this->assertSame([], $this->doc("::: note\nHello\n:::")->validate());
    }

    public function test_unknown_meta(): void
    {
        $d = $this->doc('Hello', '@page { @bottom-center { content: meta(subject); } }');
        $this->assertSame(['unknown-meta'], $this->codes($d));
        $this->assertSame([], $this->doc('Hello', '@page { @bottom-center { content: meta(title); } }', ['title' => 'Hello'])->validate());
    }

    public function test_nested_columns(): void
    {
        $style = '.two { column-count: 2; }';
        $bad = $this->doc("::: note {.two}\n::: note {.two}\nHello\n:::\n:::", $style);
        $this->assertSame(['nested-columns'], $this->codes($bad));
        $fine = $this->doc("::: note {.two}\nHello\n:::\n\n::: note {.two}\nworld\n:::", $style);
        $this->assertSame([], $fine->validate());
        // A child that spans all the columns may have columns of its own.
        $spans = $this->doc("::: note {.two}\n::: note {.two .all}\nHello\n:::\n:::", $style . ' .all { column-span: all; }');
        $this->assertSame([], $spans->validate());
    }

    public function test_bad_image(): void
    {
        $d = $this->doc('![x](asset:i)')->withAsset(Asset::fromBinary('i', 'image/png', 'not a png'));
        $this->assertContains('bad-image', $this->codes($d));
    }

    public function test_bad_style_is_reported(): void
    {
        $this->assertSame(['bad-style'], $this->codes($this->doc('Hello', 'p { colour: red }')));
    }

    public function test_numbers_and_form_values_are_checked_in_their_style(): void
    {
        $style = 'table { number-decimal: ","; } th { font-weight: 400; }';
        $table = "::: table\n:: column\n:: column {type=number decimals=2}\n\n| Hello | world |\n|--|--|\n| wo | 1.50 |\n:::";
        $this->assertSame([], $this->doc($table, $style, ['title' => 'T'], 'Helo wrd.0123456789,')->validate());
        $this->assertSame(['missing-glyph'], $this->codes($this->doc($table, $style)));   // the font has no comma
    }

    public function test_files_without_a_style_section_are_not_held_to_it(): void
    {
        $this->assertSame([], PmdDocument::make("::: p\nHello :em[x]\n:::", ['title' => 'T'])->validate());
    }
}
