<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Parser;

use Jhuebel\Pmd\Support\Attributes;

/**
 * Parses the inlines of SPEC 3.3.
 *
 * Node shapes (key `t`):
 *  text{v}  code{v}  em{c}  strong{c}  link{href,c}  image{alt,src}
 *  dir{name,c,attrs:?Attributes,hasContent}  br  soft
 *
 * @phpstan-type Node array<string,mixed>
 */
final class InlineParser
{
    public const MAX_DEPTH = 32;

    /** @return list<array<string,mixed>> */
    public function parse(string $s, int $depth = 0, bool $inCell = false): array
    {
        $items = [];
        $buf = '';
        $i = 0;
        $n = strlen($s);

        $flush = function () use (&$items, &$buf): void {
            if ($buf !== '') {
                $items[] = ['t' => 'text', 'v' => $buf];
                $buf = '';
            }
        };

        while ($i < $n) {
            $c = $s[$i];

            if ($c === '\\') {
                $next = $s[$i + 1] ?? '';
                if ($next === "\n") {
                    $flush();
                    $items[] = ['t' => 'br'];
                    $i += 2;
                    while ($i < $n && ($s[$i] === ' ' || $s[$i] === "\t")) {
                        $i++;
                    }
                    continue;
                }
                if ($next !== '' && ctype_punct($next)) {
                    $buf .= $next;
                    $i += 2;
                    continue;
                }
                $buf .= '\\';
                $i++;
                continue;
            }

            if ($c === '`') {
                $len = $this->runLength($s, $i, '`');
                $end = $this->findCodeEnd($s, $i, $len);
                if ($end < 0) {
                    $buf .= str_repeat('`', $len);
                    $i += $len;
                    continue;
                }
                $flush();
                $code = substr($s, $i + $len, $end - $i - $len);
                $code = str_replace("\n", ' ', $code);
                if ($inCell) {
                    $code = str_replace('\\|', '|', $code);
                }
                if (strlen($code) > 2 && $code[0] === ' ' && substr($code, -1) === ' ' && trim($code, ' ') !== '') {
                    $code = substr($code, 1, -1);
                }
                $items[] = ['t' => 'code', 'v' => $code];
                $i = $end + $len;
                continue;
            }

            if ($c === "\n") {
                $buf = rtrim($buf, ' ');
                $flush();
                $items[] = ['t' => 'soft'];
                $i++;
                while ($i < $n && ($s[$i] === ' ' || $s[$i] === "\t")) {
                    $i++;
                }
                continue;
            }

            if ($c === '*') {
                $len = $this->runLength($s, $i, '*');
                $prev = $i > 0 ? $s[$i - 1] : ' ';
                $next = $s[$i + $len] ?? ' ';
                $flush();
                $items[] = [
                    't' => 'delim', 'n' => $len, 'orig' => $len,
                    'open' => !$this->isSpace($next),
                    'close' => !$this->isSpace($prev),
                ];
                $i += $len;
                continue;
            }

            if ($depth < self::MAX_DEPTH) {
                if ($c === '!' && ($s[$i + 1] ?? '') === '[') {
                    $r = $this->tryLink($s, $i + 1, $depth, $inCell, true);
                    if ($r !== null) {
                        $flush();
                        $items[] = $r[0];
                        $i = $r[1];
                        continue;
                    }
                }
                if ($c === '[') {
                    $r = $this->tryLink($s, $i, $depth, $inCell, false);
                    if ($r !== null) {
                        $flush();
                        $items[] = $r[0];
                        $i = $r[1];
                        continue;
                    }
                }
                if ($c === ':') {
                    $prev = $i > 0 ? $s[$i - 1] : '';
                    if ($prev === '' || !(ctype_alnum($prev) || $prev === ':')) {
                        $r = $this->tryDirective($s, $i, $depth, $inCell);
                        if ($r !== null) {
                            $flush();
                            $items[] = $r[0];
                            $i = $r[1];
                            continue;
                        }
                    }
                }
            }

            $buf .= $c;
            $i++;
        }
        $flush();

        return $this->emphasis($items, $depth);
    }

    /** @return array{0: array<string,mixed>, 1: int}|null */
    private function tryLink(string $s, int $open, int $depth, bool $inCell, bool $image): ?array
    {
        $close = $this->matchBracket($s, $open);
        if ($close < 0 || ($s[$close + 1] ?? '') !== '(') {
            return null;
        }
        $target = $this->readTarget($s, $close + 1);
        if ($target === null) {
            return null;
        }
        [$href, $end] = $target;
        $content = substr($s, $open + 1, $close - $open - 1);
        $children = $this->parse($content, $depth + 1, $inCell);
        if ($image) {
            return [['t' => 'image', 'alt' => TextExtractor::plain($children), 'src' => $href], $end];
        }
        return [['t' => 'link', 'href' => $href, 'c' => $children], $end];
    }

    /** @return array{0: string, 1: int}|null target and position after `)` */
    private function readTarget(string $s, int $pos): ?array
    {
        $n = strlen($s);
        $i = $pos + 1;
        $depth = 1;
        $out = '';
        while ($i < $n) {
            $c = $s[$i];
            if ($c === '\\' && $i + 1 < $n && ctype_punct($s[$i + 1])) {
                $out .= $s[$i + 1];
                $i += 2;
                continue;
            }
            if ($c === ' ' || $c === "\t" || $c === "\n") {
                return null;
            }
            if ($c === '(') {
                if (++$depth > 8) {
                    return null;
                }
            } elseif ($c === ')') {
                if (--$depth === 0) {
                    return $out === '' ? null : [$out, $i + 1];
                }
            }
            $out .= $c;
            $i++;
        }
        return null;
    }

