<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Validation;

use Jhuebel\Pmd\Document\PmdDocument;
use Jhuebel\Pmd\Exceptions\PmdException;
use Jhuebel\Pmd\Style\DefaultStylesheet;
use Jhuebel\Pmd\Style\Element;
use Jhuebel\Pmd\Style\ElementTree;
use Jhuebel\Pmd\Style\FontInfo;
use Jhuebel\Pmd\Style\ImageInfo;
use Jhuebel\Pmd\Style\NumberFormat;
use Jhuebel\Pmd\Style\PageSetup;
use Jhuebel\Pmd\Style\StyleResolver;

/**
 * Checks what the style section (PMD 0.2 draft, LAYOUT.md) can be checked for without laying the
 * document out: `bad-style`, `reserved-name`, `bad-font`, `no-font`, `missing-glyph`,
 * `unsupported-script`, `unknown-meta`, `nested-columns` and `bad-image`.
 *
 * Warnings that need a layout (`overfull-line`, `overfull-page`) and `unstable-reference` are not found.
 */
final class StyleChecker
{
    private const NOT_SUPPORTED_SCRIPT = '/[^\p{Latin}\p{Greek}\p{Cyrillic}\p{Armenian}\p{Georgian}\p{Hebrew}\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Common}\p{Inherited}]/u';

    /** @var list<PmdError> */
    private array $errors = [];
    /** @var array<string,?FontInfo> */
    private array $fonts = [];
    /** @var array<string,bool> */
    private array $reported = [];
    private PmdDocument $doc;
    /** @var list<array<string,mixed>> */
    private array $faces = [];

    /** @return list<PmdError> */
    public function check(PmdDocument $doc): array
    {
        $this->errors = [];
        $this->fonts = [];
        $this->reported = [];
        $this->doc = $doc;

        try {
            $sheet = $doc->style();
        } catch (PmdException $e) {
            return [new PmdError($e->errorCode, $e->getMessage())];
        }
        if ($sheet === null) {
            return [];
        }
        $this->faces = $sheet->fontFaces;
        $full = $sheet->after(DefaultStylesheet::get());

        try {
            $root = ElementTree::build($doc);
            (new StyleResolver($sheet))->resolve($root);
            $page = PageSetup::fromSheet($full);
        } catch (PmdException $e) {
            return [new PmdError($e->errorCode, $e->getMessage(), $e->sourceLine)];
        }

        foreach ($root->info['reserved'] as [$name, $line]) {
            $this->add('reserved-name', "The name \"$name\" is an element of the style and cannot be a directive", $line);
        }
        $this->checkFaces();
        $this->checkImages($root);
        $this->checkColumns($root);
        $this->checkText($root);
        $this->checkMarginBoxes($page, $root->computed);

        foreach ($page->metaKeys() as $key) {
            if ($doc->meta($key) === []) {
                $this->add('unknown-meta', "A margin box uses meta($key), which the document does not have");
            }
        }

        return $this->errors;
    }

    private function add(string $code, string $message, ?int $line = null): void
    {
        $this->errors[] = new PmdError($code, $message, $line);
    }

    private function once(string $key, string $code, string $message, ?int $line = null): void
    {
        if (!isset($this->reported[$key])) {
            $this->reported[$key] = true;
            $this->add($code, $message, $line);
        }
    }

    // --- Fonts --------------------------------------------------------------

    private function checkFaces(): void
    {
        foreach ($this->faces as $face) {
            $asset = $this->doc->assets[$face['asset']] ?? null;
            if ($asset === null) {
                $this->add('unknown-asset', "The font-face for \"{$face['family']}\" names the asset \"{$face['asset']}\", which the file does not have");
                continue;
            }
            if (!in_array($asset->mediaType, ['font/ttf', 'font/otf'], true)) {
                $this->add('bad-font', "The asset \"{$asset->id}\" has the media type {$asset->mediaType}; a font is font/ttf or font/otf");
                continue;
            }
            $this->font($face['asset']);
        }
    }

    private function font(string $assetId): ?FontInfo
    {
        if (!array_key_exists($assetId, $this->fonts)) {
            $asset = $this->doc->assets[$assetId] ?? null;
            try {
                $this->fonts[$assetId] = $asset !== null && $asset->isValid() ? FontInfo::parse($asset->bytes()) : null;
            } catch (PmdException $e) {
                $this->fonts[$assetId] = null;
                $this->add('bad-font', "Font \"$assetId\": " . $e->getMessage());
            }
        }
        return $this->fonts[$assetId];
    }

    /**
     * The faces to use for a style, in the order of font-family, or null if no listed family has a matching face.
     *
     * @param list<string> $families
     * @return list<FontInfo>|null
     */
    private function facesFor(array $families, int $weight, string $style): ?array
    {
        $out = [];
        foreach ($families as $family) {
            foreach ($this->faces as $f) {
                if ($f['family'] === $family && $f['weight'] === $weight && $f['style'] === $style) {
                    $font = $this->font($f['asset']);
                    if ($font !== null) {
                        $out[] = $font;
                    }
                    break;
                }
            }
        }
        return $out === [] ? null : $out;
    }

    // --- Text ---------------------------------------------------------------

