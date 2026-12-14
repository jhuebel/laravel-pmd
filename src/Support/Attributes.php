<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Support;

/**
 * An attribute block: `{#id .class key=value key="quoted value"}` (SPEC 3.2).
 */
final class Attributes
{
    /**
     * @param list<string> $classes
     * @param array<string,string> $values
     */
    public function __construct(
        public readonly ?string $id = null,
        public readonly array $classes = [],
        public readonly array $values = [],
    ) {
    }

    public function get(string $key): ?string
    {
        return $this->values[$key] ?? null;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->values);
    }

    /**
     * Reads a block that starts with `{` at $pos. Returns the attributes and the position after `}`,
     * or null when it is not a valid block.
     *
     * @return array{0: self, 1: int}|null
     */
    public static function parse(string $s, int $pos = 0): ?array
    {
        $n = strlen($s);
        if (($s[$pos] ?? '') !== '{') {
            return null;
        }
        $i = $pos + 1;
        $id = null;
        $classes = [];
        $values = [];
        while (true) {
            while ($i < $n && ($s[$i] === ' ')) {
                $i++;
            }
            if ($i >= $n) {
                return null;
            }
            if ($s[$i] === '}') {
                return [new self($id, $classes, $values), $i + 1];
            }
            if ($s[$i] === '#') {
                $j = $i + 1;
                while ($j < $n && preg_match('/[A-Za-z0-9_.:-]/', $s[$j])) {
                    $j++;
                }
                if ($j === $i + 1 || $id !== null) {
                    return null;
                }
                $id = substr($s, $i + 1, $j - $i - 1);
                $i = $j;
            } elseif ($s[$i] === '.') {
                $j = $i + 1;
                while ($j < $n && preg_match('/[A-Za-z0-9_-]/', $s[$j])) {
                    $j++;
                }
                if ($j === $i + 1) {
                    return null;
                }
                $classes[] = substr($s, $i + 1, $j - $i - 1);
                $i = $j;
            } else {
                if (!preg_match('/\G[A-Za-z][A-Za-z0-9_-]*/', $s, $m, 0, $i)) {
                    return null;
                }
                $key = $m[0];
                $i += strlen($key);
                if (($s[$i] ?? '') !== '=' || isset($values[$key])) {
                    return null;
                }
                $i++;
                if (($s[$i] ?? '') === '"') {
                    $i++;
                    $val = '';
                    while (true) {
                        if ($i >= $n) {
                            return null;
                        }
                        $c = $s[$i];
                        if ($c === '\\' && ($s[$i + 1] ?? '') !== '' && ($s[$i + 1] === '"' || $s[$i + 1] === '\\')) {
                            $val .= $s[$i + 1];
                            $i += 2;
                            continue;
                        }
                        if ($c === '"') {
                            $i++;
                            break;
                        }
                        $val .= $c;
                        $i++;
                    }
                    $values[$key] = $val;
                } else {
                    $j = $i;
                    while ($j < $n && !in_array($s[$j], [' ', '"', '{', '}'], true)) {
                        $j++;
                    }
                    if ($j === $i) {
                        return null;
                    }
                    $values[$key] = substr($s, $i, $j - $i);
                    $i = $j;
                }
            }
            // Parts are separated by spaces.
            if ($i < $n && $s[$i] !== ' ' && $s[$i] !== '}') {
                return null;
            }
        }
    }

    /** Parses a whole string that must be exactly one block. */
    public static function parseWhole(string $s): ?self
    {
        $r = self::parse($s, 0);
        if ($r === null || $r[1] !== strlen($s)) {
            return null;
        }
        return $r[0];
    }
}
