<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Tests\Style;

use Jhuebel\Pmd\Document\Asset;
use Jhuebel\Pmd\Document\PmdDocument;
use Jhuebel\Pmd\Exceptions\PmdException;
use Jhuebel\Pmd\Style\CssParser;
use Jhuebel\Pmd\Style\DefaultStylesheet;
use Jhuebel\Pmd\Style\Element;
use Jhuebel\Pmd\Style\FormBoxes;
use Jhuebel\Pmd\Style\ImageInfo;
use Jhuebel\Pmd\Style\PageLabels;
use Jhuebel\Pmd\Style\PageSetup;
use Jhuebel\Pmd\Style\StyleResolver;
use PHPUnit\Framework\TestCase;

final class LayoutInputsTest extends TestCase
{
    private function tree(string $body, string $style = ''): Element
    {
        return StyleResolver::forDocument(PmdDocument::make($body)->withStyle($style));
    }

    private function find(Element $root, string $name, int $n = 0): Element
    {
        $i = 0;
        foreach ($root->walk() as $el) {
            if ($el->name === $name && $i++ === $n) {
                return $el;
            }
        }
        $this->fail("No $name element");
    }

    public function test_default_stylesheet_computes_in_units(): void
    {
        $root = $this->tree("# Title\n\nText.");
        $h1 = $this->find($root, 'h1')->computed;
        $p = $this->find($root, 'p')->computed;
        $this->assertSame(22000, $h1['font-size']);              // 2em of 11pt
        $this->assertSame(700, $h1['font-weight']);
        $this->assertSame(30800, $h1['margin-top']);             // 1.4em of the heading's own size
        $this->assertSame(8800, $p['margin-top']);               // 0.8em of 11pt
        $this->assertSame(['num', 14000], $p['line-height']);    // a number is inherited as a number
        $this->assertSame(15400, StyleResolver::lineHeightUnits($p));
        $this->assertSame(['num', 12000], $h1['line-height']);
        $this->assertSame(26400, StyleResolver::lineHeightUnits($h1));
    }

    public function test_specificity_then_order(): void
    {
        $root = $this->tree('Text.', 'p { color: #111; } .a { color: #222; } p.a { color: #333; } p { color: #444; }');
        $this->assertSame('#444444', $this->find($root, 'p')->computed['color'] === '#444444' ? '#444444' : 'x');
        $root = $this->tree("::: note {.a}\nText.\n:::", 'note { color: #111; } .a { color: #222; } note { color: #333; }');
        $this->assertSame('#222222', $this->find($root, 'note')->computed['color']);
    }

    public function test_inheritance_and_non_inherited_properties(): void
    {
        $root = $this->tree("> Quote *emphasis*", 'body { color: #123; font-family: "A"; } blockquote { padding-top: 5pt; background-color: #eee; }');
        $q = $this->find($root, 'blockquote')->computed;
        $em = $this->find($root, 'em')->computed;
        $this->assertSame('#112233', $em['color']);
        $this->assertSame(['A'], $em['font-family']);
        $this->assertSame('italic', $em['font-style']);
        $this->assertSame(5000, $q['padding-top']);
        $this->assertSame(0, $this->find($root, 'p')->computed['padding-top']);        // not inherited
        $this->assertSame('transparent', $this->find($root, 'p')->computed['background-color']);
    }

    public function test_block_only_properties_do_not_apply_to_inline_elements(): void
    {
        $root = $this->tree('Text *em*.', 'em { margin-top: 9pt; color: #fff; }');
        $em = $this->find($root, 'em')->computed;
        $this->assertSame(0, $em['margin-top']);
        $this->assertSame('#ffffff', $em['color']);
    }

    public function test_cells_take_the_classes_of_their_columns_and_numbers_come_from_the_style(): void
    {
        $body = "::: table\n:: column\n:: column {.amount type=number decimals=2}\n\n| A | B |\n|--|--|\n| x | 1234.50 |\n:::";
        $root = $this->tree($body, 'td.amount { number-decimal: ","; number-group: "."; }');
        $td = $this->find($root, 'td', 1);
        $this->assertSame(',', $td->computed['number-decimal']);
        $this->assertTrue($td->info['number']);
        $this->assertSame('.', ($this->find($root, 'td', 1)->computed['number-group']));
        $this->assertSame('.', $this->find($root, 'td', 0)->computed['number-decimal']);
    }

