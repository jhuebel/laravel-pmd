<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Laravel\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use InvalidArgumentException;
use Jhuebel\Pmd\Document\PmdDocument;

/**
 * Stores PMD source in a text column and gives a PmdDocument.
 *
 *     protected $casts = ['document' => AsPmd::class];
 *
 * @implements CastsAttributes<PmdDocument, PmdDocument|string>
 */
final class AsPmd implements CastsAttributes
{
    public function get($model, string $key, $value, array $attributes): ?PmdDocument
    {
        return $value === null ? null : PmdDocument::parse((string) $value);
    }

    public function set($model, string $key, $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof PmdDocument) {
            return $value->toString();
        }
        if (is_string($value)) {
            PmdDocument::parse($value); // refuse what cannot be read
            return $value;
        }
        throw new InvalidArgumentException('Expected a PmdDocument or PMD source.');
    }
}
