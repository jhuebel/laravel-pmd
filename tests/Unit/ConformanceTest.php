<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Tests\Unit;

use Jhuebel\Pmd\Pmd;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Runs the sample files of the PMD spec repository (MIT licence, github.com/portable-markdown/spec). */
final class ConformanceTest extends TestCase
{
    public static function invalid(): iterable
    {
        foreach (glob(__DIR__ . '/../fixtures/invalid/*.pmd') as $f) {
            yield basename($f, '.pmd') => [$f];
        }
    }

    #[DataProvider('invalid')]
    public function test_each_invalid_file_reports_its_error(string $file): void
    {
        $want = basename($file, '.pmd');
        if ($want === 'stale-layout') {
            $this->markTestSkipped('Needs a layout engine.');
        }
        $codes = array_map(fn ($e) => $e->code, (new Pmd())->check((string) file_get_contents($file)));
        $this->assertContains($want, $codes, "Got: " . implode(',', $codes));
    }

    public function test_minimal_file_is_valid(): void
    {
        $this->assertSame([], (new Pmd())->check((string) file_get_contents(__DIR__ . '/../fixtures/valid/minimal.pmd')));
    }

    /** Set PMD_SPEC_SAMPLES to a checkout's samples/ directory to run the full-size samples too. */
    public function test_full_samples_are_valid(): void
    {
        $dir = getenv('PMD_SPEC_SAMPLES');
        if (!$dir || !is_dir($dir)) {
            $this->markTestSkipped('PMD_SPEC_SAMPLES is not set.');
        }
        foreach (glob("$dir/*.pmd") as $f) {
            $errors = (new Pmd())->check((string) file_get_contents($f));
            $this->assertSame([], array_map('strval', $errors), basename($f));
        }
    }
}
