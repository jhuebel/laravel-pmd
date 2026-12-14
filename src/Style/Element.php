<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Style;

/** An element of the tree that style applies to (LAYOUT.md 3.1). */
final class Element
{
    /** @var list<Element|string> children: elements, and text as strings */
    public array $children = [];
    /** @var array<string,mixed> computed values, filled by {@see StyleResolver} */
    public array $computed = [];
    /** @var array<string,mixed> extra facts about the element (field name, cell column, ...) */
    public array $info = [];

    /** @param list<string> $classes */
    public function __construct(
        public readonly string $name,
        public readonly bool $inline,
        public readonly ?Element $parent = null,
        public readonly ?string $id = null,
        public readonly array $classes = [],
        public readonly ?int $line = null,
    ) {
    }

    public function add(Element|string $child): void
    {
        $this->children[] = $child;
    }

    /** @return \Generator<Element> this element and every element below it, depth first */
    public function walk(): \Generator
    {
        yield $this;
        foreach ($this->children as $c) {
            if ($c instanceof self) {
                yield from $c->walk();
            }
        }
    }
}
