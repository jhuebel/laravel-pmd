<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Tests\Unit;

use Jhuebel\Pmd\Document\Asset;
use Jhuebel\Pmd\Document\PmdDocument;
use Jhuebel\Pmd\Exceptions\PmdException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HtmlTest extends TestCase
{
    private function html(string $body, array $opts = ['wrap' => false]): string
    {
        return PmdDocument::make($body, ['title' => 't'])->html($opts);
    }

    public function test_headings_and_attributes(): void
    {
        $this->assertSame("<h2 id=\"top\" class=\"a\">Hi <em>there</em></h2>\n", $this->html('## Hi *there* {#top .a}'));
        $this->assertSame("<h1>Set {not attrs</h1>\n", $this->html('# Set {not attrs'));
    }

    public function test_inlines(): void
    {
        $this->assertSame("<p><strong>b</strong> <em>i</em> <code>a * b</code> 2 * 3 * 4</p>\n", $this->html('**b** *i* `a * b` 2 * 3 * 4'));
        $this->assertSame("<p>a<br>\nb\nc</p>\n", $this->html("a\\\nb\nc"));
        $this->assertSame("<p>*a</p>\n", $this->html('\\*a'));
        $this->assertSame("<p><em><strong>x</strong></em></p>\n", $this->html('***x***'));
    }

    public function test_links_are_safe(): void
    {
        $this->assertStringContainsString('<a href="https://x.test/a?b=1&amp;c=2">t</a>', $this->html('[t](https://x.test/a?b=1&c=2)'));
        $this->assertSame("<p>click</p>\n", $this->html('[click](javascript:alert(1))'));
        $this->assertSame("<p>x</p>\n", $this->html('[x](data:text/html;base64,AAAA)'));
        $this->assertStringNotContainsString('<script', $this->html('<script>alert(1)</script>'));
    }

    public function test_lists_and_quotes(): void
    {
        $this->assertSame("<ul>\n<li>a</li>\n<li>b\n<ul>\n<li>c</li>\n</ul>\n</li>\n</ul>\n", $this->html("- a\n- b\n  - c"));
        $this->assertSame("<ol start=\"3\">\n<li>x</li>\n</ol>\n", $this->html('3. x'));
        $this->assertSame("<blockquote>\n<p>q</p>\n</blockquote>\n", $this->html('> q'));
    }

    public function test_code_block_unescapes_section_markers(): void
    {
        $out = $this->html("```php\n\\%PMD:end\n<?php\n```");
        $this->assertSame("<pre><code class=\"language-php\">%PMD:end\n&lt;?php</code></pre>\n", $out);
    }

    public function test_table_with_alignment(): void
    {
        $out = $this->html("| A | B |\n|:--|--:|\n| 1 | 2 |");
        $this->assertStringContainsString('<th scope="col" style="text-align:left">A</th>', $out);
        $this->assertStringContainsString('<td style="text-align:right">2</td>', $out);
    }

    public function test_table_directive_joins_cells_and_captions(): void
    {
        $body = "::: table {header-columns=1}\n:: column\n:: column {type=number}\n\n| Region | 2025 | < |\n| ^ | Net | VAT |\n|:--|--:|--:|\n| N | 1 | 2 |\n\nCaption.\n:::";
        $out = $this->html($body);
        $this->assertStringContainsString('<caption>Caption.</caption>', $out);
        $this->assertStringContainsString('rowspan="2"', $out);
        $this->assertStringContainsString('colspan="2"', $out);
        $this->assertStringContainsString('<th scope="row" style="text-align:left">N</th>', $out);
        $this->assertStringContainsString('class="pmd-num"', $out);
    }

    public function test_joined_markers_are_text_outside_a_table_directive(): void
    {
        $this->assertStringContainsString('<td>&lt;</td>', $this->html("| A | B |\n|--|--|\n| 1 | < |"));
    }

    public function test_directives(): void
    {
        $out = $this->html("::: note {.warn}\nBe careful.\n:::\n\n:: page-break\n\n::: figure {#f}\n![alt](asset:i)\n\nA caption.\n:::");
        $this->assertStringContainsString('<aside class="pmd-note warn">', $out);
        $this->assertStringContainsString('<hr class="pmd-page-break">', $out);
        $this->assertStringContainsString('<figcaption>A caption.</figcaption>', $out);
    }

    public function test_inline_directive_and_language(): void
    {
        $this->assertSame("<p>The motto is <span lang=\"fr\">liberté</span>.</p>\n", $this->html('The motto is :span[liberté]{lang=fr}.'));
        $this->assertSame("<p>10:30[a] a::b[c]</p>\n", $this->html('10:30[a] a::b[c]'));
    }

    public function test_images_come_from_assets(): void
    {
        $d = PmdDocument::make('![A dot](asset:dot)')->withAsset(Asset::fromText('dot', 'image/svg+xml', '<svg/>'));
        $this->assertStringContainsString('<img src="data:image/svg+xml;base64,', $d->html(['wrap' => false]));
        $this->assertStringContainsString('pmd-missing-image', $this->html('![x](https://evil.test/a.png)'));
    }

    public function test_form_fields_show_answers(): void
    {
        $d = PmdDocument::make("N: :field{name=n}\n\n:check{name=c} ok :choice{name=s value=a} A :choice{name=s value=b} B")
            ->withFormValues(['n' => 'A"da', 'c' => true, 's' => 'b']);
        $html = $d->html(['wrap' => false]);
        $this->assertStringContainsString('value="A&quot;da"', $html);
        $this->assertStringContainsString('type="checkbox" name="c" checked', $html);
        $this->assertStringContainsString('value="b" checked', $html);
        $this->assertStringNotContainsString('value="a" checked', $html);
    }

    public function test_wrap_and_language(): void
    {
        $d = PmdDocument::make('x', ['lang' => 'pt-BR']);
        $this->assertSame("<div class=\"pmd\" lang=\"pt-BR\">\n<p>x</p>\n</div>\n", $d->html());
    }

    #[DataProvider('badBodies')]
    public function test_strict_body_errors(string $body, string $code): void
    {
        try {
            PmdDocument::make($body)->blocks();
            $this->fail('Expected an exception');
        } catch (PmdException $e) {
            $this->assertSame($code, $e->errorCode);
        }
    }

    public static function badBodies(): iterable
    {
        yield 'indented code' => ["    code", 'bad-indent'];
        yield 'star bullet' => ["* a", 'bad-list-marker'];
        yield 'plus bullet' => ["+ a", 'bad-list-marker'];
        yield 'open fence' => ["```\nx", 'unclosed-fence'];
        yield 'open directive' => ["::: note\nx", 'unclosed-directive'];
        yield 'bad attrs' => ["::: note {#a #b}\nx\n:::", 'bad-attribute'];
        yield 'lazy continuation' => ["- a\nb\n  c", 'bad-indent'];
    }
}
