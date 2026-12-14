<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Style;

use Jhuebel\Pmd\Exceptions\PmdException;

/**
 * The closed set of properties (LAYOUT.md 3.3) and how their values are read. A value that a
 * property does not accept is an error (`bad-style`), never ignored.
 *
 * Parsed values: length `['len', scaled, unit]`, percentage `['pct', scaled]`, number `['num', scaled]`,
 * keywords as strings, a colour as `#rrggbb`.
 */
final class Properties
{
    public const INHERITED = [
        'font-family', 'font-size', 'font-weight', 'font-style', 'font-feature-settings', 'line-height', 'color',
        'direction', 'text-align', 'text-indent', 'text-decoration', 'orphans', 'widows', 'list-style-type',
        'number-decimal', 'number-minus', 'number-group',
    ];

    /** Properties a margin box may set (LAYOUT.md 3.6). */
    public const MARGIN_BOX = [
        'content', 'font-family', 'font-size', 'font-weight', 'font-style', 'font-feature-settings',
        'line-height', 'color', 'text-decoration',
    ];

    private const TYPE = [
        'font-family' => 'family', 'font-size' => 'size', 'font-weight' => 'weight',
        'font-style' => ['normal', 'italic'], 'font-feature-settings' => 'features',
        'line-height' => 'lineheight', 'color' => 'colour',
        'direction' => ['ltr', 'rtl'], 'text-align' => ['start', 'end', 'center', 'justify'],
        'text-indent' => 'length', 'text-decoration' => ['none', 'underline'],
        'orphans' => 'count', 'widows' => 'count', 'list-style-type' => ['disc', 'decimal', 'none'],
        'number-decimal' => 'mark', 'number-minus' => 'mark', 'number-group' => 'groupmark',
        'background-color' => 'background',
        'margin-top' => 'length', 'margin-bottom' => 'length',
        'margin-inline-start' => 'lengthauto', 'margin-inline-end' => 'lengthauto',
        'padding-top' => 'length', 'padding-bottom' => 'length',
        'padding-inline-start' => 'length', 'padding-inline-end' => 'length',
        'border-top' => 'border', 'border-bottom' => 'border',
        'border-inline-start' => 'border', 'border-inline-end' => 'border',
        'width' => 'width', 'height' => 'height',
        'break-before' => ['auto', 'page', 'column', 'avoid'], 'break-after' => ['auto', 'page', 'column', 'avoid'],
        'break-inside' => ['auto', 'avoid'],
        'page-label' => 'pagelabel', 'column-count' => 'count', 'column-gap' => 'gap',
        'column-fill' => ['balance', 'auto'], 'column-span' => ['none', 'all'],
        'content' => 'content',
    ];

    public const COUNTER_STYLES = ['decimal', 'lower-roman', 'upper-roman'];

    public static function isKnown(string $name): bool
    {
        return isset(self::TYPE[$name]) || in_array($name, ['margin', 'padding', 'border'], true);
    }

    /** Initial values of every property that is not set (LAYOUT.md 3.3, 7.3). */
    public static function initial(): array
    {
        $zero = ['len', 0, ''];
        return [
            'font-family' => [], 'font-size' => ['len', 110000, 'pt'], 'font-weight' => 400, 'font-style' => 'normal',
            'font-feature-settings' => 'normal', 'line-height' => ['num', 14000], 'color' => '#000000',
            'direction' => 'ltr', 'text-align' => 'start', 'text-indent' => $zero, 'text-decoration' => 'none',
            'orphans' => 2, 'widows' => 2, 'list-style-type' => 'disc',
            'number-decimal' => '.', 'number-minus' => '-', 'number-group' => 'none',
            'background-color' => 'transparent',
            'margin-top' => $zero, 'margin-bottom' => $zero, 'margin-inline-start' => $zero, 'margin-inline-end' => $zero,
            'padding-top' => $zero, 'padding-bottom' => $zero, 'padding-inline-start' => $zero, 'padding-inline-end' => $zero,
            'border-top' => 'none', 'border-bottom' => 'none', 'border-inline-start' => 'none', 'border-inline-end' => 'none',
            'width' => 'auto', 'height' => 'auto',
            'break-before' => 'auto', 'break-after' => 'auto', 'break-inside' => 'auto',
            'page-label' => null, 'column-count' => 1, 'column-gap' => 'normal', 'column-fill' => 'balance', 'column-span' => 'none',
        ];
    }

