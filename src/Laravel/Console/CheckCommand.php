<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Laravel\Console;

use Illuminate\Console\Command;
use Jhuebel\Pmd\Pmd;

final class CheckCommand extends Command
{
    protected $signature = 'pmd:check {files* : .pmd files to check}';

    protected $description = 'Check that .pmd files are valid Portable Markdown';

    public function handle(Pmd $pmd): int
    {
        $failed = false;
        foreach ($this->argument('files') as $file) {
            if (!is_file($file)) {
                $this->error("$file: no such file");
                $failed = true;
                continue;
            }
            $errors = $pmd->check((string) file_get_contents($file));
            if ($errors === []) {
                $this->line("<info>ok</info> $file");
                continue;
            }
            $failed = true;
            foreach ($errors as $e) {
                $this->line("<error>$file</error> $e");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
