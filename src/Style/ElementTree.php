<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Style;

use Jhuebel\Pmd\Document\PmdDocument;
use Jhuebel\Pmd\Support\Attributes;

/**
 * Builds the tree of elements that style applies to from a body (LAYOUT.md 3.1).
 *
 * Facts that later steps need go in `Element::$info`:
 *  - cells: `column` (index), `number` (true for a cell that shows a typed number), `raw`
 *  - fields: `name`, `value`, `kind`
 *  - images: `src`, `alt`
 *  - on the root: `reserved` (list of [name, line]) for directive names that clash with an element
 */
final class ElementTree
{
    /** Names of elements that a directive may not use (3.1). */
    public const RESERVED = [
        'body', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'pre', 'blockquote', 'ul', 'ol', 'li', 'table',
        'tr', 'th', 'td', 'caption', 'hr', 'em', 'strong', 'code', 'a', 'img',
    ];

    /** @var list<array{0: string, 1: ?int}> */
    private array $reserved = [];

    public static function build(PmdDocument $doc): Element
    {
        $t = new self();
        $root = new Element('body', false);
        $t->blocks($doc->blocks(), $root);
        $root->info['reserved'] = $t->reserved;
        return $root;
    }

    /** @param list<array<string,mixed>> $blocks */
    private function blocks(array $blocks, Element $parent): void
    {
        foreach ($blocks as $b) {
            $this->block($b, $parent);
        }
    }

    private function make(string $name, bool $inline, Element $parent, ?Attributes $a, ?int $line, array $extraClasses = []): Element
    {
        $el = new Element($name, $inline, $parent, $a?->id, [...$extraClasses, ...($a?->classes ?? [])], $line);
        $parent->add($el);
        return $el;
    }

    /** @param array<string,mixed> $b */
    private function block(array $b, Element $parent): void
    {
        switch ($b['t']) {
            case 'heading':
                $el = $this->make('h' . $b['level'], false, $parent, $b['attrs'], $b['line']);
                $this->inlines($b['c'], $el);
                break;
            case 'para':
                $this->inlines($b['c'], $this->make('p', false, $parent, null, $b['line']));
                break;
            case 'code':
                $this->make('pre', false, $parent, null, $b['line'])->add($b['text']);
                break;
            case 'quote':
                $this->blocks($b['children'], $this->make('blockquote', false, $parent, null, $b['line']));
                break;
            case 'list':
                $list = $this->make($b['ordered'] ? 'ol' : 'ul', false, $parent, null, $b['line']);
                $list->info['start'] = $b['start'];
                foreach ($b['items'] as $i => $item) {
                    $li = $this->make('li', false, $list, null, $item['line']);
                    $li->info['number'] = $b['start'] + $i;
                    $this->blocks($item['children'], $li);
                }
                break;
            case 'rule':
                $this->make('hr', false, $parent, null, $b['line']);
                break;
            case 'table':
                $this->table($b, $this->make('table', false, $parent, null, $b['line']), []);
                break;
            case 'dir':
                $this->directive($b, $parent);
                break;
            case 'leaf':
                $this->checkName($b['name'], $b['line']);
                $this->make($b['name'], false, $parent, $b['attrs'], $b['line']);
                break;
        }
    }

    private function checkName(string $name, ?int $line): void
    {
        if (in_array($name, self::RESERVED, true)) {
            $this->reserved[] = [$name, $line];
        }
    }

    /** @param array<string,mixed> $b */
    private function directive(array $b, Element $parent): void
    {
        if ($b['name'] !== 'table') {
            $this->checkName($b['name'], $b['line']);
            $this->blocks($b['children'], $this->make($b['name'], false, $parent, $b['attrs'], $b['line']));
            return;
        }
        // The directive and its table are one element.
        $table = $this->make('table', false, $parent, $b['attrs'], $b['line']);
        $columns = [];
        $captionBefore = [];
        $tableNode = null;
        foreach ($b['children'] as $c) {
            if ($c['t'] === 'leaf' && $c['name'] === 'column') {
                $columns[] = $c['attrs'];
            } elseif ($c['t'] === 'table') {
                $tableNode = $c;
            } elseif ($c['t'] === 'para') {
                if ($tableNode === null) {
                    $captionBefore = $c;
                } else {
                    $after = $c;
                }
            }
        }
        $caption = $captionBefore ?: ($after ?? null);
        $table->info['header-columns'] = (int) ($b['attrs']?->get('header-columns') ?? 0);
        if ($caption && $captionBefore) {
            $this->inlines($caption['c'], $this->make('caption', false, $table, null, $caption['line']));
        }
        if ($tableNode !== null) {
            $this->table($tableNode, $table, $columns, $table->info['header-columns']);
        }
        if ($caption && !$captionBefore) {
            $this->inlines($caption['c'], $this->make('caption', false, $table, null, $caption['line']));
        }
    }

    /**
     * @param array<string,mixed> $t
     * @param list<?Attributes> $columns the `column` lines, if any
     */
    private function table(array $t, Element $table, array $columns, int $headerColumns = 0): void
    {
        foreach (['head' => true, 'body' => false] as $part => $isHead) {
            foreach ($t[$part] as $row) {
                $tr = $this->make('tr', false, $table, $row['attrs'], $row['line']);
                foreach ($row['cells'] as $i => $cell) {
                    if ($cell['hidden']) {
                        continue;
                    }
                    $colAttrs = $columns[$i] ?? null;
                    $isTh = $isHead || $i < $headerColumns;
                    $td = $this->make($isTh ? 'th' : 'td', false, $tr, null, $row['line'], $colAttrs?->classes ?? []);
                    $td->info['column'] = $i;
                    $td->info['raw'] = $cell['raw'];
                    $td->info['number'] = !$isTh && $cell['raw'] !== '' && ($colAttrs?->get('type') === 'number')
                        && preg_match('/^-?[0-9]+(\.[0-9]+)?$/', $cell['raw']) === 1;
                    $td->info['align'] = $t['align'][$i] ?? null;
                    $td->info['type'] = $colAttrs?->get('type') ?? 'text';
                    $this->inlines($cell['c'], $td);
                }
            }
        }
    }

    /** @param list<array<string,mixed>> $nodes */
    private function inlines(array $nodes, Element $parent): void
    {
        foreach ($nodes as $n) {
            switch ($n['t']) {
                case 'text':
                    $parent->add($n['v']);
                    break;
                case 'soft':
                    $parent->add(' ');
                    break;
                case 'br':
                    $parent->add("\n");
                    break;
                case 'code':
                    $this->make('code', true, $parent, null, null)->add($n['v']);
                    break;
                case 'em':
                case 'strong':
                    $this->inlines($n['c'], $this->make($n['t'], true, $parent, null, null));
                    break;
                case 'link':
                    $a = $this->make('a', true, $parent, null, null);
                    $a->info['href'] = $n['href'];
                    $this->inlines($n['c'], $a);
                    break;
                case 'image':
                    $img = $this->make('img', true, $parent, null, null);
                    $img->info = ['src' => $n['src'], 'alt' => $n['alt']];
                    break;
                case 'dir':
                    $this->checkName($n['name'], null);
                    $el = $this->make($n['name'], true, $parent, $n['attrs'], null);
                    if (in_array($n['name'], ['field', 'check', 'choice'], true)) {
                        $el->info = [
                            'kind' => $n['name'], 'name' => $n['attrs']?->get('name'), 'value' => $n['attrs']?->get('value'),
                        ];
                    }
                    $this->inlines($n['c'], $el);
                    break;
            }
        }
    }
}
