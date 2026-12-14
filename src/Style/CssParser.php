<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Style;

use Jhuebel\Pmd\Exceptions\PmdException;

/**
 * Reads the style section: CSS syntax and a closed subset of CSS (LAYOUT.md section 3). Anything
 * outside the subset is an error (`bad-style`).
 */
final class CssParser
{
    private const MARGIN_BOXES = ['top-left', 'top-center', 'top-right', 'bottom-left', 'bottom-center', 'bottom-right'];

    public function parse(string $css): Stylesheet
    {
        $rules = [];
        $faces = [];
        $pages = [];
        $order = 0;
        foreach ($this->items($this->stripComments($css), true) as $item) {
            [$prelude, $body] = $item;
            if (str_starts_with($prelude, '@font-face')) {
                if (trim(substr($prelude, 10)) !== '') {
                    throw new PmdException('bad-style', "Unexpected \"$prelude\"");
                }
                $faces[] = $this->fontFace($body);
            } elseif (str_starts_with($prelude, '@page')) {
                $pages[] = $this->page(trim(substr($prelude, 5)), $body);
            } elseif (str_starts_with($prelude, '@')) {
                throw new PmdException('bad-style', "Unsupported at-rule \"$prelude\"");
            } else {
                $rules[] = [
                    'selectors' => Selector::parseList($prelude),
                    'decls' => $this->declarations($body, false),
                    'order' => $order++,
                ];
            }
        }
        return new Stylesheet($rules, $faces, $pages);
    }

    private function stripComments(string $css): string
    {
        $out = '';
        $n = strlen($css);
        for ($i = 0; $i < $n; $i++) {
            $c = $css[$i];
            if ($c === '"') {
                $j = strpos($css, '"', $i + 1);
                if ($j === false) {
                    throw new PmdException('bad-style', 'A string is not closed');
                }
                $out .= substr($css, $i, $j - $i + 1);
                $i = $j;
            } elseif ($c === '/' && ($css[$i + 1] ?? '') === '*') {
                $j = strpos($css, '*/', $i + 2);
                if ($j === false) {
                    throw new PmdException('bad-style', 'A comment is not closed');
                }
                $out .= ' ';
                $i = $j + 1;
            } else {
                $out .= $c;
            }
        }
        return $out;
    }

    /**
     * Splits text into `prelude { body }` blocks. At the top level a `;` is an error. Inside a block,
     * `name: value;` declarations come out as ['', 'name: value'] with no braces.
     *
     * @return list<array{0: string, 1: string}> [prelude, body]; for declarations, body is null-ish ''
     */
    private function items(string $text, bool $top): array
    {
        $items = [];
        $n = strlen($text);
        $start = 0;
        $i = 0;
        while ($i < $n) {
            $c = $text[$i];
            if ($c === '"') {
                $j = strpos($text, '"', $i + 1);
                if ($j === false) {
                    throw new PmdException('bad-style', 'A string is not closed');
                }
                $i = $j + 1;
                continue;
            }
            if ($c === '{') {
                $depth = 1;
                $j = $i + 1;
                while ($j < $n && $depth > 0) {
                    if ($text[$j] === '"') {
                        $k = strpos($text, '"', $j + 1);
                        if ($k === false) {
                            throw new PmdException('bad-style', 'A string is not closed');
                        }
                        $j = $k;
                    } elseif ($text[$j] === '{') {
                        $depth++;
                    } elseif ($text[$j] === '}') {
                        $depth--;
                    }
                    $j++;
                }
                if ($depth !== 0) {
                    throw new PmdException('bad-style', 'A block is not closed');
                }
                $items[] = [trim(substr($text, $start, $i - $start)), substr($text, $i + 1, $j - $i - 2)];
                $i = $start = $j;
                continue;
            }
            if ($c === '}') {
                throw new PmdException('bad-style', 'Unexpected "}"');
            }
            if ($c === ';') {
                if ($top) {
                    throw new PmdException('bad-style', 'Unexpected ";" outside a rule');
                }
                $items[] = ['', trim(substr($text, $start, $i - $start))];
                $i = $start = $i + 1;
                continue;
            }
            $i++;
        }
        $rest = trim(substr($text, $start));
        if ($rest !== '') {
            if ($top) {
                throw new PmdException('bad-style', "Unexpected \"$rest\"");
            }
            $items[] = ['', $rest];
        }
        return $items;
    }

    /**
     * @return array<string,mixed> property => value, later declarations replacing earlier ones
     */
    private function declarations(string $body, bool $marginBox): array
    {
        $out = [];
        foreach ($this->items($body, false) as [$prelude, $decl]) {
            if ($prelude !== '') {
                throw new PmdException('bad-style', "Unexpected block \"$prelude\"");
            }
            if ($decl === '') {
                continue;
            }
            $this->declaration($decl, $out, $marginBox);
        }
        return $out;
    }

    /** @param array<string,mixed> $out */
    private function declaration(string $decl, array &$out, bool $marginBox): void
    {
        if (!preg_match('/^([a-z-]+)\s*:\s*(.+)$/s', $decl, $m)) {
            throw new PmdException('bad-style', "Not a declaration: $decl");
        }
        if (str_contains($m[2], '!important')) {
            throw new PmdException('bad-style', 'There is no !important');
        }
        if ($marginBox && !in_array($m[1], Properties::MARGIN_BOX, true)) {
            throw new PmdException('bad-style', "A margin box cannot set {$m[1]}");
        }
        foreach (Properties::parse($m[1], $m[2]) as $k => $v) {
            $out[$k] = $v;
        }
    }

