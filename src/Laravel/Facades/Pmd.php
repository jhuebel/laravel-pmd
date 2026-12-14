<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Laravel\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static \Jhuebel\Pmd\Document\PmdDocument parse(string $source)
 * @method static \Jhuebel\Pmd\Document\PmdDocument make(string $body, array $meta = [])
 * @method static string html(\Jhuebel\Pmd\Document\PmdDocument|string $document, array $options = [])
 * @method static list<\Jhuebel\Pmd\Validation\PmdError> check(\Jhuebel\Pmd\Document\PmdDocument|string $document)
 *
 * @see \Jhuebel\Pmd\Pmd
 */
final class Pmd extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Jhuebel\Pmd\Pmd::class;
    }
}
