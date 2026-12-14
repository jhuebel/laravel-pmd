<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Style;

/**
 * A parsed style section.
 *
 * - rules: list of {selectors: list<Selector>, decls: array<string,mixed>, order: int}
 * - fontFaces: list of {family: string, asset: string, weight: int, style: string}
 * - pages: list of {first: bool, decls: array<string,mixed>, boxes: array<string,array{content: mixed, props: array}>}
 */
final class Stylesheet
{
    /**
     * @param list<array<string,mixed>> $rules
     * @param list<array<string,mixed>> $fontFaces
     * @param list<array<string,mixed>> $pages
     */
    public function __construct(
        public readonly array $rules = [],
        public readonly array $fontFaces = [],
        public readonly array $pages = [],
    ) {
    }

    /** This sheet after another: the other's rules come first, so these win ties. */
    public function after(self $before): self
    {
        $rules = [];
        $order = 0;
        foreach ([...$before->rules, ...$this->rules] as $r) {
            $r['order'] = $order++;
            $rules[] = $r;
        }
        return new self($rules, [...$before->fontFaces, ...$this->fontFaces], [...$before->pages, ...$this->pages]);
    }
}