    /** @return array{family: string, asset: string, weight: int, style: string} */
    private function fontFace(string $body): array
    {
        $family = $asset = null;
        $weight = 400;
        $style = 'normal';
        foreach ($this->items($body, false) as [$prelude, $decl]) {
            if ($prelude !== '' || $decl === '') {
                if ($prelude !== '') {
                    throw new PmdException('bad-style', 'A font-face holds declarations only');
                }
                continue;
            }
            if (!preg_match('/^([a-z-]+)\s*:\s*(.+)$/s', $decl, $m)) {
                throw new PmdException('bad-style', "Not a declaration: $decl");
            }
            [, $name, $value] = $m;
            $value = trim($value);
            switch ($name) {
                case 'font-family':
                    if (!preg_match('/^"([^"\\\\\n]+)"$/', $value, $f)) {
                        throw new PmdException('bad-style', 'A font-face family is one quoted name');
                    }
                    $family = $f[1];
                    break;
                case 'src':
                    if (!preg_match('/^url\(\s*asset:([a-z0-9][a-z0-9._-]*)\s*\)$/', $value, $f)) {
                        throw new PmdException('bad-style', 'A font-face src is url(asset:<id>)');
                    }
                    $asset = $f[1];
                    break;
                case 'font-weight':
                    $weight = Properties::parse('font-weight', $value)['font-weight'];
                    break;
                case 'font-style':
                    $style = Properties::parse('font-style', $value)['font-style'];
                    break;
                default:
                    throw new PmdException('bad-style', "A font-face cannot set $name");
            }
        }
        if ($family === null || $asset === null) {
            throw new PmdException('bad-style', 'A font-face needs a font-family and a src');
        }
        return ['family' => $family, 'asset' => $asset, 'weight' => $weight, 'style' => $style];
    }

    /** @return array{first: bool, decls: array<string,mixed>, boxes: array<string,array<string,mixed>>} */
    private function page(string $selector, string $body): array
    {
        if ($selector !== '' && $selector !== ':first') {
            throw new PmdException('bad-style', "Unsupported @page selector \"$selector\"");
        }
        $first = $selector === ':first';
        $decls = [];
        $boxes = [];
        foreach ($this->items($body, false) as [$prelude, $decl]) {
            if ($prelude === '') {
                if ($decl === '') {
                    continue;
                }
                if ($first) {
                    throw new PmdException('bad-style', '@page :first holds margin boxes only');
                }
                if (!preg_match('/^(size|margin)\s*:\s*(.+)$/s', $decl, $m)) {
                    throw new PmdException('bad-style', "@page cannot set: $decl");
                }
                $decls[$m[1]] = $m[1] === 'size' ? $this->size(trim($m[2])) : $this->pageMargin(trim($m[2]));
                continue;
            }
            if (!preg_match('/^@(top|bottom)-(left|center|right)$/', $prelude, $m)) {
                throw new PmdException('bad-style', "Unsupported rule \"$prelude\" in @page");
            }
            $props = $this->declarations($decl, true);
            // Declaring a margin box again replaces the earlier one whole.
            $boxes["{$m[1]}-{$m[2]}"] = ['content' => $props['content'] ?? 'none', 'props' => array_diff_key($props, ['content' => 1])];
        }
        return ['first' => $first, 'decls' => $decls, 'boxes' => $boxes];
    }

    /** @return array{0: int|array, 1: int|array} width and height, each a named size or a length */
    private function size(string $v): array
    {
        $sizes = ['A4' => ['210mm', '297mm'], 'A5' => ['148mm', '210mm'], 'letter' => ['8.5in', '11in'], 'legal' => ['8.5in', '14in']];
        $parts = preg_split('/\s+/', $v);
        if (isset($sizes[$parts[0]]) && count($parts) <= 2) {
            $landscape = ($parts[1] ?? '') === 'landscape';
            if (count($parts) === 2 && !$landscape) {
                throw new PmdException('bad-style', "Bad page size \"$v\"");
            }
            [$w, $h] = array_map(fn ($s) => Length::parse($s), $sizes[$parts[0]]);
            return $landscape ? [$h, $w] : [$w, $h];
        }
        if (count($parts) === 2 && ($w = Length::parse($parts[0])) !== null && ($h = Length::parse($parts[1])) !== null) {
            return [$w, $h];
        }
        throw new PmdException('bad-style', "Bad page size \"$v\"");
    }

    /** @return array{0: array, 1: array, 2: array, 3: array} top, right, bottom, left */
    private function pageMargin(string $v): array
    {
        $parts = preg_split('/\s+/', $v);
        if (count($parts) > 4) {
            throw new PmdException('bad-style', 'margin takes one to four lengths');
        }
        $l = array_map(function ($p) {
            return Length::parse($p) ?? throw new PmdException('bad-style', "Bad page margin \"$p\"");
        }, $parts);
        return match (count($l)) {
            1 => [$l[0], $l[0], $l[0], $l[0]],
            2 => [$l[0], $l[1], $l[0], $l[1]],
            3 => [$l[0], $l[1], $l[2], $l[1]],
            default => $l,
        };
    }
}
