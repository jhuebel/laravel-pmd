<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Render;

use Jhuebel\Pmd\Document\PmdDocument;
use Jhuebel\Pmd\Style\NumberFormat;
use Jhuebel\Pmd\Support\Attributes;

/**
 * Renders a document's body as HTML that reflows. PMD's fixed page layout (the style and layout
 * sections) is not applied; that is the job of a PMD viewer.
 *
 * Options:
 *  - wrap (bool, true): wrap the output in `<div class="pmd">`
 *  - heading_offset (int, 0): added to every heading level, up to h6
 *  - allowed_schemes (list<string>, http https mailto tel): other link schemes lose their href
 *  - page_ref_label (string, "→"): text of a page reference, which has no page number without layout
 *  - style ('auto'|true|false, 'auto'): write the document's style section as scoped CSS in a `<style>`
 *    element and show typed numbers as the style says. 'auto' does so when the file has a style section;
 *    true also does it for a file without one, using the default stylesheet. Needs `wrap`.
 */
final class HtmlRenderer
{
    /** @var array<string,mixed> */
    private array $options;
    private PmdDocument $doc;
    /** @var array<string,string> */
    private array $form = [];
    /** @var array<string,array<string,mixed>> computed style of cells by "line:column" when style is on */
    private array $cellStyle = [];

    /** @param array<string,mixed> $options */
    public function __construct(array $options = [])
    {
        $this->options = $options + [
            'wrap' => true,
            'heading_offset' => 0,
            'allowed_schemes' => ['http', 'https', 'mailto', 'tel'],
            'page_ref_label' => '→',
            'style' => 'auto',
        ];
    }

    public function render(PmdDocument $doc): string
    {
        $this->doc = $doc;
        $this->form = $doc->formValues();
        $this->cellStyle = [];
        $css = $this->styleCss($doc);
        $html = $this->blocks($doc->blocks(), null);
        if (!$this->options['wrap']) {
            return $html;
        }
        $lang = $doc->language();
        return ($css !== '' ? "<style>\n" . $css . "</style>\n" : '') . '<div class="pmd"' . ($lang !== null ? ' lang="' . $this->e($lang) . '"' : '') . ">\n" . $html . "</div>\n";
    }

    /** CSS for the document's style section, or '' when style is off. */
    private function styleCss(PmdDocument $doc): string
    {
        $mode = $this->options['style'];
        if ($mode === false || ($mode === 'auto' && $doc->style === null)) {
            return '';
        }
        try {
            $sheet = $doc->style() ?? new \Jhuebel\Pmd\Style\Stylesheet();
            $root = \Jhuebel\Pmd\Style\StyleResolver::forDocument($doc);
            $css = (new \Jhuebel\Pmd\Style\CssTranslator($doc))->css($sheet);
        } catch (\Jhuebel\Pmd\Exceptions\PmdException) {
            return ''; // a bad style section: the document is still shown, unstyled
        }
        foreach ($root->walk() as $el) {
            if (($el->info['number'] ?? false) && $el->line !== null) {
                $this->cellStyle[$el->line . ':' . $el->info['column']] = $el->computed;
            }
        }
        return $css;
    }

    /** @param list<array<string,mixed>> $blocks */
    private function blocks(array $blocks, ?string $context): string
    {
        $out = '';
        foreach ($blocks as $b) {
            $out .= $this->block($b);
        }
        return $out;
    }

    /** @param array<string,mixed> $b */
    private function block(array $b): string
    {
        switch ($b['t']) {
            case 'heading':
                $lvl = min(6, max(1, $b['level'] + (int) $this->options['heading_offset']));
                return "<h$lvl" . $this->attrs($b['attrs']) . '>' . $this->inlines($b['c']) . "</h$lvl>\n";
            case 'para':
                return '<p>' . $this->inlines($b['c']) . "</p>\n";
            case 'code':
                $cls = $b['info'] !== '' ? ' class="language-' . $this->e(explode(' ', $b['info'])[0]) . '"' : '';
                return '<pre><code' . $cls . '>' . $this->e($b['text']) . "</code></pre>\n";
            case 'quote':
                return "<blockquote>\n" . $this->blocks($b['children'], null) . "</blockquote>\n";
            case 'rule':
                return "<hr>\n";
            case 'list':
                $tag = $b['ordered'] ? 'ol' : 'ul';
                $start = ($b['ordered'] && $b['start'] !== 1) ? ' start="' . (int) $b['start'] . '"' : '';
                $out = "<$tag$start>\n";
                foreach ($b['items'] as $item) {
                    $out .= '<li>' . $this->tightItem($item['children']) . "</li>\n";
                }
                return $out . "</$tag>\n";
            case 'table':
                return $this->table($b, null);
            case 'dir':
                return $this->directive($b);
            case 'leaf':
                return $b['name'] === 'page-break' ? '<hr class="pmd-page-break">' . "\n" : '';
        }
        return '';
    }

