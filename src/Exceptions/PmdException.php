<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Exceptions;

use RuntimeException;

/** A file that cannot be read as PMD. The code is the spec's error name, such as `bad-indent`. */
class PmdException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly ?int $sourceLine = null)
    {
        parent::__construct($message . ($sourceLine !== null ? " (line $sourceLine)" : ''));
    }
}
