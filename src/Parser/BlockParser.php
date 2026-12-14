<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Parser;

use Jhuebel\Pmd\Exceptions\PmdException;
use Jhuebel\Pmd\Support\Attributes;

/**
 * Parses a body into blocks (SPEC 3.1).
 *
 * Block shapes (key `t`, every block has `line`, the 1-based line it starts on):
 *  heading{level,c,attrs}  para{c}  code{info,text}  quote{children}
 *  list{ordered,start,items:[{line,children}]}  rule
 *  table{align,head:[row],body:[row]}  dir{name,attrs,children}  leaf{name,attrs}
 * A table row is {line,attrs,cells:[{raw,c,colspan,rowspan,hidden}]}.
 */
final class BlockParser
{
    public const MAX_DEPTH = 32;

    public function __construct(private readonly InlineParser $inline = new InlineParser())
    {
    }

    /** @return list<array<string,mixed>> */
    public function parse(string $text): array
    {
        $lines = $text === '' ? [] : explode("\n", $text);

        return $this->blocks($lines, $lines === [] ? [] : range(1, count($lines)), 0, false);
    }

    /**
     * @param list<string> $lines
     * @param list<int> $nums
     * @return list<array<string,mixed>>
     */
    private function blocks(array $lines, array $nums, int $depth, bool $inTableDirective): array
    {
        if ($depth > self::MAX_DEPTH) {
            throw new PmdException('too-deep', 'Blocks nest more than ' . self::MAX_DEPTH . ' deep', $nums[0] ?? null);
        }
        $out = [];
        $n = count($lines);
        $i = 0;
        while ($i < $n) {
            $l = $lines[$i];
            $line = $nums[$i];
            if (trim($l, ' ') === '') {
                $i++;
                continue;
            }
            if ($l[0] === ' ' || $l[0] === "\t") {
                throw new PmdException('bad-indent', 'Indented line outside a list item or code block', $line);
            }

            if (preg_match('/^(`{3,})([^`]*)$/', $l, $m)) {
                $ticks = $m[1];
                $info = trim($m[2]);
                $body = [];
                $j = $i + 1;
                $closed = false;
                while ($j < $n) {
                    if ($lines[$j] === $ticks) {
                        $closed = true;
                        break;
                    }
                    $body[] = preg_replace('/^\\\\(\\\\*%PMD:)/', '$1', $lines[$j]);
                    $j++;
                }
                if (!$closed) {
                    throw new PmdException('unclosed-fence', 'Code block is not closed', $line);
                }
                $out[] = ['t' => 'code', 'line' => $line, 'info' => $info, 'text' => implode("\n", $body)];
                $i = $j + 1;
                continue;
            }

            if (preg_match('/^(#{1,6}) (.*)$/', $l, $m)) {
                [$text, $attrs] = $this->headingParts($m[2]);
                $out[] = [
                    't' => 'heading', 'line' => $line, 'level' => strlen($m[1]), 'attrs' => $attrs,
                    'c' => $this->inline->parse($text),
                ];
                $i++;
                continue;
            }

            if ($l === '---') {
                $out[] = ['t' => 'rule', 'line' => $line];
                $i++;
                continue;
            }

            if ($l[0] === '>') {
                $inner = [];
                $innerNums = [];
                while ($i < $n && $lines[$i] !== '' && $lines[$i][0] === '>') {
                    $x = substr($lines[$i], 1);
                    $inner[] = ($x !== '' && $x[0] === ' ') ? substr($x, 1) : $x;
                    $innerNums[] = $nums[$i];
                    $i++;
                }
                $out[] = [
                    't' => 'quote', 'line' => $line,
                    'children' => $this->blocks($inner, $innerNums, $depth + 1, false),
                ];
                continue;
            }

            if (preg_match('/^[*+] /', $l)) {
                throw new PmdException('bad-list-marker', 'Use "- " for bulleted lists', $line);
            }

            if (str_starts_with($l, '- ') || preg_match('/^\d{1,9}\. /', $l)) {
                $out[] = $this->list($lines, $nums, $i, $depth);
                $i = $out[count($out) - 1]['next'];
                unset($out[count($out) - 1]['next']);
                continue;
            }

            if ($l[0] === '|' && ($t = $this->table($lines, $nums, $i, $inTableDirective)) !== null) {
                $out[] = $t[0];
                $i = $t[1];
                continue;
            }

            if (preg_match('/^(:{3,}) ([a-z][a-z0-9-]*)(?: (.*))?$/', $l, $m)) {
                $attrs = $this->lineAttrs($m[3] ?? '', $line);
                $end = $this->directiveEnd($lines, $i);
                if ($end < 0) {
                    throw new PmdException('unclosed-directive', "Directive \"{$m[2]}\" is not closed", $line);
                }
                $out[] = [
                    't' => 'dir', 'line' => $line, 'name' => $m[2], 'attrs' => $attrs,
                    'children' => $this->blocks(
                        array_slice($lines, $i + 1, $end - $i - 1),
                        array_slice($nums, $i + 1, $end - $i - 1),
                        $depth + 1,
                        $m[2] === 'table',
                    ),
                ];
                $i = $end + 1;
                continue;
            }

            if (preg_match('/^:: ([a-z][a-z0-9-]*)(?: (.*))?$/', $l, $m)) {
                $out[] = ['t' => 'leaf', 'line' => $line, 'name' => $m[1], 'attrs' => $this->lineAttrs($m[2] ?? '', $line)];
                $i++;
                continue;
            }

            // Paragraph.
            $buf = [$l];
            $j = $i + 1;
            while ($j < $n && trim($lines[$j], ' ') !== '') {
                if ($lines[$j][0] === ' ' || $lines[$j][0] === "\t") {
                    throw new PmdException('bad-indent', 'Indented line in a paragraph', $nums[$j]);
                }
                if ($this->startsBlock($lines, $j, $inTableDirective)) {
                    break;
                }
                $buf[] = $lines[$j];
                $j++;
            }
            $out[] = [
                't' => 'para', 'line' => $line,
                'c' => $this->inline->parse(implode("\n", $buf), 0, false),
            ];
            $i = $j;
        }

        return $out;
    }

