<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Style;

/** Page numbers, labels and counter styles (LAYOUT.md 3.6, 3.7). */
final class PageLabels
{
    /** Writes a number in a counter style. A number above 3999 is decimal in every style. */
    public static function format(int $n, string $style = 'decimal'): string
    {
        if ($style === 'decimal' || $n < 1 || $n > 3999) {
            return (string) $n;
        }
        $roman = '';
        foreach ([1000 => 'm', 900 => 'cm', 500 => 'd', 400 => 'cd', 100 => 'c', 90 => 'xc', 50 => 'l', 40 => 'xl', 10 => 'x', 9 => 'ix', 5 => 'v', 4 => 'iv', 1 => 'i'] as $v => $s) {
            while ($n >= $v) {
                $roman .= $s;
                $n -= $v;
            }
        }
        return $style === 'upper-roman' ? strtoupper($roman) : $roman;
    }

    /**
     * Numbers and labels every page. A run starts at a page and takes its number from the property
     * (1 if it gives none); each later page takes the next number until another run starts. Without a
     * run the pages are numbered from 1 in decimal.
     *
     * @param int $pageCount number of pages
     * @param array<int,array{style: string, start: ?int}> $runs page (from 1) => the `page-label` that starts there
     * @return list<array{number: int, label: string, style: string, run: int}> one entry per page; `run` counts runs from 0
     */
    public static function assign(int $pageCount, array $runs): array
    {
        ksort($runs);
        $out = [];
        $style = 'decimal';
        $number = 0;
        $run = 0;
        for ($p = 1; $p <= $pageCount; $p++) {
            if (isset($runs[$p])) {
                $style = $runs[$p]['style'];
                $number = $runs[$p]['start'] ?? 1;
                $run++;
            } else {
                $number++;
            }
            $out[] = ['number' => $number, 'label' => self::format($number, $style), 'style' => $style, 'run' => $run];
        }
        return $out;
    }

    /** `counter(pages)`: the number of the last page numbered in one run with the page. */
    public static function lastInRun(array $labels, int $pageIndex): int
    {
        $run = $labels[$pageIndex]['run'];
        $last = $labels[$pageIndex]['number'];
        for ($i = $pageIndex; $i < count($labels) && $labels[$i]['run'] === $run; $i++) {
            $last = $labels[$i]['number'];
        }
        return $last;
    }
}