    /** @param list<array<string,mixed>> $children */
    private function tightItem(array $children): string
    {
        $rest = array_slice($children, 1);
        if (($children[0]['t'] ?? '') === 'para' && array_filter($rest, fn ($c) => $c['t'] !== 'list') === []) {
            return $this->inlines($children[0]['c']) . ($rest === [] ? '' : "\n" . $this->blocks($rest, null));
        }
        return "\n" . $this->blocks($children, null);
    }

    /** @param array<string,mixed> $b */
    private function directive(array $b): string
    {
        $name = $b['name'];
        $a = $b['attrs'];
        if ($name === 'table') {
            return $this->tableDirective($b);
        }
        if ($name === 'figure') {
            $children = $b['children'];
            $caption = '';
            $last = end($children);
            if ($last !== false && $last['t'] === 'para' && count($children) > 1) {
                array_pop($children);
                $caption = '<figcaption>' . $this->inlines($last['c']) . "</figcaption>\n";
            }
            return '<figure' . $this->attrs($a) . ">\n" . $this->blocks($children, null) . $caption . "</figure>\n";
        }
        if ($name === 'page-break') {
            return '<hr class="pmd-page-break">' . "\n";
        }
        $tag = $name === 'note' ? 'aside' : 'div';
        $extra = ['pmd-' . $name];
        return "<$tag" . $this->attrs($a, $extra) . ">\n" . $this->blocks($b['children'], null) . "</$tag>\n";
    }

    /** @param array<string,mixed> $b */
    private function tableDirective(array $b): string
    {
        $columns = [];
        $table = null;
        $caption = null;
        $captionFirst = false;
        foreach ($b['children'] as $child) {
            if ($child['t'] === 'leaf' && $child['name'] === 'column') {
                $columns[] = $child['attrs'];
            } elseif ($child['t'] === 'table') {
                $table = $child;
            } elseif ($child['t'] === 'para') {
                $caption = $child['c'];
                $captionFirst = $table === null;
            }
        }
        if ($table === null) {
            return '';
        }
        $headerColumns = (int) ($b['attrs']?->get('header-columns') ?? 0);
        return $this->table($table, [
            'attrs' => $b['attrs'], 'columns' => $columns, 'caption' => $caption,
            'header_columns' => $headerColumns,
        ]);
    }

    /**
     * @param array<string,mixed> $t
     * @param array<string,mixed>|null $dir
     */
    private function table(array $t, ?array $dir): string
    {
        $out = '<table' . $this->attrs($dir['attrs'] ?? null) . ">\n";
        if (($dir['caption'] ?? null) !== null) {
            $out .= '<caption>' . $this->inlines($dir['caption']) . "</caption>\n";
        }
        $hc = $dir['header_columns'] ?? 0;
        $out .= "<thead>\n";
        foreach ($t['head'] as $row) {
            $out .= $this->row($row, $t['align'], $dir, true, 0);
        }
        $out .= "</thead>\n<tbody>\n";
        foreach ($t['body'] as $row) {
            $out .= $this->row($row, $t['align'], $dir, false, $hc);
        }
        return $out . "</tbody>\n</table>\n";
    }

    /**
     * @param array<string,mixed> $row
     * @param list<?string> $align
     * @param array<string,mixed>|null $dir
     */
    private function row(array $row, array $align, ?array $dir, bool $head, int $headerColumns): string
    {
        $out = '<tr' . $this->attrs($row['attrs']) . '>';
        foreach ($row['cells'] as $i => $cell) {
            if ($cell['hidden']) {
                continue;
            }
            $isTh = $head || $i < $headerColumns;
            $tag = $isTh ? 'th' : 'td';
            $attr = '';
            if ($isTh) {
                $attr .= $head ? ($cell['colspan'] > 1 ? ' scope="colgroup"' : ' scope="col"') : ' scope="row"';
            }
            if ($cell['colspan'] > 1) {
                $attr .= ' colspan="' . $cell['colspan'] . '"';
            }
            if ($cell['rowspan'] > 1) {
                $attr .= ' rowspan="' . $cell['rowspan'] . '"';
            }
            $classes = [];
            $colAttrs = $dir['columns'][$i] ?? null;
            if ($colAttrs !== null) {
                $classes = $colAttrs->classes;
                if (!$head && $colAttrs->get('type') === 'number') {
                    $classes[] = 'pmd-num';
                }
            }
            if ($classes !== []) {
                $attr .= ' class="' . $this->e(implode(' ', $classes)) . '"';
            }
            if (($align[$i] ?? null) !== null) {
                $attr .= ' style="text-align:' . $align[$i] . '"';
            }
            $content = $this->inlines($cell['c']);
            $computed = $this->cellStyle[$row['line'] . ':' . $i] ?? null;
            if ($computed !== null && !$isTh) {
                $content = $this->e(NumberFormat::forCell($cell['raw'], $computed));
            }
            $out .= "<$tag$attr>" . $content . "</$tag>";
        }
        return $out . "</tr>\n";
    }