    /**
     * Reads one declaration. Shorthands give several longhands.
     *
     * @return array<string,mixed> longhand => value
     */
    public static function parse(string $name, string $value): array
    {
        $value = trim($value);
        if ($value === '') {
            throw new PmdException('bad-style', "$name has no value");
        }
        if ($name === 'margin' || $name === 'padding') {
            $parts = preg_split('/\s+/', $value);
            if (count($parts) > 2) {
                throw new PmdException('bad-style', "$name takes one or two values");
            }
            $block = self::one($name . '-top', $parts[0]);
            $inlineValue = $parts[1] ?? $parts[0];
            if ($name === 'margin') {
                return [
                    'margin-top' => $block, 'margin-bottom' => $block,
                    'margin-inline-start' => self::one('margin-inline-start', $inlineValue),
                    'margin-inline-end' => self::one('margin-inline-end', $inlineValue),
                ];
            }
            $inline = self::one('padding-inline-start', $inlineValue);
            return [
                'padding-top' => $block, 'padding-bottom' => $block,
                'padding-inline-start' => $inline, 'padding-inline-end' => $inline,
            ];
        }
        if ($name === 'border') {
            $b = self::one('border-top', $value);
            return ['border-top' => $b, 'border-bottom' => $b, 'border-inline-start' => $b, 'border-inline-end' => $b];
        }
        if (!isset(self::TYPE[$name])) {
            throw new PmdException('bad-style', "Unknown property \"$name\"");
        }
        return [$name => self::one($name, $value)];
    }

    private static function one(string $name, string $v): mixed
    {
        $type = self::TYPE[$name];
        $bad = fn (string $why = '') => new PmdException('bad-style', "Bad value for $name: $v" . ($why ? " ($why)" : ''));

        if (is_array($type)) {
            if (!in_array($v, $type, true)) {
                throw $bad();
            }
            return $v;
        }
        switch ($type) {
            case 'family':
                $names = [];
                foreach (explode(',', $v) as $p) {
                    $p = trim($p);
                    if (!preg_match('/^"([^"\\\\\n]+)"$/', $p, $m)) {
                        throw $bad('family names are quoted');
                    }
                    $names[] = $m[1];
                }
                return $names;
            case 'size':
                $l = Length::parse($v, true);
                if ($l === null || $l[1] === '' && $l[0] !== 0) {
                    throw $bad();
                }
                return $l[1] === '%' ? ['pct', $l[0]] : ['len', $l[0], $l[1]];
            case 'weight':
                if ($v === 'normal') {
                    return 400;
                }
                if ($v === 'bold') {
                    return 700;
                }
                if (!preg_match('/^[1-9]00$/', $v)) {
                    throw $bad();
                }
                return (int) $v;
            case 'features':
                if ($v === 'normal') {
                    return 'normal';
                }
                $list = [];
                foreach (explode(',', $v) as $p) {
                    if (!preg_match('/^\s*"([A-Za-z0-9]{4})"(?:\s+([0-9]+))?\s*$/', $p, $m)) {
                        throw $bad();
                    }
                    $list[] = [$m[1], isset($m[2]) && $m[2] !== '' ? (int) $m[2] : 1];
                }
                return $list;
            case 'lineheight':
                if (($n = Length::parseNumber($v)) !== null && $n >= 0) {
                    return ['num', $n];
                }
                $l = Length::parse($v);
                if ($l === null) {
                    throw $bad();
                }
                return ['len', $l[0], $l[1]];
            case 'colour':
                return self::colour($v) ?? throw $bad();
            case 'background':
                return $v === 'transparent' ? 'transparent' : (self::colour($v) ?? throw $bad());
            case 'length':
                $l = Length::parse($v);
                return $l === null ? throw $bad() : ['len', $l[0], $l[1]];
            case 'lengthauto':
                if ($v === 'auto') {
                    return 'auto';
                }
                $l = Length::parse($v);
                return $l === null ? throw $bad() : ['len', $l[0], $l[1]];
            case 'width':
                if ($v === 'auto') {
                    return 'auto';
                }
                $l = Length::parse($v, true);
                if ($l === null) {
                    throw $bad();
                }
                return $l[1] === '%' ? ['pct', $l[0]] : ['len', $l[0], $l[1]];
            case 'height':
                if ($v === 'auto') {
                    return 'auto';
                }
                $l = Length::parse($v);
                return $l === null ? throw $bad() : ['len', $l[0], $l[1]];
            case 'border':
                if ($v === 'none') {
                    return 'none';
                }
                if (!preg_match('/^(\S+)\s+solid\s+(\S+)$/', $v, $m)) {
                    throw $bad();
                }
                $l = Length::parse($m[1]);
                $c = self::colour($m[2]);
                if ($l === null || $c === null) {
                    throw $bad();
                }
                return ['solid', ['len', $l[0], $l[1]], $c];
            case 'count':
                if (!preg_match('/^[1-9][0-9]{0,5}$/', $v)) {
                    throw $bad('a whole number of at least 1');
                }
                return (int) $v;
            case 'gap':
                if ($v === 'normal') {
                    return 'normal';
                }
                $l = Length::parse($v);
                return $l === null ? throw $bad() : ['len', $l[0], $l[1]];
            case 'mark':
                return self::mark($v) ?? throw $bad();
            case 'groupmark':
                return $v === 'none' ? 'none' : (self::mark($v) ?? throw $bad());
            case 'pagelabel':
                if (!preg_match('/^(decimal|lower-roman|upper-roman)(?:\s+([0-9]{1,6}))?$/', $v, $m)) {
                    throw $bad();
                }
                $start = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : null;
                if ($start !== null && ($start < 1 || $start > 999999)) {
                    throw $bad('the number is from 1 to 999999');
                }
                return ['style' => $m[1], 'start' => $start];
            case 'content':
                return self::content($v) ?? throw $bad();
        }
        throw $bad();
    }

