<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Style;

use Jhuebel\Pmd\Exceptions\PmdException;

/**
 * What layout needs to know about an embedded font (LAYOUT.md 3.5, 6.8): that it is a plain TrueType
 * or CFF font, its units per em, its `hhea` ascent and descent, and which characters it has a glyph for.
 *
 * Shaping (GSUB, GPOS) is not implemented here.
 */
final class FontInfo
{
    /** @param array<string,array{0: int, 1: int}> $tables tag => [offset, length] */
    private function __construct(
        private readonly string $data,
        private readonly array $tables,
        public readonly bool $isCff,
        public readonly int $unitsPerEm,
        public readonly int $ascender,
        public readonly int $descender,
        private readonly ?array $cmap,
    ) {
    }

    /** @throws PmdException `bad-font` */
    public static function parse(string $data): self
    {
        $bad = fn (string $m) => new PmdException('bad-font', $m);
        if (strlen($data) < 12) {
            throw $bad('The font is too short');
        }
        $tag = substr($data, 0, 4);
        if ($tag === 'ttcf') {
            throw $bad('A font collection is not allowed');
        }
        if ($tag !== "\x00\x01\x00\x00" && $tag !== 'true' && $tag !== 'OTTO') {
            throw $bad('Not a TrueType or CFF font');
        }
        $count = self::u16($data, 4);
        $tables = [];
        for ($i = 0; $i < $count; $i++) {
            $o = 12 + $i * 16;
            if ($o + 16 > strlen($data)) {
                throw $bad('The table directory is cut short');
            }
            $t = substr($data, $o, 4);
            $off = self::u32($data, $o + 8);
            $len = self::u32($data, $o + 12);
            if ($off + $len > strlen($data)) {
                throw $bad("The table $t reaches past the end of the font");
            }
            $tables[$t] = [$off, $len];
        }
        if (isset($tables['fvar'])) {
            throw $bad('A variable font is not allowed');
        }
        foreach (['COLR', 'CPAL', 'CBDT', 'CBLC', 'sbix', 'SVG '] as $colour) {
            if (isset($tables[$colour])) {
                throw $bad('A colour font is not allowed');
            }
        }
        foreach (['head', 'hhea', 'cmap'] as $need) {
            if (!isset($tables[$need])) {
                throw $bad("The font has no $need table");
            }
        }
        $isCff = $tag === 'OTTO';
        if (!$isCff && !isset($tables['glyf'])) {
            throw $bad('The font has no outlines');
        }
        $upem = self::u16($data, $tables['head'][0] + 18);
        if ($upem === 0) {
            throw $bad('The font has no units per em');
        }
        $asc = self::i16($data, $tables['hhea'][0] + 4);
        $desc = self::i16($data, $tables['hhea'][0] + 6);

        return new self($data, $tables, $isCff, $upem, $asc, $desc, self::findCmap($data, $tables['cmap'][0]));
    }

    /** True if the font has a glyph for the code point. */
    public function hasGlyph(int $cp): bool
    {
        if ($this->cmap === null) {
            return false;
        }
        [$format, $off] = $this->cmap;
        $d = $this->data;
        if ($format === 12) {
            $n = self::u32($d, $off + 12);
            $lo = 0;
            $hi = $n - 1;
            while ($lo <= $hi) {
                $mid = ($lo + $hi) >> 1;
                $g = $off + 16 + $mid * 12;
                $start = self::u32($d, $g);
                $end = self::u32($d, $g + 4);
                if ($cp < $start) {
                    $hi = $mid - 1;
                } elseif ($cp > $end) {
                    $lo = $mid + 1;
                } else {
                    return self::u32($d, $g + 8) + ($cp - $start) !== 0;
                }
            }
            return false;
        }
        if ($format === 4) {
            if ($cp > 0xFFFF) {
                return false;
            }
            $segX2 = self::u16($d, $off + 6);
            $ends = $off + 14;
            $starts = $ends + $segX2 + 2;
            $deltas = $starts + $segX2;
            $ranges = $deltas + $segX2;
            for ($i = 0; $i < $segX2; $i += 2) {
                if ($cp <= self::u16($d, $ends + $i)) {
                    if ($cp < self::u16($d, $starts + $i)) {
                        return false;
                    }
                    $ro = self::u16($d, $ranges + $i);
                    if ($ro === 0) {
                        return (($cp + self::u16($d, $deltas + $i)) & 0xFFFF) !== 0;
                    }
                    $gi = self::u16($d, $ranges + $i + $ro + 2 * ($cp - self::u16($d, $starts + $i)));
                    return $gi !== 0 && (($gi + self::u16($d, $deltas + $i)) & 0xFFFF) !== 0;
                }
            }
        }
        return false;
    }

    /** @return array{0: int, 1: int}|null [format, offset of the subtable] */
    private static function findCmap(string $d, int $base): ?array
    {
        $n = self::u16($d, $base + 2);
        $best = null;
        $rank = -1;
        for ($i = 0; $i < $n; $i++) {
            $platform = self::u16($d, $base + 4 + $i * 8);
            $enc = self::u16($d, $base + 6 + $i * 8);
            $off = $base + self::u32($d, $base + 8 + $i * 8);
            $format = self::u16($d, $off);
            $r = match (true) {
                $platform === 3 && $enc === 10 && $format === 12 => 4,
                $platform === 0 && $format === 12 => 3,
                $platform === 3 && $enc === 1 && $format === 4 => 2,
                $platform === 0 && $format === 4 => 1,
                default => -1,
            };
            if ($r > $rank) {
                $rank = $r;
                $best = [$format, $off];
            }
        }
        return $best;
    }

    private static function u16(string $d, int $o): int
    {
        return (ord($d[$o] ?? "\0") << 8) | ord($d[$o + 1] ?? "\0");
    }

    private static function i16(string $d, int $o): int
    {
        $v = self::u16($d, $o);
        return $v >= 0x8000 ? $v - 0x10000 : $v;
    }

    private static function u32(string $d, int $o): int
    {
        return (self::u16($d, $o) << 16) | self::u16($d, $o + 2);
    }
}
