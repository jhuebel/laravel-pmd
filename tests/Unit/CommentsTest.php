<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Tests\Unit;

use Jhuebel\Pmd\Document\PmdDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CommentsTest extends TestCase
{
    private function doc(string $comments): PmdDocument
    {
        $src = "%PMD-0.1\n%PMD:meta\ntitle: C\n%PMD:body\n# Report {#r}\n\nSales rose by *up 12%* in every region.\n%PMD:comments\n$comments\n%PMD:end\n";
        return PmdDocument::parse($src);
    }

    public function test_valid_comments(): void
    {
        $d = $this->doc("::: comment {#c1 at=3 quote=\"up 12%\" by=\"Sam\" date=2026-10-06}\nBefore returns?\n:::\n\n::: comment {re=c1 by=Jane}\nAfter.\n:::\n\n:: comment {at=1 quote=Report by=Sam}");
        $this->assertSame([], array_map('strval', $d->validate()));
    }

    #[DataProvider('bad')]
    public function test_bad_comments(string $comments): void
    {
        $this->assertContains('bad-comment', array_map(fn ($e) => $e->code, $this->doc($comments)->validate()));
    }

    public static function bad(): iterable
    {
        yield 'no by' => ["::: comment {at=3}\nx\n:::"];
        yield 'bad line' => ["::: comment {at=2 by=a}\nx\n:::"];
        yield 'quote absent' => [":: comment {at=3 quote=nowhere by=a}"];
        yield 'reply to nothing' => ["::: comment {re=zz by=a}\nx\n:::"];
        yield 'not a comment' => ["Just text."];
        yield 'bad date' => ["::: comment {by=a date=2026-13-40}\nx\n:::"];
    }
}
