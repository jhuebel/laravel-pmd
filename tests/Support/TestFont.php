<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Tests\Support;

/** Builds a tiny but valid TrueType font that has a glyph for each character given (BMP only). */
final class TestFont
{
    /** @param list<string> $extraTables tags of empty tables to add, such as `fvar` */
    public static function make(string $chars, array $extraTables = [], int $unitsPerEm = 1000): string
    {
        $cps = array_values(array_unique(array_map('mb_ord', mb_str_split($chars))));
        sort($cps);

        $segs = [];
        foreach ($cps as $i => $cp) {
            $segs[] = [$cp, $cp, ($i + 1 - $cp) & 0xFFFF];
        }
        $segs[] = [0xFFFF, 0xFFFF, 1];
        $n = count($segs);
        $sub = pack('n*', 4, 16 + $n * 8, 0, $n * 2, 0, 0, 0)
            . pack('n*', ...array_column($segs, 1)) . pack('n', 0)
            . pack('n*', ...array_column($segs, 0))
            . pack('n*', ...array_column($segs, 2))
            . str_repeat("\0\0", $n);
        $cmap = pack('nn', 0, 1) . pack('nnN', 3, 1, 12) . $sub;

        $head = str_repeat("\0", 18) . pack('n', $unitsPerEm) . str_repeat("\0", 34);
        $hhea = pack('N', 0x00010000) . pack('n', 800) . pack('n', 0xFFFF & -200) . str_repeat("\0", 28);

        $tables = ['cmap' => $cmap, 'glyf' => "\0\0\0\0", 'head' => $head, 'hhea' => $hhea];
        foreach ($extraTables as $t) {
            $tables[$t] = "\0\0\0\0";
        }
        ksort($tables);

        $count = count($tables);
        $out = pack('Nn', 0x00010000, $count) . str_repeat("\0", 6);
        $offset = 12 + 16 * $count;
        $body = '';
        foreach ($tables as $tag => $data) {
            $out .= $tag . pack('NNN', 0, $offset + strlen($body), strlen($data));
            $body .= $data . str_repeat("\0", (4 - strlen($data) % 4) % 4);
        }
        return $out . $body;
    }
}
