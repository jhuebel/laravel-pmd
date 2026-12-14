<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Tests\Unit;

use Jhuebel\Pmd\Document\Asset;
use Jhuebel\Pmd\Document\PmdDocument;
use Jhuebel\Pmd\Exceptions\PmdException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DocumentTest extends TestCase
{
    private const SRC = "%PMD-0.1\n%PMD:meta\ntitle: Example\nauthor: Ada\nauthor: Bo\nlang: en\nkeyword: a\n%PMD:body\n# Example\n\nHello.\n%PMD:end\n";

    public function test_reads_meta(): void
    {
        $d = PmdDocument::parse(self::SRC);
        $this->assertSame('Example', $d->title());
        $this->assertSame(['Ada', 'Bo'], $d->authors());
        $this->assertSame('en', $d->language());
        $this->assertSame("# Example\n\nHello.", $d->body);
    }

    public function test_round_trips(): void
    {
        $this->assertSame(self::SRC, PmdDocument::parse(self::SRC)->toString());
    }

    public function test_make_and_serialize(): void
    {
        $d = PmdDocument::make("Hi.", ['title' => 'T', 'author' => ['A', 'B']]);
        $again = PmdDocument::parse($d->toString());
        $this->assertSame(['A', 'B'], $again->authors());
        $this->assertTrue($again->isValid());
    }

    public function test_form_values_change_only_the_form_section(): void
    {
        $src = "%PMD-0.1\n%PMD:meta\ntitle: F\n%PMD:body\nName: :field{name=n}\n\n:check{name=ok} yes\n%PMD:end\n";
        $d = PmdDocument::parse($src)->withFormValues(['n' => 'Ada', 'ok' => true]);
        $out = $d->toString();
        $this->assertStringContainsString("%PMD:form\nn: Ada\nok: yes\n", $out);
        $this->assertSame($d->body, PmdDocument::parse($out)->body);
        $this->assertTrue(PmdDocument::parse($out)->isValid());
    }

    public function test_assets(): void
    {
        $d = PmdDocument::make('![x](asset:logo)')->withAsset(Asset::fromBinary('logo', 'image/png', "\x89PNG\r\n"));
        $again = PmdDocument::parse($d->toString());
        $this->assertSame("\x89PNG\r\n", $again->assets['logo']->bytes());
        $this->assertTrue($again->isValid());
    }

    #[DataProvider('bad')]
    public function test_container_errors(string $src, string $code): void
    {
        try {
            PmdDocument::parse($src);
            $this->fail('Expected an exception');
        } catch (PmdException $e) {
            $this->assertSame($code, $e->errorCode);
        }
    }

    public static function bad(): iterable
    {
        yield 'crlf' => ["%PMD-0.1\r\n%PMD:meta\n%PMD:body\n%PMD:end\n", 'bad-encoding'];
        yield 'no header' => ["hello\n", 'bad-header'];
        yield 'no end newline' => ["%PMD-0.1\n%PMD:meta\n%PMD:body\n%PMD:end", 'missing-end'];
        yield 'body first' => ["%PMD-0.1\n%PMD:body\n%PMD:meta\n%PMD:end\n", 'section-order'];
        yield 'text after end' => ["%PMD-0.1\n%PMD:meta\n%PMD:body\n%PMD:end\nx\n", 'section-order'];
        yield 'no body' => ["%PMD-0.1\n%PMD:meta\n%PMD:end\n", 'section-order'];
        yield 'unknown section' => ["%PMD-0.1\n%PMD:meta\n%PMD:nope\n%PMD:end\n", 'bad-section'];
    }
}
