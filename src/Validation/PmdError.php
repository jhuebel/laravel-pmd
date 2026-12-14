<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Validation;

/** One problem found by the validator. `code` is the error name used in the spec, such as `unknown-id`. */
final class PmdError
{
    public function __construct(
        public readonly string $code,
        public readonly string $message,
        public readonly ?int $line = null,
    ) {
    }

    public function __toString(): string
    {
        return $this->code . ': ' . $this->message . ($this->line !== null ? " (body line {$this->line})" : '');
    }
}
