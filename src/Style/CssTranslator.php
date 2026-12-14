<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Style;

use Jhuebel\Pmd\Document\PmdDocument;

/**
 * Turns a style section into CSS for the HTML that {@see \Jhuebel\Pmd\Render\HtmlRenderer} writes,
 * scoped under `.pmd`. Fonts become data URIs of the file's own assets. Properties that only PMD
 * knows (`number-*`, `page-label`) are left out: the numbers are written as shown by the renderer.
 *
 * Page boxes become an `@page` rule, so browsers print with the page size, margins and margin boxes.
 * This is the reflowing look of the document, not PMD's fixed pages.
 */
final class CssTranslator
{
    /** Elements the renderer writes as the HTML element of the same name. */
    private const NATIVE = [
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'pre', 'blockquote', 'ul', 'ol', 'li', 'table', 'tr', 'th', 'td',
        'caption', 'hr', 'em', 'strong', 'code', 'a', 'img', 'figure', 'span',
    ];

    private const FORM = ['field' => 'input[type="text"]', 'check' => 'input[type="checkbox"]', 'choice' => 'input[type="radio"]'];

    private const PMD_ONLY = ['number-decimal', 'number-group', 'number-minus', 'page-label'];

    public function __construct(private readonly PmdDocument $doc, private readonly string $scope = '.pmd')
    {
    }

    /** @param bool $withDefaults whether the default stylesheet (LAYOUT.md 9) is part of the output */
    public function css(Stylesheet $sheet, bool $withDefaults = true): string
    {
        $all = $withDefaults ? $sheet->after(DefaultStylesheet::get()) : $sheet;
        $out = '';
        foreach ($sheet->fontFaces as $f) {
            $asset = $this->doc->assets[$f['asset']] ?? null;
            if ($asset === null) {
                continue;
            }
            $out .= sprintf(
                "@font-face{font-family:%s;src:url(%s);font-weight:%d;font-style:%s}\n",
                $this->quote($f['family']), $asset->dataUri(), $f['weight'], $f['style'],
            );
        }
        $out .= $this->page($all);
        foreach ($all->rules as $rule) {
            $decls = $this->declarations($rule['decls']);
            if ($decls === '') {
                continue;
            }
            $out .= implode(',', array_map(fn (Selector $s) => $this->selector($s), $rule['selectors'])) . '{' . $decls . "}\n";
        }
        return str_replace('<', '\\3C ', $out);
    }

    private function page(Stylesheet $all): string
    {
        $setup = PageSetup::fromSheet($all);
        $len = fn (int $units) => $this->units($units);
        $out = sprintf(
            "@page{size:%s %s;margin:%s %s %s %s",
            $len($setup->width), $len($setup->height),
            $len($setup->margins[0]), $len($setup->margins[1]), $len($setup->margins[2]), $len($setup->margins[3]),
        );
        $boxes = '';
        foreach (['top-left', 'top-center', 'top-right', 'bottom-left', 'bottom-center', 'bottom-right'] as $pos) {
            $box = $setup->box($pos, false);
            if ($box !== null) {
                $boxes .= "@$pos{" . $this->boxContent($box) . '}';
            }
        }
        $out .= ';' . $boxes . "}\n";
        $firstBoxes = '';
        foreach ($setup->firstBoxes as $pos => $box) {
            $firstBoxes .= "@$pos{" . ($box['content'] === 'none' ? 'content:none' : $this->boxContent($box)) . '}';
        }
        return $out . ($firstBoxes !== '' ? "@page:first{{$firstBoxes}}\n" : '');
    }

    /** @param array{content: mixed, props: array<string,mixed>} $box */
    private function boxContent(array $box): string
    {
        $parts = [];
        foreach ($box['content'] as [$kind, $arg]) {
            $parts[] = match ($kind) {
                'text' => $this->quote($arg),
                'meta' => $this->quote($this->doc->meta($arg)[0] ?? ''),
                default => "counter($kind" . ($arg !== '' ? ", $arg" : '') . ')',
            };
        }
        $css = 'content:' . implode(' ', $parts);
        $props = $this->declarations($box['props']);
        return $css . ($props !== '' ? ';' . $props : '');
    }

    /** @param array<string,mixed> $decls */
    private function declarations(array $decls): string
    {
        $out = [];
        foreach ($decls as $prop => $v) {
            if (in_array($prop, self::PMD_ONLY, true)) {
                continue;
            }
            $out[] = "$prop:" . $this->value($prop, $v);
        }
        return implode(';', $out);
    }

    private function value(string $prop, mixed $v): string
    {
        if (is_string($v)) {
            return $v;
        }
        if (is_int($v)) {
            return $prop === 'font-weight' || $prop === 'orphans' || $prop === 'widows' || $prop === 'column-count' ? (string) $v : (string) $v;
        }
        if ($prop === 'font-family') {
            return implode(',', array_map(fn ($n) => $this->quote($n), $v));
        }
        if ($prop === 'font-feature-settings') {
            return implode(',', array_map(fn ($f) => $this->quote($f[0]) . ' ' . $f[1], $v));
        }
        return match ($v[0]) {
            'len' => $this->scaled($v[1]) . $v[2],
            'pct' => $this->scaled($v[1]) . '%',
            'num' => $this->scaled($v[1]),
            'solid' => $this->scaled($v[1][1]) . $v[1][2] . ' solid ' . $v[2],
            default => '',
        };
    }

    private function selector(Selector $s): string
    {
        $parts = [];
        foreach ($s->compounds as $c) {
            $base = match (true) {
                $c['type'] === 'body' => $this->scope,
                $c['type'] === null => '',
                isset(self::FORM[$c['type']]) => self::FORM[$c['type']],
                in_array($c['type'], self::NATIVE, true) => $c['type'],
                default => '.pmd-' . $c['type'],
            };
            $tail = '';
            foreach ($c['classes'] as $cls) {
                $tail .= '.' . $cls;
            }
            if ($c['id'] !== null) {
                $tail .= '#' . $c['id'];
            }
            $parts[] = $base . $tail;
        }
        $joined = implode(' ', $parts);
        $scoped = preg_match('/^' . preg_quote($this->scope, '/') . '(?![A-Za-z0-9_-])/', $joined) === 1;
        return $scoped ? $joined : $this->scope . ' ' . $joined;
    }

    private function quote(string $s): string
    {
        return '"' . str_replace(['\\', '"', "\n", "\r"], ['\\\\', '\\"', ' ', ' '], $s) . '"';
    }

    /** `0.5` for 5000 and `12` for 120000. */
    private function scaled(int $scaled): string
    {
        $sign = $scaled < 0 ? '-' : '';
        $a = abs($scaled);
        $frac = rtrim(str_pad((string) ($a % 10000), 4, '0', STR_PAD_LEFT), '0');
        return $sign . intdiv($a, 10000) . ($frac !== '' ? '.' . $frac : '');
    }

    /** Units as a CSS length in points, exact to 1/1000. */
    private function units(int $units): string
    {
        $sign = $units < 0 ? '-' : '';
        $a = abs($units);
        $frac = rtrim(str_pad((string) ($a % 1000), 3, '0', STR_PAD_LEFT), '0');
        return $sign . intdiv($a, 1000) . ($frac !== '' ? '.' . $frac : '') . 'pt';
    }
}
