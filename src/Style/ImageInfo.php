<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Style;

use Jhuebel\Pmd\Document\Asset;
use Jhuebel\Pmd\Exceptions\PmdException;

/** The intrinsic size of an image asset (LAYOUT.md section 5), in units. */
final class ImageInfo
{
    /**
     * @return array{0: int, 1: int} width and height in units
     * @throws PmdException `bad-image`
     */
    public static function size(Asset $asset): array
    {
        $bad = fn (string $m) => new PmdException('bad-image', "Image {$asset->id}: $m");
        $bytes = $asset->bytes();
        switch ($asset->mediaType) {
            case 'image/png':
                if (strlen($bytes) < 24 || !str_starts_with($bytes, "\x89PNG\r\n\x1a\n") || substr($bytes, 12, 4) !== 'IHDR') {
                    throw $bad('not a readable PNG');
                }
                [$w, $h] = [self::be32($bytes, 16), self::be32($bytes, 20)];
                break;
            case 'image/jpeg':
                [$w, $h] = self::jpeg($bytes) ?? throw $bad('not a readable JPEG');
                break;
            case 'image/svg+xml':
                return self::svg($bytes) ?? throw $bad('no width and height, and no viewBox');
            default:
                throw $bad("{$asset->mediaType} is not an image type PMD allows");
        }
        if ($w === 0 || $h === 0) {
            throw $bad('the width or height is zero');
        }
        // One image pixel is 1 px.
        return [$w * 750, $h * 750];
    }

    private static function be32(string $d, int $o): int
    {
        return (ord($d[$o]) << 24) | (ord($d[$o + 1]) << 16) | (ord($d[$o + 2]) << 8) | ord($d[$o + 3]);
    }

    /** @return array{0: int, 1: int}|null */
    private static function jpeg(string $d): ?array
    {
        $n = strlen($d);
        if ($n < 4 || $d[0] !== "\xFF" || $d[1] !== "\xD8") {
            return null;
        }
        $i = 2;
        while ($i + 4 <= $n) {
            if ($d[$i] !== "\xFF") {
                $i++;
                continue;
            }
            $m = ord($d[$i + 1]);
            if ($m === 0xFF) {
                $i++;
                continue;
            }
            if ($m === 0xD8 || ($m >= 0xD0 && $m <= 0xD7) || $m === 0x01) {
                $i += 2;
                continue;
            }
            $len = (ord($d[$i + 2]) << 8) | ord($d[$i + 3]);
            if (in_array($m, [0xC0, 0xC1, 0xC2, 0xC3, 0xC5, 0xC6, 0xC7, 0xC9, 0xCA, 0xCB, 0xCD, 0xCE, 0xCF], true)) {
                if ($i + 9 > $n) {
                    return null;
                }
                return [(ord($d[$i + 7]) << 8) | ord($d[$i + 8]), (ord($d[$i + 5]) << 8) | ord($d[$i + 6])];
            }
            $i += 2 + $len;
        }
        return null;
    }

    /** @return array{0: int, 1: int}|null */
    private static function svg(string $d): ?array
    {
        if (!preg_match('/<svg\b([^>]*)>/s', $d, $m)) {
            return null;
        }
        $attr = static function (string $name) use ($m): ?string {
            return preg_match('/(?:^|\s)' . $name . '\s*=\s*"([^"]*)"/', $m[1], $a) ? trim($a[1]) : null;
        };
        $len = static function (?string $v): ?int {
            if ($v === null || !preg_match('/^([0-9]+)(?:\.([0-9]+))?(px|pt|in|mm|cm)?$/', $v, $x)) {
                return null;
            }
            // Numbers are read to six decimal places: scale by 10^6 and convert to units, rounding half up.
            $scaled = (int) $x[1] * 1000000 + (int) str_pad(substr($x[2] ?? '', 0, 6), 6, '0');
            $x[2] = $x[3] ?? '';
            $per = ['' => [750, 1], 'px' => [750, 1], 'pt' => [1000, 1], 'in' => [72000, 1], 'mm' => [360000, 127], 'cm' => [3600000, 127]][$x[2]];
            return Length::divRound($scaled * $per[0], $per[1] * 1000000);
        };
        $w = $len($attr('width'));
        $h = $len($attr('height'));
        if ($w === null || $h === null) {
            $vb = $attr('viewBox');
            if ($vb === null || !preg_match('/^\s*-?[0-9.]+[\s,]+-?[0-9.]+[\s,]+([0-9.]+)[\s,]+([0-9.]+)\s*$/', $vb, $x)) {
                return null;
            }
            $w = $len($x[1]);
            $h = $len($x[2]);
        }
        return ($w === null || $h === null || $w === 0 || $h === 0) ? null : [$w, $h];
    }
}
