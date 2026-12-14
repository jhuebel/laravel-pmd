<?php

declare(strict_types=1);

namespace Jhuebel\Pmd;

use Jhuebel\Pmd\Document\PmdDocument;
use Jhuebel\Pmd\Validation\PmdError;

/** Entry point of the library. Available as the `Pmd` facade in Laravel. */
final class Pmd
{
    /** @param array<string,mixed> $htmlOptions defaults for {@see \Jhuebel\Pmd\Render\HtmlRenderer} */
    public function __construct(private readonly array $htmlOptions = [])
    {
    }

    /** @throws \Jhuebel\Pmd\Exceptions\PmdException */
    public function parse(string $source): PmdDocument
    {
        return PmdDocument::parse($source);
    }

    /** @param array<string,string|list<string>> $meta */
    public function make(string $body, array $meta = []): PmdDocument
    {
        return PmdDocument::make($body, $meta);
    }

    /**
     * HTML for a document or for PMD source.
     *
     * @param array<string,mixed> $options
     */
    public function html(PmdDocument|string $document, array $options = []): string
    {
        $doc = is_string($document) ? $this->parse($document) : $document;

        return $doc->html($options + $this->htmlOptions);
    }

    /**
     * Problems in PMD source. A file that cannot be read gives one error with the parser's code.
     *
     * @return list<PmdError>
     */
    public function check(PmdDocument|string $document): array
    {
        try {
            $doc = is_string($document) ? $this->parse($document) : $document;
        } catch (Exceptions\PmdException $e) {
            return [new PmdError($e->errorCode, $e->getMessage(), $e->sourceLine)];
        }

        return $doc->validate();
    }
}
