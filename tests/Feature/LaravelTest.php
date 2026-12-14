<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Validator;
use Jhuebel\Pmd\Document\PmdDocument;
use Jhuebel\Pmd\Laravel\Casts\AsPmd;
use Jhuebel\Pmd\Laravel\Facades\Pmd;
use Jhuebel\Pmd\Laravel\PmdServiceProvider;
use Jhuebel\Pmd\Laravel\Rules\ValidPmd;
use Orchestra\Testbench\TestCase;

final class LaravelTest extends TestCase
{
    private const SRC = "%PMD-0.1\n%PMD:meta\ntitle: T\n%PMD:body\n# Hi\n%PMD:end\n";

    protected function getPackageProviders($app): array
    {
        return [PmdServiceProvider::class];
    }

    public function test_facade(): void
    {
        $this->assertSame("<h1>Hi</h1>\n", Pmd::html(self::SRC, ['wrap' => false]));
        $this->assertSame('T', Pmd::parse(self::SRC)->title());
        $this->assertSame([], Pmd::check(self::SRC));
        $this->assertSame('missing-end', Pmd::check("%PMD-0.1\n")[0]->code);
    }

    public function test_config_changes_rendering(): void
    {
        config(['pmd.html.heading_offset' => 1, 'pmd.html.wrap' => false]);
        $this->app->forgetInstance(\Jhuebel\Pmd\Pmd::class);
        $this->assertSame("<h2>Hi</h2>\n", Pmd::html(self::SRC));
    }

    public function test_blade_directive_and_htmlable(): void
    {
        $doc = PmdDocument::parse(self::SRC);
        $this->assertStringContainsString('<h1>Hi</h1>', Blade::render('@pmd($d)', ['d' => $doc]));
        $this->assertStringContainsString('<h1>Hi</h1>', Blade::render('{{ $d }}', ['d' => $doc]));
        $this->assertStringContainsString('<h1>Hi</h1>', Blade::render('@pmd($s)', ['s' => self::SRC]));
    }

    public function test_validation_rule(): void
    {
        $ok = Validator::make(['d' => self::SRC], ['d' => [new ValidPmd()]]);
        $bad = Validator::make(['d' => "%PMD-0.1\n%PMD:meta\n%PMD:body\n    x\n%PMD:end\n"], ['d' => [new ValidPmd()]]);
        $this->assertTrue($ok->passes());
        $this->assertTrue($bad->fails());
        $this->assertStringContainsString('bad-indent', $bad->errors()->first('d'));
    }

    public function test_cast(): void
    {
        $cast = new AsPmd();
        $doc = $cast->get(null, 'doc', self::SRC, []);
        $this->assertSame('T', $doc->title());
        $this->assertSame(self::SRC, $cast->set(null, 'doc', $doc, []));
        $this->expectException(\Jhuebel\Pmd\Exceptions\PmdException::class);
        $cast->set(null, 'doc', 'not pmd', []);
    }

    public function test_check_command(): void
    {
        $good = tempnam(sys_get_temp_dir(), 'pmd');
        $bad = tempnam(sys_get_temp_dir(), 'pmd');
        file_put_contents($good, self::SRC);
        file_put_contents($bad, "%PMD-0.1\n%PMD:meta\n%PMD:body\n* x\n%PMD:end\n");
        $this->artisan('pmd:check', ['files' => [$good]])->assertExitCode(0);
        $this->artisan('pmd:check', ['files' => [$bad]])->expectsOutputToContain('bad-list-marker')->assertExitCode(1);
        unlink($good);
        unlink($bad);
    }
}
