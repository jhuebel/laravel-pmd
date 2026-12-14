<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Validation;

use Jhuebel\Pmd\Document\PmdDocument;
use Jhuebel\Pmd\Exceptions\PmdException;
use Jhuebel\Pmd\Parser\TextExtractor;
use Jhuebel\Pmd\Support\Attributes;
use Jhuebel\Pmd\Validation\Formula\FormulaChecker;

/**
 * Checks a parsed file against SPEC section 4 (Validity).
 *
 * Not checked: `stale-layout`, which needs a layout engine to lay the document out again.
 */
final class Validator
{
    private const SINGLE_META = ['title', 'date', 'lang', 'subject'];
    private const NAME = '/^[a-z][a-z0-9-]*$/';
    private const ROW_NAME = '/^[a-z][a-z0-9_]*$/';

    /** @var list<PmdError> */
    private array $errors = [];
    /** @var array<string,int> id => count */
    private array $ids = [];
    /** @var list<array{0: string, 1: ?int}> */
    private array $links = [];
    /** @var list<array{0: string, 1: ?int}> */
    private array $pageRefs = [];
    /** @var array<string,array{kind: string, values: list<string>}> */
    private array $fields = [];
    /** @var array<int,array<string,mixed>> body line => innermost block */
    private array $byLine = [];
    private PmdDocument $doc;

    /** @return list<PmdError> */
    public function validate(PmdDocument $doc): array
    {
        $this->errors = [];
        $this->ids = [];
        $this->links = [];
        $this->pageRefs = [];
        $this->fields = [];
        $this->byLine = [];
        $this->doc = $doc;

        $this->meta($doc);
        foreach ($doc->assets as $a) {
            if (!$a->isValid()) {
                $this->add('bad-base64', "Asset {$a->id} does not decode");
            }
        }

        try {
            $blocks = $doc->blocks();
        } catch (PmdException $e) {
            $this->errors[] = new PmdError($e->errorCode, $e->getMessage(), $e->sourceLine);
            return $this->errors;
        }
        $this->walk($blocks, null);

        $comments = $this->comments($doc);

        foreach ($this->ids as $id => $count) {
            if ($count > 1) {
                $this->add('duplicate-id', "The id \"$id\" is used $count times");
            }
        }
        foreach ($this->links as [$href, $line]) {
            if (str_starts_with($href, '#')) {
                if (!isset($this->ids[substr($href, 1)])) {
                    $this->add('unknown-id', "Link to $href names no id", $line);
                }
            } elseif (!preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:/', $href)) {
                $this->add('relative-link', "Link \"$href\" has no URL scheme", $line);
            }
        }
        foreach ($this->pageRefs as [$of, $line]) {
            if (!isset($this->ids[$of])) {
                $this->add('unknown-id', "Page reference to \"$of\" names no id", $line);
            }
        }
        $this->form($doc);
        $this->commentRules($comments);
        array_push($this->errors, ...(new LayoutChecker())->check($doc));
        // The checks of the style section (PMD 0.2 draft) apply to files that have one.
        array_push($this->errors, ...(new StyleChecker())->check($doc));

        return $this->errors;
    }

    private function add(string $code, string $message, ?int $line = null): void
    {
        $this->errors[] = new PmdError($code, $message, $line);
    }

    // --- Meta ---------------------------------------------------------------

    private function meta(PmdDocument $doc): void
    {
        $count = [];
        foreach ($doc->meta as [$k, $v]) {
            $count[$k] = ($count[$k] ?? 0) + 1;
            if ($k === 'date' && !self::isDate($v)) {
                $this->add('bad-meta', "\"$v\" is not a date");
            }
            if ($k === 'lang' && !self::isLang($v)) {
                $this->add('bad-meta', "\"$v\" is not a language tag");
            }
        }
        foreach (self::SINGLE_META as $k) {
            if (($count[$k] ?? 0) > 1) {
                $this->add('bad-meta', "The key \"$k\" may appear once");
            }
        }
    }

