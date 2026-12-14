<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Style;

use Jhuebel\Pmd\Document\PmdDocument;

/**
 * The cascade (LAYOUT.md 3.2, 3.3): matches rules to elements, applies specificity and source order,
 * inheritance and initial values, and turns every length into whole units.
 *
 * Computed values: a length is an int number of units; a number line-height is ['num', scaled];
 * a percentage width is ['pct', scaled] (it needs the container at layout time); `border-*` is
 * 'none' or ['solid', units, '#rrggbb']; colours are '#rrggbb'.
 */
final class StyleResolver
{
    /** Properties that apply to blocks only (3.3). Inline elements ignore them. */
    private const BLOCK_ONLY = [
        'direction', 'margin-top', 'margin-bottom', 'margin-inline-start', 'margin-inline-end',
        'padding-top', 'padding-bottom', 'padding-inline-start', 'padding-inline-end',
        'border-top', 'border-bottom', 'border-inline-start', 'border-inline-end', 'width',
        'break-before', 'break-after', 'break-inside', 'page-label',
        'column-count', 'column-gap', 'column-fill', 'column-span',
    ];

    /** Properties that also apply to form fields. */
    private const FIELD_PROPS = [
        'width', 'border-top', 'border-bottom', 'border-inline-start', 'border-inline-end',
        'padding-inline-start', 'padding-inline-end',
    ];

    private Stylesheet $sheet;

    public function __construct(Stylesheet $documentStyle)
    {
        $this->sheet = $documentStyle->after(DefaultStylesheet::get());
    }

    /** Builds the element tree of a document and computes every element's style. */
    public static function forDocument(PmdDocument $doc): Element
    {
        $style = $doc->style() ?? new Stylesheet();
        $root = ElementTree::build($doc);
        (new self($style))->resolve($root);
        return $root;
    }

    public function sheet(): Stylesheet
    {
        return $this->sheet;
    }

    public function resolve(Element $el): void
    {
        $el->computed = $this->compute($el, $el->parent?->computed);
        foreach ($el->children as $c) {
            if ($c instanceof Element) {
                $this->resolve($c);
            }
        }
    }

    /**
     * @param array<string,mixed>|null $parent
     * @return array<string,mixed>
     */
    private function compute(Element $el, ?array $parent): array
    {
        $declared = $this->cascade($el);
        $initial = Properties::initial();
        $out = [];

        // font-size first: em in every other length is the element's own computed size.
        $parentSize = $parent['font-size'] ?? Length::toUnits([$initial['font-size'][1], $initial['font-size'][2]]);
        $size = $parentSize;
        if (isset($declared['font-size'])) {
            $v = $declared['font-size'];
            $size = $v[0] === 'pct' ? Length::divRound($parentSize * $v[1], 1000000) : Length::toUnits([$v[1], $v[2]], $parentSize);
        } elseif ($parent === null) {
            $size = Length::toUnits([$initial['font-size'][1], $initial['font-size'][2]]);
        }
        $out['font-size'] = $size;

        foreach ($initial as $prop => $init) {
            if ($prop === 'font-size') {
                continue;
            }
            if (array_key_exists($prop, $declared)) {
                $out[$prop] = $this->value($prop, $declared[$prop], $size);
            } elseif (in_array($prop, Properties::INHERITED, true) && $parent !== null) {
                $out[$prop] = $parent[$prop];
            } else {
                $out[$prop] = $this->value($prop, $init, $size);
            }
        }
        return $out;
    }

    /** @return array<string,mixed> the declared values that win for an element */
    private function cascade(Element $el): array
    {
        $matched = [];
        foreach ($this->sheet->rules as $rule) {
            $best = null;
            foreach ($rule['selectors'] as $sel) {
                if ($sel->matches($el)) {
                    $best = max($best ?? 0, $sel->specificity());
                }
            }
            if ($best !== null) {
                $matched[] = [$best, $rule['order'], $rule['decls']];
            }
        }
        usort($matched, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        $out = [];
        foreach ($matched as [, , $decls]) {
            foreach ($decls as $k => $v) {
                if ($this->applies($el, $k)) {
                    $out[$k] = $v;
                }
            }
        }
        return $out;
    }

    private function applies(Element $el, string $prop): bool
    {
        if (in_array($el->name, ['tr'], true)) {
            return !in_array($prop, self::BLOCK_ONLY, true) && !str_starts_with($prop, 'margin') || $prop === 'background-color';
        }
        if (in_array($el->name, ['td', 'th'], true)) {
            return !str_starts_with($prop, 'margin') && $prop !== 'width' && !str_starts_with($prop, 'column-');
        }
        if ($el->name === 'table') {
            return !str_starts_with($prop, 'column-') || $prop === 'column-span';
        }
        if (!$el->inline || !in_array($prop, self::BLOCK_ONLY, true)) {
            return true;
        }
        if ($el->name === 'img') {
            return $prop === 'width';
        }
        if (in_array($el->name, ['field', 'check', 'choice'], true)) {
            return in_array($prop, self::FIELD_PROPS, true);
        }
        return false;
    }

    private function value(string $prop, mixed $v, int $em): mixed
    {
        if (is_array($v) && ($v[0] ?? null) === 'len') {
            return Length::toUnits([$v[1], $v[2]], $em);
        }
        if (is_array($v) && ($v[0] ?? null) === 'solid') {
            return ['solid', Length::toUnits([$v[1][1], $v[1][2]], $em), $v[2]];
        }
        return $v;
    }

    /** A line-height as units for an element's computed style. */
    public static function lineHeightUnits(array $computed): int
    {
        $lh = $computed['line-height'];
        return is_array($lh) ? Length::scale($lh[1], $computed['font-size']) : $lh;
    }
}
