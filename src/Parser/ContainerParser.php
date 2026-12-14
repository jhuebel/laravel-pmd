<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Parser;

use Jhuebel\Pmd\Document\Asset;
use Jhuebel\Pmd\Document\PmdDocument;
use Jhuebel\Pmd\Exceptions\PmdException;

/** Splits a file into its sections (SPEC section 2). */
final class ContainerParser
{
    private const RANK = [
        'meta' => 1, 'body' => 2, 'style' => 3, 'asset' => 4, 'layout' => 5,
        'form' => 6, 'comments' => 7, 'signature' => 8, 'end' => 9,
    ];

    public function parse(string $source): PmdDocument
    {
        if (str_starts_with($source, "\u{FEFF}")) {
            throw new PmdException('bad-encoding', 'A byte order mark is not allowed');
        }
        if (!mb_check_encoding($source, 'UTF-8')) {
            throw new PmdException('bad-encoding', 'The file is not valid UTF-8');
        }
        if (str_contains($source, "\r")) {
            throw new PmdException('bad-encoding', 'A carriage return is not allowed; lines end with LF');
        }

        $lines = explode("\n", $source);
        if (!preg_match('/^%PMD-(\d+)\.(\d+)$/', $lines[0], $m)) {
            throw new PmdException('bad-header', 'The first line must be %PMD-<major>.<minor>', 1);
        }
        $version = $m[1] . '.' . $m[2];
        if ($version !== PmdDocument::VERSION) {
            throw new PmdException('unsupported-version', "PMD $version is not supported; this library reads " . PmdDocument::VERSION, 1);
        }

        // Sections: a section's content is the lines up to the next marker.
        $sections = [];
        $current = null;
        $ended = false;
        $count = count($lines);
        for ($i = 1; $i < $count; $i++) {
            $l = $lines[$i];
            if (str_starts_with($l, '%PMD:')) {
                if ($ended) {
                    throw new PmdException('section-order', 'Content after %PMD:end', $i + 1);
                }
                if (!preg_match('/^%PMD:([a-z]+)(?: (.*))?$/', $l, $mm) || !isset(self::RANK[$mm[1]])) {
                    throw new PmdException('bad-section', "Unknown section marker: $l", $i + 1);
                }
                if ($mm[1] === 'end') {
                    $ended = true;
                    if (($mm[2] ?? '') !== '') {
                        throw new PmdException('bad-section', '%PMD:end takes no arguments', $i + 1);
                    }
                }
                $current = count($sections);
                $sections[] = ['name' => $mm[1], 'args' => $mm[2] ?? '', 'lines' => [], 'at' => $i + 1];
                continue;
            }
            if ($ended) {
                // Only the final newline may follow the end marker.
                if ($l !== '' || $i !== $count - 1) {
                    throw new PmdException('section-order', 'Content after %PMD:end', $i + 1);
                }
                continue;
            }
            if ($current === null) {
                if ($l === '' && $i === $count - 1) {
                    continue; // only the header and a newline: reported as a missing end
                }
                throw new PmdException('section-order', 'A section marker must follow the header', $i + 1);
            }
            $sections[$current]['lines'][] = $l;
        }
        if (!$ended || $lines[$count - 1] !== '') {
            throw new PmdException('missing-end', 'The file must end with %PMD:end and a newline');
        }

        $meta = $body = $style = $layout = $form = $comments = null;
        $assets = [];
        $signatures = [];
        $lastRank = 0;
        $seen = [];
        foreach ($sections as $s) {
            $rank = self::RANK[$s['name']];
            $repeatable = in_array($s['name'], ['asset', 'signature'], true);
            if ($rank < $lastRank || (!$repeatable && isset($seen[$s['name']]))) {
                throw new PmdException('section-order', "Section {$s['name']} is out of order", $s['at']);
            }
            $lastRank = $rank;
            $seen[$s['name']] = true;
            $text = implode("\n", $s['lines']);

            switch ($s['name']) {
                case 'meta':
                    $meta = $this->entries($s['lines'], 'bad-meta', $s['at']);
                    break;
                case 'body':
                    $body = $text;
                    break;
                case 'style':
                    $style = $text;
                    break;
                case 'asset':
                    if (!preg_match('/^([a-z0-9][a-z0-9._-]*) (\S+) (utf8|base64)$/', $s['args'], $am)) {
                        throw new PmdException('bad-asset', "Bad asset marker: %PMD:asset {$s['args']}", $s['at']);
                    }
                    if (isset($assets[$am[1]])) {
                        throw new PmdException('duplicate-id', "Asset id {$am[1]} is used twice", $s['at']);
                    }
                    $assets[$am[1]] = new Asset($am[1], $am[2], $am[3], $text);
                    break;
                case 'layout':
                    $layout = $text;
                    break;
                case 'form':
                    $form = $this->entries($s['lines'], 'bad-form', $s['at']);
                    break;
                case 'comments':
                    $comments = $text;
                    break;
                case 'signature':
                    $signatures[] = ['args' => $s['args'], 'content' => $text];
                    break;
            }
        }
        if ($meta === null || $body === null) {
            throw new PmdException('section-order', 'The meta and body sections are required');
        }

        return new PmdDocument($meta, $body, $style, $assets, $layout, $form ?? [], $comments, $signatures, $version);
    }

    /**
     * @param list<string> $lines
     * @return list<array{0: string, 1: string}>
     */
    private function entries(array $lines, string $code, int $at): array
    {
        $out = [];
        foreach ($lines as $k => $l) {
            if (trim($l) === '') {
                continue;
            }
            if (!preg_match('/^([a-z][a-z0-9-]*):(.*)$/', $l, $m) || trim($m[2]) === '') {
                throw new PmdException($code, "Not a \"key: value\" entry: $l", $at + $k + 1);
            }
            $out[] = [$m[1], trim($m[2])];
        }
        return $out;
    }
}