    public static function isDate(string $v): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:T(\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?(Z|[+-]\d{2}:\d{2}))?$/', $v, $m)) {
            return false;
        }
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return false;
        }
        if (isset($m[4]) && $m[4] !== '' && ((int) $m[4] > 23 || (int) $m[5] > 59 || (int) ($m[6] ?? 0) > 59)) {
            return false;
        }
        return true;
    }

    public static function isLang(string $v): bool
    {
        return preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{1,8})*$/', $v) === 1;
    }

    // --- Walking blocks -----------------------------------------------------

    /**
     * @param list<array<string,mixed>> $blocks
     * @param ?array<string,mixed> $parent
     */
    private function walk(array $blocks, ?array $parent, bool $isComment = false): void
    {
        foreach ($blocks as $b) {
            if (!$isComment && isset($b['line'])) {
                $this->byLine[$b['line']] = $b;
            }
            switch ($b['t']) {
                case 'heading':
                    $this->attrs($b['attrs'], $b['line'], !$isComment);
                    $this->inlines($b['c'], $b['line'], $isComment);
                    break;
                case 'para':
                    $this->inlines($b['c'], $b['line'], $isComment);
                    break;
                case 'quote':
                    $this->walk($b['children'], $b, $isComment);
                    break;
                case 'list':
                    foreach ($b['items'] as $item) {
                        $this->walk($item['children'], $b, $isComment);
                    }
                    break;
                case 'table':
                    foreach (array_merge($b['head'], $b['body']) as $row) {
                        $this->attrs($row['attrs'], $row['line'], true);
                        foreach ($row['cells'] as $cell) {
                            $this->inlines($cell['c'], $row['line'], $isComment);
                        }
                    }
                    break;
                case 'dir':
                    $this->attrs($b['attrs'], $b['line'], !$isComment);
                    if ($b['name'] === 'table' && !$isComment) {
                        $this->tableDirective($b);
                    }
                    $this->walk($b['children'], $b, $isComment);
                    break;
                case 'leaf':
                    $this->attrs($b['attrs'], $b['line'], !$isComment);
                    break;
            }
        }
    }

    private function attrs(?Attributes $a, ?int $line, bool $countId): void
    {
        if ($a === null) {
            return;
        }
        if ($a->id !== null && $countId) {
            $this->ids[$a->id] = ($this->ids[$a->id] ?? 0) + 1;
        }
        if ($a->has('lang') && !self::isLang((string) $a->get('lang'))) {
            $this->add('bad-attribute', 'The lang attribute "' . $a->get('lang') . '" is not a language tag', $line);
        }
    }

    /** @param list<array<string,mixed>> $nodes */
    private function inlines(array $nodes, ?int $line, bool $isComment): void
    {
        foreach ($nodes as $n) {
            switch ($n['t']) {
                case 'link':
                    $this->links[] = [$n['href'], $line];
                    $this->inlines($n['c'], $line, $isComment);
                    break;
                case 'image':
                    if (!str_starts_with($n['src'], 'asset:')) {
                        $this->add('external-image', "Image target \"{$n['src']}\" is not an asset", $line);
                    } elseif (!isset($this->doc->assets[substr($n['src'], 6)])) {
                        $this->add('unknown-asset', "Image names the asset \"" . substr($n['src'], 6) . '" which the file does not have', $line);
                    }
                    break;
                case 'em':
                case 'strong':
                    $this->inlines($n['c'], $line, $isComment);
                    break;
                case 'dir':
                    $this->attrs($n['attrs'], $line, !$isComment);
                    $this->inlineDirective($n, $line, $isComment);
                    $this->inlines($n['c'], $line, $isComment);
                    break;
            }
        }
    }

    /** @param array<string,mixed> $n */
    private function inlineDirective(array $n, ?int $line, bool $isComment): void
    {
        /** @var ?Attributes $a */
        $a = $n['attrs'];
        $name = $n['name'];
        if ($name === 'page') {
            if ($a === null || !$a->has('of') || $n['hasContent']) {
                $this->add('bad-directive', 'A page reference needs an "of" attribute and has no content', $line);
            } elseif (!$isComment) {
                $this->pageRefs[] = [(string) $a->get('of'), $line];
            }
            return;
        }
        if (!in_array($name, ['field', 'check', 'choice'], true)) {
            return;
        }
        if ($isComment) {
            return; // reported under bad-comment
        }
        $fname = $a?->get('name');
        if ($fname === null || !preg_match(self::NAME, $fname) || $n['hasContent']) {
            $this->add('bad-field', "A $name needs a valid name and has no content", $line);
            return;
        }
        $value = $a->get('value');
        if ($name === 'choice' && $value === null) {
            $this->add('bad-field', "A choice named \"$fname\" needs a value", $line);
            return;
        }
        if (!isset($this->fields[$fname])) {
            $this->fields[$fname] = ['kind' => $name, 'values' => []];
        } elseif ($this->fields[$fname]['kind'] !== $name || $name !== 'choice') {
            $this->add('bad-field', "The name \"$fname\" belongs to more than one field", $line);
            return;
        }
        if ($name === 'choice') {
            if (in_array($value, $this->fields[$fname]['values'], true)) {
                $this->add('bad-field', "The choices of \"$fname\" repeat the value \"$value\"", $line);
            }
            $this->fields[$fname]['values'][] = (string) $value;
        }
    }

    private function form(PmdDocument $doc): void
    {
        $seen = [];
        foreach ($doc->form as [$k, $v]) {
            if (isset($seen[$k])) {
                $this->add('bad-form', "The form has two entries for \"$k\"");
            }
            $seen[$k] = true;
            $f = $this->fields[$k] ?? null;
            if ($f === null) {
                $this->add('bad-form', "The form entry \"$k\" names no field of the body");
            } elseif ($f['kind'] === 'check' && !in_array($v, ['yes', 'no'], true)) {
                $this->add('bad-form', "The check \"$k\" must be yes or no, not \"$v\"");
            } elseif ($f['kind'] === 'choice' && !in_array($v, $f['values'], true)) {
                $this->add('bad-form', "\"$v\" is not a choice of \"$k\"");
            }
        }
    }

    // --- Tables -------------------------------------------------------------

    /** @param array<string,mixed> $dir */
    private function tableDirective(array $dir): void
    {
        $line = $dir['line'];
        $columns = [];
        $table = null;
        $paras = 0;
        $stage = 0; // 0 columns, 1 after table
        foreach ($dir['children'] as $c) {
            if ($c['t'] === 'leaf' && $c['name'] === 'column' && $table === null && $paras === 0) {
                $columns[] = $c;
            } elseif ($c['t'] === 'table' && $table === null) {
                $table = $c;
            } elseif ($c['t'] === 'para' && $paras === 0) {
                $paras++;
            } else {
                $this->add('bad-table', 'A table directive holds column lines, one table and at most one caption', $c['line'] ?? $line);
                return;
            }
        }
        if ($table === null) {
            $this->add('bad-table', 'A table directive holds exactly one table', $line);
            return;
        }
        $cols = count($table['align']);
        if ($columns !== [] && count($columns) !== $cols) {
            $this->add('bad-table', 'The table has ' . $cols . ' columns but ' . count($columns) . ' column lines', $line);
            return;
        }

        $hc = $dir['attrs']?->get('header-columns');
        if ($hc !== null && (!ctype_digit($hc) || (int) $hc > $cols)) {
            $this->add('bad-table', "header-columns must be a whole number from 0 to $cols", $line);
        }

        $types = [];
        $decimals = [];
        $colNames = [];
        foreach ($columns as $i => $c) {
            $a = $c['attrs'];
            $type = $a?->get('type') ?? 'text';
            $types[$i] = $type;
            $decimals[$i] = (int) ($a?->get('decimals') ?? 0);
            if ($a !== null && $a->id !== null) {
                $this->add('bad-column', 'A column has no id', $c['line']);
            }
            foreach (array_keys($a?->values ?? []) as $k) {
                if (!in_array($k, ['name', 'type', 'decimals', 'unit', 'is'], true)) {
                    $this->add('bad-column', "A column has no attribute \"$k\"", $c['line']);
                }
            }
            if (!in_array($type, ['text', 'number', 'date'], true)) {
                $this->add('bad-column', "Unknown column type \"$type\"", $c['line']);
            }
            if ($a?->has('decimals') && (!preg_match('/^[0-9]$/', (string) $a->get('decimals')) || $type !== 'number')) {
                $this->add('bad-column', 'decimals is a digit from 0 to 9 on a number column', $c['line']);
            }
            if (($a?->has('unit') || $a?->has('is')) && $type !== 'number') {
                $this->add('bad-column', 'unit and is belong to number columns', $c['line']);
            }
            if ($a?->has('name')) {
                $nm = (string) $a->get('name');
                if (!preg_match(self::ROW_NAME, $nm) || in_array($nm, $colNames, true)) {
                    $this->add('bad-column', "Column name \"$nm\" is not valid or is used twice", $c['line']);
                }
                $colNames[] = $nm;
            }
        }

        $rowNames = [];
        foreach ($table['head'] as $row) {
            if ($row['attrs'] !== null && ($row['attrs']->has('name') || $row['attrs']->has('is'))) {
                $this->add('bad-table', 'A header row has no name and no formula', $row['line']);
            }
        }
        foreach ($table['body'] as $row) {
            $ra = $row['attrs'];
            if ($ra?->has('name')) {
                $nm = (string) $ra->get('name');
                if (!preg_match(self::ROW_NAME, $nm) || in_array($nm, $rowNames, true) || in_array($nm, $colNames, true)) {
                    $this->add('bad-table', "Row name \"$nm\" is not valid, is used twice, or is a column name", $row['line']);
                }
                $rowNames[] = $nm;
            }
            if ($ra?->has('is') && $columns === []) {
                $this->add('bad-formula', 'A row formula needs column lines', $row['line']);
            }
            foreach ($row['cells'] as $i => $cell) {
                if ($cell['hidden']) {
                    continue;
                }
                $type = $types[$i] ?? 'text';
                $raw = $cell['raw'];
                if ($raw === '') {
                    continue;
                }
                if ($type === 'number' && !self::isNumber($raw, $decimals[$i] ?? 0)) {
                    $this->add('bad-cell', "\"$raw\" is not a number with " . ($decimals[$i] ?? 0) . ' decimals', $row['line']);
                } elseif ($type === 'date' && !self::isDate($raw)) {
                    $this->add('bad-cell', "\"$raw\" is not a date", $row['line']);
                }
            }
        }
        (new FormulaChecker())->check($columns, $table, fn (string $code, string $msg, ?int $l) => $this->add($code, $msg, $l));
    }

    public static function isNumber(string $s, int $decimals): bool
    {
        $re = '/^-?(0|[1-9][0-9]*)' . ($decimals > 0 ? '\.[0-9]{' . $decimals . '}' : '') . '$/';
        if (!preg_match($re, $s)) {
            return false;
        }
        if (strlen(str_replace(['-', '.'], '', $s)) > 18) {
            return false;
        }
        return !preg_match('/^-0(\.0+)?$/', $s);
    }

    // --- Comments -----------------------------------------------------------

    /** @return list<array<string,mixed>>|null parsed comment blocks */
    private function comments(PmdDocument $doc): ?array
    {
        if ($doc->comments === null) {
            return null;
        }
        try {
            $blocks = $doc->commentBlocks();
        } catch (PmdException $e) {
            $this->add('bad-comment', 'The comments section cannot be read: ' . $e->getMessage(), $e->sourceLine);
            return null;
        }
        foreach ($blocks as $b) {
            if (($b['t'] === 'dir' || $b['t'] === 'leaf') && $b['name'] === 'comment' && $b['attrs']?->id !== null) {
                $this->ids[$b['attrs']->id] = ($this->ids[$b['attrs']->id] ?? 0) + 1;
            }
        }
        $this->walk(array_map(static function (array $b): array {
            // Comment ids were counted above; do not count them twice.
            if (isset($b['attrs']) && $b['attrs'] instanceof Attributes && $b['attrs']->id !== null) {
                $b['attrs'] = new Attributes(null, $b['attrs']->classes, $b['attrs']->values);
            }
            return $b;
        }, $blocks), null, true);

        return $blocks;
    }

    /** @param list<array<string,mixed>>|null $blocks */
    private function commentRules(?array $blocks): void
    {
        if ($blocks === null) {
            return;
        }
        $commentIds = [];
        foreach ($blocks as $b) {
            if (in_array($b['t'], ['dir', 'leaf'], true) && $b['name'] === 'comment' && $b['attrs']?->id !== null) {
                $commentIds[$b['attrs']->id] = true;
            }
        }
        foreach ($blocks as $b) {
            $line = $b['line'] ?? null;
            if (!in_array($b['t'], ['dir', 'leaf'], true) || $b['name'] !== 'comment') {
                $this->add('bad-comment', 'The comments section holds comment directives only', $line);
                continue;
            }
            $a = $b['attrs'];
            if ($a === null || !$a->has('by') || trim((string) $a->get('by')) === '') {
                $this->add('bad-comment', 'A comment needs a "by"', $line);
            }
            if ($a?->has('date') && !self::isDate((string) $a->get('date'))) {
                $this->add('bad-comment', 'The comment date is not a date', $line);
            }
            if ($a?->has('re')) {
                if (!isset($commentIds[$a->get('re')]) || $a->get('re') === $a->id) {
                    $this->add('bad-comment', 'The comment replies to "' . $a->get('re') . '", which is not another comment', $line);
                }
                if ($a->has('at') || $a->has('quote')) {
                    $this->add('bad-comment', 'A reply has no at and no quote', $line);
                }
            }
            if ($a?->has('quote') && !$a->has('at')) {
                $this->add('bad-comment', 'A quote needs an at', $line);
            }
            if ($a?->has('at')) {
                $this->commentTarget($a, $line);
            }
            if ($b['t'] === 'dir' && $this->hasFieldOrPageRef($b['children'])) {
                $this->add('bad-comment', 'A comment cannot hold a form field or a page reference', $line);
            }
        }
    }

    private function commentTarget(Attributes $a, ?int $line): void
    {
        $at = $a->get('at');
        $block = ctype_digit((string) $at) ? ($this->byLine[(int) $at] ?? null) : null;
        if ($block === null) {
            $this->add('bad-comment', "at=$at is not a line where a block starts", $line);
            return;
        }
        if (!$a->has('quote')) {
            return;
        }
        $quote = (string) $a->get('quote');
        $texts = match ($block['t']) {
            'para', 'heading' => [TextExtractor::quoteText($block['c'])],
            'table' => $this->cellTexts($block),
            default => null,
        };
        if ($texts === null) {
            $this->add('bad-comment', 'A quote needs a paragraph, a heading or a table', $line);
            return;
        }
        if ($quote === '' || str_contains($quote, TextExtractor::OBJECT) || str_contains($quote, "\n")) {
            $this->add('bad-comment', 'A quote is not empty and holds no break, image, field or page reference', $line);
            return;
        }
        foreach ($texts as $t) {
            if (str_contains($t, $quote)) {
                return;
            }
        }
        $this->add('bad-comment', "The quote \"$quote\" is not in the block at line $at", $line);
    }

    /** @param array<string,mixed> $table @return list<string> */
    private function cellTexts(array $table): array
    {
        $out = [];
        foreach (array_merge($table['head'], $table['body']) as $row) {
            foreach ($row['cells'] as $cell) {
                if (!$cell['hidden']) {
                    $out[] = TextExtractor::quoteText($cell['c']);
                }
            }
        }
        return $out;
    }

    /** @param list<array<string,mixed>> $blocks */
    private function hasFieldOrPageRef(array $blocks): bool
    {
        $found = false;
        $scan = function (array $nodes) use (&$scan, &$found): void {
            foreach ($nodes as $n) {
                if ($n['t'] === 'dir' && in_array($n['name'], ['page', 'field', 'check', 'choice'], true)) {
                    $found = true;
                }
                if (isset($n['c'])) {
                    $scan($n['c']);
                }
            }
        };
        $walk = function (array $bs) use (&$walk, $scan): void {
            foreach ($bs as $b) {
                if (isset($b['c'])) {
                    $scan($b['c']);
                }
                if (isset($b['children'])) {
                    $walk($b['children']);
                }
                foreach ($b['items'] ?? [] as $item) {
                    $walk($item['children']);
                }
            }
        };
        $walk($blocks);
        return $found;
    }
}