    public static function colour(string $v): ?string
    {
        if (preg_match('/^#([0-9a-fA-F]{3})$/', $v, $m)) {
            return '#' . strtolower($m[1][0] . $m[1][0] . $m[1][1] . $m[1][1] . $m[1][2] . $m[1][2]);
        }
        if (preg_match('/^#([0-9a-fA-F]{6})$/', $v, $m)) {
            return '#' . strtolower($m[1]);
        }
        return null;
    }

    /** A quoted mark of section 7.3: no digit, no control character, no quote or backslash inside. */
    private static function mark(string $v): ?string
    {
        if (!preg_match('/^"([^"\\\\]+)"$/u', $v, $m)) {
            return null;
        }
        if (preg_match('/[\p{Nd}\p{Cc}]/u', $m[1])) {
            return null;
        }
        return $m[1];
    }

    /**
     * `none`, or parts: "text", counter(page [, style]), counter(pages [, style]), meta(key).
     *
     * @return list<array<string,string>>|string|null
     */
    private static function content(string $v): array|string|null
    {
        if ($v === 'none') {
            return 'none';
        }
        $parts = [];
        $i = 0;
        $n = strlen($v);
        while ($i < $n) {
            if ($v[$i] === ' ') {
                $i++;
                continue;
            }
            if (preg_match('/\G"([^"\\\\\r\n]*)"/', $v, $m, 0, $i)) {
                $parts[] = ['text', $m[1]];
            } elseif (preg_match('/\Gcounter\(\s*(page|pages)\s*(?:,\s*(decimal|lower-roman|upper-roman)\s*)?\)/', $v, $m, 0, $i)) {
                $parts[] = [$m[1], $m[2] ?? ''];
            } elseif (preg_match('/\Gmeta\(\s*([a-z][a-z0-9-]*)\s*\)/', $v, $m, 0, $i)) {
                $parts[] = ['meta', $m[1]];
            } else {
                return null;
            }
            $i += strlen($m[0]);
        }
        return $parts === [] ? null : $parts;
    }
}
