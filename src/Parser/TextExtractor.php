<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Parser;

/** Text of inlines, as SPEC 2.4 defines it for comment quotes, and plain text for image alternatives. */
final class TextExtractor
{
    public const OBJECT = "\u{FFFC}";
    private const BR = "\x00";

    /** Characters only, without markup. Images and fields are dropped. */
    public static function plain(array $nodes): string
    {
        $out = '';
        foreach ($nodes as $n) {
            switch ($n['t']) {
                case 'text':
                case 'code':
                    $out .= $n['v'];
                    break;
                case 'em':
                case 'strong':
                case 'link':
                    $out .= self::plain($n['c']);
                    break;
                case 'dir':
                    $out .= self::plain($n['c']);
                    break;
                case 'soft':
                    $out .= ' ';
                    break;
                case 'br':
                    $out .= "\n";
                    break;
            }
        }
        return $out;
    }

    private static function raw(array $nodes): string
    {
        $out = '';
        foreach ($nodes as $n) {
            switch ($n['t']) {
                case 'text':
                case 'code':
                    $out .= $n['v'];
                    break;
                case 'em':
                case 'strong':
                case 'link':
                    $out .= self::raw($n['c']);
                    break;
                case 'image':
                    $out .= self::OBJECT;
                    break;
                case 'dir':
                    $out .= in_array($n['name'], ['page', 'field', 'check', 'choice'], true)
                        ? self::OBJECT
                        : self::raw($n['c']);
                    break;
                case 'soft':
                    $out .= ' ';
                    break;
                case 'br':
                    $out .= self::BR;
                    break;
            }
        }
        return $out;
    }

    /** The text of a paragraph, heading or table cell as a comment `quote` is matched against it. */
    public static function quoteText(array $nodes): string
    {
        $s = self::raw($nodes);
        $s = preg_replace('/[ \t\n]+/', ' ', $s) ?? $s;
        $s = trim($s, ' ');
        $s = preg_replace('/ ?' . self::BR . ' ?/', self::BR, $s) ?? $s;
        return str_replace(self::BR, "\n", $s);
    }
}