    public function test_page_setup_from_the_default_and_the_document(): void
    {
        $doc = (new CssParser())->parse('@page { size: letter landscape; margin: 1in 2in; @bottom-center { content: counter(page, lower-roman) " of " counter(pages); } } @page :first { @bottom-center { content: none; } @top-left { content: meta(title); } }');
        $setup = PageSetup::fromSheet($doc->after(DefaultStylesheet::get()));
        $this->assertSame([792000, 612000], [$setup->width, $setup->height]);
        $this->assertSame([72000, 144000, 72000, 144000], $setup->margins);
        $this->assertSame([504000, 468000], $setup->contentSize());
        $labels = PageLabels::assign(12, []);
        $meta = fn ($k) => $k === 'title' ? 'Report' : null;
        $this->assertNull($setup->text('bottom-center', 0, $labels, $meta));           // :first takes it away
        $this->assertSame('Report', $setup->text('top-left', 0, $labels, $meta));
        $this->assertNull($setup->text('top-left', 1, $labels, $meta));                // only on the first page
        $this->assertSame('iii of 12', $setup->text('bottom-center', 2, $labels, $meta));
        $this->expectException(PmdException::class);
        $setup2 = PageSetup::fromSheet((new CssParser())->parse('@page { @top-left { content: meta(nope); } }')->after(DefaultStylesheet::get()));
        $setup2->text('top-left', 0, $labels, $meta);
    }

    public function test_a_margin_box_declared_again_replaces_the_earlier_one_whole(): void
    {
        $s = (new CssParser())->parse('@page { @top-left { content: "a"; color: #f00; } } @page { @top-left { content: "b"; } }');
        $box = PageSetup::fromSheet($s->after(DefaultStylesheet::get()))->box('top-left', false);
        $this->assertSame([['text', 'b']], $box['content']);
        $this->assertSame([], $box['props']);
    }

    public function test_image_sizes(): void
    {
        $png = "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', 40, 20) . str_repeat("\0", 5);
        $this->assertSame([30000, 15000], ImageInfo::size(Asset::fromBinary('i', 'image/png', $png)));

        $jpeg = "\xFF\xD8\xFF\xE0\x00\x04\x00\x00\xFF\xC0\x00\x0B\x08" . pack('nn', 20, 40) . "\x01\x01\x11\x00";
        $this->assertSame([30000, 15000], ImageInfo::size(Asset::fromBinary('i', 'image/jpeg', $jpeg)));

        $svg = fn (string $attrs) => Asset::fromText('i', 'image/svg+xml', "<svg xmlns=\"http://www.w3.org/2000/svg\" $attrs></svg>");
        $this->assertSame([72000, 36000], ImageInfo::size($svg('width="1in" height="0.5in"')));
        $this->assertSame([7500, 5000], ImageInfo::size($svg('width="10" height="6.6666667"')));   // read to six decimals
        $this->assertSame([75000, 30000], ImageInfo::size($svg('viewBox="0 0 100 40"')));
    }

    public function test_unreadable_images_are_errors(): void
    {
        foreach ([
            Asset::fromBinary('i', 'image/png', 'nope'),
            Asset::fromBinary('i', 'image/png', "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', 0, 20) . "\0"),
            Asset::fromBinary('i', 'image/jpeg', 'nope'),
            Asset::fromText('i', 'image/svg+xml', '<svg></svg>'),
            Asset::fromBinary('i', 'image/gif', 'GIF89a'),
        ] as $a) {
            try {
                ImageInfo::size($a);
                $this->fail("Accepted {$a->mediaType}");
            } catch (PmdException $e) {
                $this->assertSame('bad-image', $e->errorCode);
            }
        }
    }

    public function test_form_field_boxes(): void
    {
        $root = $this->tree('Name: :field{name=n} :check{name=c}', 'field { width: 40pt; }');
        $field = FormBoxes::size('field', $this->find($root, 'field')->computed);
        $check = FormBoxes::size('check', $this->find($root, 'check')->computed);
        $this->assertSame(['width' => 40000, 'height' => 15400, 'inset' => 10000], $field);
        $this->assertSame(['width' => 8800, 'height' => 8800, 'inset' => 2200], $check);   // 0.8em of 11pt
        $auto = FormBoxes::size('field', $this->find($this->tree(':field{name=n}'), 'field')->computed);
        $this->assertSame(132000, $auto['width']);                                          // 12em
    }
}