    /** @return array{0: array<string,mixed>, 1: int}|null */
    private function tryDirective(string $s, int $pos, int $depth, bool $inCell): ?array
    {
        if (!preg_match('/\G:([a-z][a-z0-9-]*)/', $s, $m, 0, $pos)) {
            return null;
        }
        $i = $pos + strlen($m[0]);
        $name = $m[1];
        $children = [];
        $hasContent = false;
        $attrs = null;

        if (($s[$i] ?? '') === '[') {
            $close = $this->matchBracket($s, $i);
            if ($close >= 0) {
                $children = $this->parse(substr($s, $i + 1, $close - $i - 1), $depth + 1, $inCell);
                $hasContent = true;
                $i = $close + 1;
            }
        }
        if (($s[$i] ?? '') === '{') {
            $r = Attributes::parse($s, $i);
            if ($r !== null) {
                $attrs = $r[0];
                $i = $r[1];
            }
        }
        if (!$hasContent && $attrs === null) {
            return null;
        }
        return [['t' => 'dir', 'name' => $name, 'c' => $children, 'attrs' => $attrs, 'hasContent' => $hasContent], $i];
    }

    /** Position of the `]` that pairs with the `[` at $open, or -1. */
    private function matchBracket(string $s, int $open): int
    {
        $n = strlen($s);
        $depth = 0;
        for ($i = $open; $i < $n; $i++) {
            $c = $s[$i];
            if ($c === '\\') {
                $i++;
            } elseif ($c === '`') {
                $len = $this->runLength($s, $i, '`');
                $end = $this->findCodeEnd($s, $i, $len);
                $i = $end < 0 ? $i + $len - 1 : $end + $len - 1;
            } elseif ($c === '[') {
                $depth++;
            } elseif ($c === ']') {
                if (--$depth === 0) {
                    return $i;
                }
            }
        }
        return -1;
    }

    private function runLength(string $s, int $pos, string $ch): int
    {
        $n = strlen($s);
        $j = $pos;
        while ($j < $n && $s[$j] === $ch) {
            $j++;
        }
        return $j - $pos;
    }

    private function findCodeEnd(string $s, int $pos, int $len): int
    {
        $offset = $pos + $len;
        while (($q = strpos($s, '`', $offset)) !== false) {
            $r = $this->runLength($s, $q, '`');
            if ($r === $len) {
                return $q;
            }
            $offset = $q + $r;
        }
        return -1;
    }

    private function isSpace(string $c): bool
    {
        return $c === ' ' || $c === "\t" || $c === "\n";
    }

    /**
     * Pairs delimiter runs by CommonMark's algorithm, with its rule of three.
     *
     * @param list<array<string,mixed>> $items
     * @return list<array<string,mixed>>
     */
    private function emphasis(array $items, int $depth): array
    {
        $i = 0;
        while ($i < count($items)) {
            $c = $items[$i];
            if ($c['t'] !== 'delim' || !$c['close'] || $c['n'] <= 0) {
                $i++;
                continue;
            }
            $found = -1;
            for ($j = $i - 1; $j >= 0; $j--) {
                $o = $items[$j];
                if ($o['t'] !== 'delim' || !$o['open'] || $o['n'] <= 0) {
                    continue;
                }
                if (($o['close'] || $c['open'])
                    && ($o['orig'] + $c['orig']) % 3 === 0
                    && !($o['orig'] % 3 === 0 && $c['orig'] % 3 === 0)) {
                    continue;
                }
                $found = $j;
                break;
            }
            if ($found < 0) {
                $i++;
                continue;
            }
            $use = ($items[$found]['n'] >= 2 && $c['n'] >= 2) ? 2 : 1;
            $inner = $this->delimsToText(array_slice($items, $found + 1, $i - $found - 1));
            $node = ['t' => $use === 2 ? 'strong' : 'em', 'c' => $inner];
            $items[$found]['n'] -= $use;
            $items[$i]['n'] -= $use;

            $new = array_slice($items, 0, $found + 1);
            if ($new[$found]['n'] === 0) {
                array_pop($new);
            }
            $new[] = $node;
            $ci = count($new);
            $new[] = $items[$i];
            $items = array_merge($new, array_slice($items, $i + 1));
            if ($items[$ci]['n'] === 0) {
                array_splice($items, $ci, 1);
            }
            $i = $ci;
        }
        $items = $this->delimsToText($items);

        // Emphasis nested deeper than the limit is text.
        return $depth > self::MAX_DEPTH ? [['t' => 'text', 'v' => TextExtractor::plain($items)]] : $items;
    }

    /**
     * @param list<array<string,mixed>> $items
     * @return list<array<string,mixed>>
     */
    private function delimsToText(array $items): array
    {
        $out = [];
        foreach ($items as $it) {
            if ($it['t'] === 'delim') {
                if ($it['n'] <= 0) {
                    continue;
                }
                $it = ['t' => 'text', 'v' => str_repeat('*', $it['n'])];
            }
            $last = count($out) - 1;
            if ($it['t'] === 'text' && $last >= 0 && $out[$last]['t'] === 'text') {
                $out[$last]['v'] .= $it['v'];
            } else {
                $out[] = $it;
            }
        }
        return $out;
    }
}