    private function checkText(Element $root): void
    {
        $forms = $this->doc->formValues();
        foreach ($root->walk() as $el) {
            $c = $el->computed;
            $isField = in_array($el->name, ['field', 'check', 'choice'], true);
            $texts = [];
            $line = $el->line;
            foreach ($el->children as $child) {
                if (is_string($child)) {
                    $texts[] = $child;
                }
            }
            if ($texts !== [] && $el->name !== 'tr' && ($el->info['number'] ?? false)) {
                $texts = [NumberFormat::forCell($el->info['raw'], $c)];
            }
            if ($el->name === 'li') {
                $list = $el->parent;
                $style = $list?->computed['list-style-type'] ?? 'disc';
                if ($style === 'disc') {
                    $texts[] = "\u{2022}";
                } elseif ($style === 'decimal') {
                    $texts[] = ($el->info['number'] ?? 1) . '.';
                }
            }
            if ($isField && $el->name === 'field' && isset($el->info['name'], $forms[$el->info['name']])) {
                $texts[] = $forms[$el->info['name']];
            }
            if ($texts === [] && !$isField) {
                continue;
            }
            $faces = $this->facesFor($c['font-family'], $c['font-weight'], $c['font-style']);
            $combo = implode(',', $c['font-family']) . "|{$c['font-weight']}|{$c['font-style']}";
            if ($faces === null) {
                $this->once("nofont:$combo", 'no-font', "No face matches font-family [" . implode(', ', $c['font-family']) . "], weight {$c['font-weight']}, style {$c['font-style']}", $line);
                continue;
            }
            $this->checkChars(implode('', $texts), $el->name === 'pre', $faces, $line);
        }
    }

    /** @param list<FontInfo> $faces */
    private function checkChars(string $text, bool $pre, array $faces, ?int $line): void
    {
        if (!$pre) {
            $text = preg_replace('/[\s]+/u', ' ', $text) ?? $text;
        }
        foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ch) {
            if (preg_match('/[\p{Cc}\p{Cf}]/u', $ch)) {
                continue; // controls and directional marks take no width
            }
            if (preg_match(self::NOT_SUPPORTED_SCRIPT, $ch)) {
                $this->once("script:$ch", 'unsupported-script', sprintf('U+%04X is in a script that layout version 1 does not lay out', mb_ord($ch)), $line);
                continue;
            }
            $cp = mb_ord($ch);
            $has = false;
            foreach ($faces as $f) {
                if ($f->hasGlyph($cp)) {
                    $has = true;
                    break;
                }
            }
            if (!$has) {
                $this->once("glyph:$cp", 'missing-glyph', sprintf('No face of the font-family has a glyph for U+%04X', $cp), $line);
            }
        }
    }

    /** @param array<string,mixed> $body computed style of body */
    private function checkMarginBoxes(PageSetup $page, array $body): void
    {
        foreach (['top-left', 'top-center', 'top-right', 'bottom-left', 'bottom-center', 'bottom-right'] as $pos) {
            foreach ([false, true] as $first) {
                $box = $page->box($pos, $first);
                if ($box === null) {
                    continue;
                }
                $text = '';
                foreach ($box['content'] as [$kind, $arg]) {
                    $text .= match ($kind) {
                        'text' => $arg,
                        'meta' => $this->doc->meta($arg)[0] ?? '',
                        default => '0123456789',
                    };
                }
                $p = $box['props'];
                $families = $p['font-family'] ?? $body['font-family'];
                $weight = $p['font-weight'] ?? $body['font-weight'];
                $style = $p['font-style'] ?? $body['font-style'];
                $faces = $this->facesFor($families, $weight, $style);
                if ($faces === null) {
                    $this->once('nofont:' . implode(',', $families) . "|$weight|$style", 'no-font', "No face matches the font of the margin box @$pos", null);
                    continue;
                }
                $this->checkChars($text, false, $faces, null);
            }
        }
    }

    // --- Images, columns ----------------------------------------------------

    private function checkImages(Element $root): void
    {
        $seen = [];
        foreach ($root->walk() as $el) {
            if ($el->name !== 'img' || !str_starts_with((string) ($el->info['src'] ?? ''), 'asset:')) {
                continue;
            }
            $id = substr($el->info['src'], 6);
            $asset = $this->doc->assets[$id] ?? null;
            if ($asset === null || isset($seen[$id])) {
                continue; // unknown-asset is reported by the validator
            }
            $seen[$id] = true;
            try {
                ImageInfo::size($asset);
            } catch (PmdException $e) {
                $this->add('bad-image', $e->getMessage());
            }
        }
    }

    private function checkColumns(Element $root): void
    {
        foreach ($root->walk() as $el) {
            if ($el->inline || in_array($el->name, ['table', 'tr', 'td', 'th'], true) || ($el->computed['column-count'] ?? 1) < 2) {
                continue;
            }
            for ($a = $el->parent; $a !== null; $a = $a->parent) {
                if (!$a->inline && !in_array($a->name, ['table', 'tr', 'td', 'th'], true) && ($a->computed['column-count'] ?? 1) > 1) {
                    $spans = ($el->computed['column-span'] ?? 'none') === 'all' && $el->parent === $a;
                    if (!$spans) {
                        $this->add('nested-columns', "A block with columns is inside the columns of another ({$el->name} in {$a->name})", $el->line);
                    }
                    break;
                }
            }
        }
    }
}
