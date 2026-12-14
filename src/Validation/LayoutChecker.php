<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Validation;

use Jhuebel\Pmd\Document\PmdDocument;

/**
 * Checks the form of a `%PMD:layout` section (LAYOUT.md section 10.1, 10.3): `bad-layout` and
 * `unsupported-layout`. It does not lay the document out, so it cannot find a `stale-layout`.
 */
final class LayoutChecker
{
    public const SUPPORTED_VERSION = 1;

    private const NUM = '/^(0|-?[1-9][0-9]*)$/';
    private const COLOUR = '/^[0-9a-f]{6}$/';

    /** @return list<PmdError> */
    public function check(PmdDocument $doc): array
    {
        if ($doc->layout === null) {
            return [];
        }
        $errors = [];
        $bad = function (string $msg, int $n) use (&$errors): void {
            $errors[] = new PmdError('bad-layout', "$msg (layout line $n)");
        };

        $lines = $doc->layout === '' ? [] : explode("\n", $doc->layout);
        $faces = 0;
        $hasPage = false;
        $hasFont = false;
        $pagePart = false;
        foreach ($lines as $i => $line) {
            $n = $i + 1;
            if ($line === '' || str_contains($line, '  ') || $line !== trim($line)) {
                $bad('A record has single spaces only and there are no empty lines', $n);
                continue;
            }
            $p = explode(' ', $line);
            $name = array_shift($p);
            $argc = count($p);
            if ($i === 0) {
                if ($name !== 'version' || $argc !== 1 || !preg_match(self::NUM, $p[0])) {
                    $bad('The first record is "version <n>"', $n);
                } elseif ((int) $p[0] !== self::SUPPORTED_VERSION) {
                    $errors[] = new PmdError('unsupported-layout', "Layout version {$p[0]} is not supported");
                    return $errors;
                }
                continue;
            }
            $isNum = static fn (string $s): bool => preg_match(self::NUM, $s) === 1;
            switch ($name) {
                case 'face':
                    $asset = $doc->assets[$p[0] ?? ''] ?? null;
                    if ($argc !== 1 || $hasPage || $asset === null || !str_contains($asset->mediaType, 'font')) {
                        $bad('A face names a font asset and stands before the first page', $n);
                    }
                    $faces++;
                    break;
                case 'page':
                    if ($argc !== 3 || !$isNum($p[0]) || !$isNum($p[1])) {
                        $bad('A page is "page <width> <height> <label>"', $n);
                    }
                    $hasPage = true;
                    $hasFont = false;
                    break;
                case 'rect':
                    if ($argc !== 5 || !array_reduce(array_slice($p, 0, 4), fn ($ok, $s) => $ok && $isNum($s), true) || !preg_match(self::COLOUR, $p[4])) {
                        $bad('A rect is "rect <x> <y> <width> <height> <colour>"', $n);
                    }
                    break;
                case 'font':
                    if ($argc < 3 || !$isNum($p[0]) || (int) $p[0] >= $faces || !$isNum($p[1]) || !preg_match(self::COLOUR, $p[2])
                        || array_filter(array_slice($p, 3), fn ($f) => !preg_match('/^[A-Za-z0-9]{4}=[0-9]+$/', $f)) !== []) {
                        $bad('A font is "font <face> <size> <colour> <features>" with a face that was declared', $n);
                    }
                    $hasFont = true;
                    break;
                case 'text':
                    if ($argc < 3 || $argc % 2 === 0 || !$isNum($p[0]) || !$isNum($p[1])) {
                        $bad('A text is "text <baseline> <x> <word> ..."', $n);
                    }
                    if (!$hasFont) {
                        $bad('Words need a font record before them on the page', $n);
                    }
                    break;
                case 'image':
                    $asset = $doc->assets[$p[4] ?? ''] ?? null;
                    if ($argc !== 5 || $asset === null || !str_starts_with($asset->mediaType, 'image/')) {
                        $bad('An image names an image asset', $n);
                    }
                    break;
                case 'anchor':
                case 'heading':
                    if ($argc !== 3 || !$isNum($p[0]) || !$isNum($p[1])) {
                        $bad("A $name is \"$name <x> <y> <" . ($name === 'anchor' ? 'id' : 'n') . '>"', $n);
                    }
                    break;
                case 'comment':
                case 'link':
                    if ($argc !== 5 || !array_reduce(array_slice($p, 0, 4), fn ($ok, $s) => $ok && $isNum($s), true)) {
                        $bad("A $name is \"$name <x> <y> <width> <height> <" . ($name === 'link' ? 'target' : 'n') . '>"', $n);
                    }
                    break;
                case 'field':
                    if (($argc !== 5 && $argc !== 6) || !array_reduce(array_slice($p, 0, 4), fn ($ok, $s) => $ok && $isNum($s), true)) {
                        $bad('A field is "field <x> <y> <width> <height> <name>"', $n);
                    }
                    if (!$hasFont) {
                        $bad('Fields need a font record before them on the page', $n);
                    }
                    break;
                case 'block':
                case 'marker':
                    if ($argc < 1 || $argc > ($name === 'block' ? 2 : 1) || array_filter($p, fn ($s) => !$isNum($s)) !== []) {
                        $bad("A $name names a line of the body", $n);
                    }
                    break;
                case 'lang':
                    if ($argc > 1 || ($argc === 1 && !Validator::isLang($p[0]))) {
                        $bad('A lang has a language tag or none', $n);
                    }
                    break;
                default:
                    $bad("Unknown record \"$name\"", $n);
            }
        }
        if ($lines === []) {
            $bad('The layout section is empty', 1);
        }
        return $errors;
    }
}