    private function lineAttrs(string $text, int $line): ?Attributes
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        $a = Attributes::parseWhole($text);
        if ($a === null) {
            throw new PmdException('bad-attribute', "Invalid attribute block: $text", $line);
        }
        return $a;
    }

    /** @return array{0: string, 1: ?Attributes} */
    private function headingParts(string $text): array
    {
        $pos = 0;
        while (($p = strpos($text, '{', $pos)) !== false) {
            if ($p === 0 || $text[$p - 1] === ' ') {
                $a = Attributes::parseWhole(rtrim(substr($text, $p)));
                if ($a !== null) {
                    return [rtrim(substr($text, 0, $p)), $a];
                }
            }
            $pos = $p + 1;
        }
        return [$text, null];
    }

    /** @param list<string> $lines */
    private function directiveEnd(array $lines, int $start): int
    {
        $depth = 1;
        $fence = null;
        $n = count($lines);
        for ($j = $start + 1; $j < $n; $j++) {
            $l = $lines[$j];
            if ($fence !== null) {
                if ($l === $fence) {
                    $fence = null;
                }
                continue;
            }
            if (preg_match('/^(`{3,})[^`]*$/', $l, $m)) {
                $fence = $m[1];
            } elseif (preg_match('/^:{3,} [a-z][a-z0-9-]*(?: .*)?$/', $l)) {
                $depth++;
            } elseif (preg_match('/^:{3,}$/', $l)) {
                if (--$depth === 0) {
                    return $j;
                }
            }
        }
        return -1;
    }

    /** @param list<string> $lines */
    private function startsBlock(array $lines, int $j, bool $inTableDirective): bool
    {
        $l = $lines[$j];
        return (bool) (
            preg_match('/^#{1,6} /', $l)
            || preg_match('/^`{3,}[^`]*$/', $l)
            || $l[0] === '>'
            || str_starts_with($l, '- ')
            || preg_match('/^[*+] /', $l)
            || preg_match('/^1\. /', $l)
            || $l === '---'
            || preg_match('/^:{2,} [a-z]/', $l)
            || ($l[0] === '|' && $this->findDelimiter($lines, $j) >= 0)
        );
    }

    /**
     * Builds a list starting at line $i. Returns the node with an extra `next` index.
     *
     * @param list<string> $lines
     * @param list<int> $nums
     * @return array<string,mixed>
     */
    private function list(array $lines, array $nums, int $i, int $depth): array
    {
        $n = count($lines);
        $ordered = !str_starts_with($lines[$i], '- ');
        $start = 1;
        $items = [];
        $first = true;
        $markerRe = $ordered ? '/^(\d{1,9})\. /' : '/^(-) /';

        while ($i < $n) {
            if (!preg_match($markerRe, $lines[$i], $m)) {
                break;
            }
            if ($first && $ordered) {
                $start = (int) $m[1];
            }
            $first = false;
            $w = strlen($m[0]);
            $itemLines = [substr($lines[$i], $w)];
            $itemNums = [$nums[$i]];
            $itemLine = $nums[$i];
            $j = $i + 1;
            while ($j < $n) {
                $l = $lines[$j];
                if (trim($l, ' ') === '') {
                    $k = $j;
                    while ($k < $n && trim($lines[$k], ' ') === '') {
                        $k++;
                    }
                    if ($k < $n && str_starts_with($lines[$k], str_repeat(' ', $w))) {
                        for (; $j < $k; $j++) {
                            $itemLines[] = strlen($lines[$j]) > $w ? substr($lines[$j], $w) : '';
                            $itemNums[] = $nums[$j];
                        }
                        continue;
                    }
                    break;
                }
                if (str_starts_with($l, str_repeat(' ', $w))) {
                    $itemLines[] = substr($l, $w);
                    $itemNums[] = $nums[$j];
                    $j++;
                    continue;
                }
                break;
            }
            $items[] = [
                'line' => $itemLine,
                'children' => $this->blocks($itemLines, $itemNums, $depth + 1, false),
            ];
            $i = $j;
            // Blank lines may separate items of one list.
            $k = $i;
            while ($k < $n && trim($lines[$k], ' ') === '') {
                $k++;
            }
            if ($k < $n && preg_match($markerRe, $lines[$k])) {
                $i = $k;
            } else {
                break;
            }
        }

        return [
            't' => 'list', 'line' => $items[0]['line'],
            'ordered' => $ordered, 'start' => $start, 'items' => $items, 'next' => $i,
        ];
    }

    /** @param list<string> $lines */
    private function findDelimiter(array $lines, int $from): int
    {
        $n = count($lines);
        for ($k = $from; $k < $n && $lines[$k] !== '' && $lines[$k][0] === '|'; $k++) {
            $r = $this->splitRow($lines[$k]);
            if ($r !== null && $r[1] === null && $this->isDelimiterRow($r[0])) {
                return $k;
            }
        }
        return -1;
    }

    /** @param list<string> $cells */
    private function isDelimiterRow(array $cells): bool
    {
        foreach ($cells as $c) {
            if (!preg_match('/^\s*:?-+:?\s*$/', $c)) {
                return false;
            }
        }
        return $cells !== [];
    }

    /** @return array{0: list<string>, 1: ?Attributes}|null */
    private function splitRow(string $line): ?array
    {
        $n = strlen($line);
        $cells = [];
        $cur = '';
        $i = 1;
        while ($i < $n) {
            $c = $line[$i];
            if ($c === '\\' && $i + 1 < $n) {
                $cur .= $c . $line[$i + 1];
                $i += 2;
                continue;
            }
            if ($c === '|') {
                $cells[] = $cur;
                $cur = '';
                $rest = substr($line, $i + 1);
                if (trim($rest) === '') {
                    return [$cells, null];
                }
                $lt = ltrim($rest);
                if ($lt[0] === '{') {
                    $a = Attributes::parseWhole(rtrim($lt));
                    if ($a !== null) {
                        return [$cells, $a];
                    }
                }
                $i++;
                continue;
            }
            $cur .= $c;
            $i++;
        }
        return null;
    }

    /**
     * @param list<string> $lines
     * @param list<int> $nums
     * @return array{0: array<string,mixed>, 1: int}|null
     */
    private function table(array $lines, array $nums, int $i, bool $inDir): ?array
    {
        $n = count($lines);
        $d = $this->findDelimiter($lines, $i);
        if ($d < 0) {
            return null;
        }
        $end = $i;
        while ($end < $n && $lines[$end] !== '' && $lines[$end][0] === '|') {
            $end++;
        }
        if ($d === $i) {
            throw new PmdException('bad-table', 'A table needs at least one header row', $nums[$i]);
        }
        $delim = $this->splitRow($lines[$d])[0];
        $cols = count($delim);
        $align = array_map(static function (string $c): ?string {
            $c = trim($c);
            $l = $c[0] === ':';
            $r = substr($c, -1) === ':';
            return $l && $r ? 'center' : ($l ? 'left' : ($r ? 'right' : null));
        }, $delim);

        $head = [];
        $body = [];
        for ($k = $i; $k < $end; $k++) {
            if ($k === $d) {
                continue;
            }
            $r = $this->splitRow($lines[$k]);
            if ($r === null) {
                throw new PmdException('bad-table', 'A table row must end with a pipe', $nums[$k]);
            }
            if (count($r[0]) !== $cols) {
                throw new PmdException('bad-table', 'Row has ' . count($r[0]) . " cells, the delimiter row has $cols", $nums[$k]);
            }
            $cells = [];
            foreach ($r[0] as $raw) {
                $raw = trim($raw);
                $cells[] = [
                    'raw' => $raw, 'colspan' => 1, 'rowspan' => 1, 'hidden' => false,
                    'c' => $this->inline->parse($raw, 0, true),
                ];
            }
            $row = ['line' => $nums[$k], 'attrs' => $r[1], 'cells' => $cells];
            if ($k < $d) {
                $head[] = $row;
            } else {
                $body[] = $row;
            }
        }
        $table = ['t' => 'table', 'line' => $nums[$i], 'align' => $align, 'head' => $head, 'body' => $body];
        if ($inDir) {
            $this->joinCells($table);
        }

        return [$table, $end];
    }

    /** Resolves `<` and `^` cells (SPEC 3.5, joined cells). @param array<string,mixed> $table */
    private function joinCells(array &$table): void
    {
        $rows = array_merge($table['head'], $table['body']);
        $headCount = count($table['head']);
        $owner = [];
        foreach ($rows as $r => $row) {
            foreach ($row['cells'] as $c => $cell) {
                $line = $row['line'];
                if ($cell['raw'] === '<') {
                    if ($c === 0) {
                        throw new PmdException('bad-table', '"<" cannot start a row', $line);
                    }
                    $owner[$r][$c] = $owner[$r][$c - 1];
                } elseif ($cell['raw'] === '^') {
                    if ($r === 0 || $r === $headCount) {
                        throw new PmdException('bad-table', '"^" cannot be in the first row of the header or the body', $line);
                    }
                    $owner[$r][$c] = $owner[$r - 1][$c];
                } else {
                    $owner[$r][$c] = [$r, $c];
                }
            }
        }
        $extent = [];
        foreach ($owner as $r => $cols) {
            foreach ($cols as $c => [$or, $oc]) {
                $key = "$or:$oc";
                $e = $extent[$key] ?? [$or, $oc, $or, $oc, 0];
                $e[2] = max($e[2], $r);
                $e[3] = max($e[3], $c);
                $e[4]++;
                $extent[$key] = $e;
                if (($or !== $r || $oc !== $c)) {
                    $rows[$r]['cells'][$c]['hidden'] = true;
                    $rows[$r]['cells'][$c]['c'] = [];
                }
                if (($or < $headCount) !== ($r < $headCount)) {
                    throw new PmdException('bad-table', 'A joined cell is partly in the header rows', $rows[$r]['line']);
                }
            }
        }
        foreach ($extent as [$or, $oc, $mr, $mc, $count]) {
            $h = $mr - $or + 1;
            $w = $mc - $oc + 1;
            if ($h * $w !== $count) {
                throw new PmdException('bad-table', 'Joined cells do not make a rectangle', $rows[$or]['line']);
            }
            $rows[$or]['cells'][$oc]['rowspan'] = $h;
            $rows[$or]['cells'][$oc]['colspan'] = $w;
        }
        $table['head'] = array_slice($rows, 0, $headCount);
        $table['body'] = array_slice($rows, $headCount);
    }
}
