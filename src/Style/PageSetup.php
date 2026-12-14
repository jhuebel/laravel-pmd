<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Style;

use Jhuebel\Pmd\Exceptions\PmdException;

/**
 * The page's size, margins and margin boxes (LAYOUT.md 3.6), from the `@page` rules in order: the
 * default stylesheet's first, then the document's. A later size or margin replaces the earlier one,
 * and a margin box declared again replaces the earlier one whole.
 */
final class PageSetup
{
    /** @param array{0:int,1:int,2:int,3:int} $margins top, right, bottom, left, in units */
    private function __construct(
        public readonly int $width,
        public readonly int $height,
        public readonly array $margins,
        /** @var array<string,array{content: mixed, props: array<string,mixed>}> */
        public readonly array $boxes,
        /** @var array<string,array{content: mixed, props: array<string,mixed>}> */
        public readonly array $firstBoxes,
    ) {
    }

    /** @param Stylesheet $sheet the document's style placed after the default stylesheet */
    public static function fromSheet(Stylesheet $sheet): self
    {
        $size = null;
        $margin = null;
        $boxes = [];
        $first = [];
        foreach ($sheet->pages as $page) {
            if ($page['first']) {
                $first = [...$first, ...$page['boxes']];
                continue;
            }
            $size = $page['decls']['size'] ?? $size;
            $margin = $page['decls']['margin'] ?? $margin;
            $boxes = [...$boxes, ...$page['boxes']];
        }
        $toUnits = fn (array $l) => Length::toUnits($l, 0);
        [$w, $h] = array_map($toUnits, $size ?? throw new PmdException('bad-style', 'No page size'));
        $m = array_map($toUnits, $margin ?? [[0, ''], [0, ''], [0, ''], [0, '']]);

        return new self($w, $h, [$m[0], $m[1], $m[2], $m[3]], $boxes, $first);
    }

    /** The content area: width and height inside the margins. @return array{0: int, 1: int} */
    public function contentSize(): array
    {
        return [$this->width - $this->margins[1] - $this->margins[3], $this->height - $this->margins[0] - $this->margins[2]];
    }

    /** The box used at a position, with `@page :first` replacing the general box on the first page. */
    public function box(string $position, bool $firstPage): ?array
    {
        $b = ($firstPage ? ($this->firstBoxes[$position] ?? null) : null) ?? ($this->boxes[$position] ?? null);
        return $b === null || $b['content'] === 'none' ? null : $b;
    }

    /** Every `meta(<key>)` that margin boxes use, so a checker can report `unknown-meta`. @return list<string> */
    public function metaKeys(): array
    {
        $keys = [];
        foreach ([...$this->boxes, ...$this->firstBoxes] as $b) {
            foreach (is_array($b['content']) ? $b['content'] : [] as [$kind, $arg]) {
                if ($kind === 'meta') {
                    $keys[] = $arg;
                }
            }
        }
        return array_values(array_unique($keys));
    }

    /**
     * The text of a margin box on a page.
     *
     * @param array<int,array{number:int,label:string,style:string,run:int}> $labels from {@see PageLabels::assign()}
     * @param callable(string):?string $meta first value of a meta key
     * @param int $pageIndex 0-based index in $labels
     * @throws PmdException `unknown-meta`
     */
    public function text(string $position, int $pageIndex, array $labels, callable $meta): ?string
    {
        $box = $this->box($position, $pageIndex === 0);
        if ($box === null) {
            return null;
        }
        $out = '';
        foreach ($box['content'] as [$kind, $arg]) {
            $style = $labels[$pageIndex]['style'];
            switch ($kind) {
                case 'text':
                    $out .= $arg;
                    break;
                case 'page':
                    $out .= PageLabels::format($labels[$pageIndex]['number'], $arg ?: $style);
                    break;
                case 'pages':
                    $out .= PageLabels::format(PageLabels::lastInRun($labels, $pageIndex), $arg ?: $style);
                    break;
                case 'meta':
                    $out .= $meta($arg) ?? throw new PmdException('unknown-meta', "The meta section has no \"$arg\"");
                    break;
            }
        }
        return $out;
    }
}