    /** @param list<array<string,mixed>> $nodes */
    private function inlines(array $nodes): string
    {
        $out = '';
        foreach ($nodes as $n) {
            switch ($n['t']) {
                case 'text':
                    $out .= $this->e($n['v']);
                    break;
                case 'code':
                    $out .= '<code>' . $this->e($n['v']) . '</code>';
                    break;
                case 'em':
                    $out .= '<em>' . $this->inlines($n['c']) . '</em>';
                    break;
                case 'strong':
                    $out .= '<strong>' . $this->inlines($n['c']) . '</strong>';
                    break;
                case 'soft':
                    $out .= "\n";
                    break;
                case 'br':
                    $out .= "<br>\n";
                    break;
                case 'link':
                    $href = $this->safeHref($n['href']);
                    $out .= $href === null
                        ? $this->inlines($n['c'])
                        : '<a href="' . $this->e($href) . '">' . $this->inlines($n['c']) . '</a>';
                    break;
                case 'image':
                    $out .= $this->image($n);
                    break;
                case 'dir':
                    $out .= $this->inlineDirective($n);
                    break;
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $n */
    private function image(array $n): string
    {
        $alt = $this->e($n['alt']);
        if (str_starts_with($n['src'], 'asset:')) {
            $asset = $this->doc->assets[substr($n['src'], 6)] ?? null;
            if ($asset !== null && str_starts_with($asset->mediaType, 'image/')) {
                return '<img src="' . $this->e($asset->dataUri()) . '" alt="' . $alt . '">';
            }
        }
        return '<span class="pmd-missing-image">' . $alt . '</span>';
    }

    /** @param array<string,mixed> $n */
    private function inlineDirective(array $n): string
    {
        /** @var ?Attributes $a */
        $a = $n['attrs'];
        $content = $this->inlines($n['c']);
        $name = $a?->get('name');
        switch ($n['name']) {
            case 'page':
                $of = $a?->get('of') ?? '';
                return '<a class="pmd-page-ref" href="#' . $this->e($of) . '">' . $this->e((string) $this->options['page_ref_label']) . '</a>';
            case 'field':
                return '<input type="text" name="' . $this->e((string) $name) . '" value="' . $this->e($this->form[$name] ?? '') . '" disabled>';
            case 'check':
                $on = ($this->form[$name] ?? '') === 'yes' ? ' checked' : '';
                return '<input type="checkbox" name="' . $this->e((string) $name) . '"' . $on . ' disabled>';
            case 'choice':
                $val = $a?->get('value') ?? '';
                $on = ($this->form[$name] ?? null) === $val ? ' checked' : '';
                return '<input type="radio" name="' . $this->e((string) $name) . '" value="' . $this->e($val) . '"' . $on . ' disabled>';
            case 'span':
                return '<span' . $this->attrs($a) . '>' . $content . '</span>';
            default:
                return '<span' . $this->attrs($a, ['pmd-' . $n['name']]) . '>' . $content . '</span>';
        }
    }

    private function safeHref(string $href): ?string
    {
        if (str_starts_with($href, '#')) {
            return $href;
        }
        if (preg_match('/^([a-zA-Z][a-zA-Z0-9+.-]*):/', $href, $m)) {
            return in_array(strtolower($m[1]), array_map('strtolower', $this->options['allowed_schemes']), true) ? $href : null;
        }
        return null;
    }

    /** @param list<string> $extraClasses */
    private function attrs(?Attributes $a, array $extraClasses = []): string
    {
        $out = '';
        if ($a?->id !== null) {
            $out .= ' id="' . $this->e($a->id) . '"';
        }
        $classes = array_merge($extraClasses, $a?->classes ?? []);
        if ($classes !== []) {
            $out .= ' class="' . $this->e(implode(' ', $classes)) . '"';
        }
        if ($a?->get('lang') !== null) {
            $out .= ' lang="' . $this->e($a->get('lang')) . '"';
        }
        return $out;
    }

    private function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
