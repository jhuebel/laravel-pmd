<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Style;

use Jhuebel\Pmd\Exceptions\PmdException;

/**
 * A selector (LAYOUT.md 3.2): a compound of a type, classes and an id, or compounds joined by the
 * descendant combinator. No pseudo-classes, pseudo-elements, attribute selectors or other combinators.
 */
final class Selector
{
    /** @param list<array{type: ?string, id: ?string, classes: list<string>}> $compounds leftmost first */
    private function __construct(public readonly array $compounds, public readonly string $text)
    {
    }

    /** @return list<self> */
    public static function parseList(string $prelude): array
    {
        $out = [];
        foreach (explode(',', $prelude) as $part) {
            $out[] = self::parse(trim($part));
        }
        return $out;
    }

    public static function parse(string $s): self
    {
        if ($s === '') {
            throw new PmdException('bad-style', 'Empty selector');
        }
        $compounds = [];
        foreach (preg_split('/\s+/', $s) as $c) {
            if (!preg_match('/^([a-z][a-z0-9-]*)?((?:[.#][A-Za-z_][A-Za-z0-9_-]*)*)$/', $c, $m) || $c === '') {
                throw new PmdException('bad-style', "Unsupported selector \"$s\"");
            }
            $id = null;
            $classes = [];
            preg_match_all('/([.#])([A-Za-z_][A-Za-z0-9_-]*)/', $m[2], $parts, PREG_SET_ORDER);
            foreach ($parts as [, $kind, $name]) {
                if ($kind === '#') {
                    if ($id !== null) {
                        throw new PmdException('bad-style', "Two ids in selector \"$s\"");
                    }
                    $id = $name;
                } else {
                    $classes[] = $name;
                }
            }
            $type = ($m[1] ?? '') === '' ? null : $m[1];
            if ($type === null && $id === null && $classes === []) {
                throw new PmdException('bad-style', "Unsupported selector \"$s\"");
            }
            $compounds[] = ['type' => $type, 'id' => $id, 'classes' => $classes];
        }
        return new self($compounds, $s);
    }

    /** Specificity as ids * 10000 + classes * 100 + types, so that it sorts as one number. */
    public function specificity(): int
    {
        $ids = $classes = $types = 0;
        foreach ($this->compounds as $c) {
            $ids += $c['id'] !== null ? 1 : 0;
            $classes += count($c['classes']);
            $types += $c['type'] !== null ? 1 : 0;
        }
        return $ids * 10000 + $classes * 100 + $types;
    }

    public function matches(Element $el): bool
    {
        $i = count($this->compounds) - 1;
        if (!self::compoundMatches($this->compounds[$i], $el)) {
            return false;
        }
        $node = $el->parent;
        for ($i--; $i >= 0; $i--) {
            while ($node !== null && !self::compoundMatches($this->compounds[$i], $node)) {
                $node = $node->parent;
            }
            if ($node === null) {
                return false;
            }
            $node = $node->parent;
        }
        return true;
    }

    /** @param array{type: ?string, id: ?string, classes: list<string>} $c */
    private static function compoundMatches(array $c, Element $el): bool
    {
        if ($c['type'] !== null && $c['type'] !== $el->name) {
            return false;
        }
        if ($c['id'] !== null && $c['id'] !== $el->id) {
            return false;
        }
        foreach ($c['classes'] as $cls) {
            if (!in_array($cls, $el->classes, true)) {
                return false;
            }
        }
        return true;
    }
}
