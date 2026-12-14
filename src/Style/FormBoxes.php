<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Style;

/** The fixed boxes of form fields (LAYOUT.md 5.1). Their size comes from the style, never from the value. */
final class FormBoxes
{
    /**
     * @param string $kind field, check or choice
     * @param array<string,mixed> $computed the field element's computed style
     * @param int|null $available the available width in units, for a percentage `width` and for fitting
     * @return array{width: int, height: int, inset: int} `inset` is how far a check's square is in from each edge
     */
    public static function size(string $kind, array $computed, ?int $available = null): array
    {
        $em = $computed['font-size'];
        $w = $computed['width'];
        if ($w === 'auto') {
            $width = $kind === 'field' ? 12 * $em : Length::divRound(8 * $em, 10);
        } elseif (is_array($w)) {
            $width = Length::divRound(($available ?? 0) * $w[1], 1000000);
        } else {
            $width = $w;
        }
        if ($available !== null && $width > $available && $available > 0 && is_array($w)) {
            $width = $available;
        }
        $height = $kind === 'field' ? StyleResolver::lineHeightUnits($computed) : $width;
        return ['width' => $width, 'height' => $height, 'inset' => Length::divRound($width, 4)];
    }
}
