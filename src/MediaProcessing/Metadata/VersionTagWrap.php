<?php

declare(strict_types=1);

namespace App\MediaProcessing\Metadata;

/**
 * How a standalone version tag is written into a filename.
 *
 * When the tag is merged into an existing Custom Formats bracket the wrap is ignored, and
 * the token inside is the bare `{prefix}v{n}`.
 *
 * {@see self::Automatic} follows the Custom Formats token in the pulled Sonarr and Radarr
 * layout. `{[Custom Formats]}` gives brackets, `{(Custom Formats)}` gives parentheses,
 * `{.Custom Formats}` gives dotted, and `{Custom Formats}` gives space.
 */
enum VersionTagWrap: string
{
    case Automatic = 'automatic';
    case Brackets = 'brackets';
    case Parens = 'parens';
    case Dotted = 'dotted';
    case Space = 'space';

    /**
     * @return list<self>
     */
    public static function casesInUiOrder(): array
    {
        return [self::Automatic, self::Brackets, self::Parens, self::Dotted, self::Space];
    }

    /**
     * Wrap implied by a naming-format string. An empty string, or one with no Custom
     * Formats token, falls back to brackets, which is the TRaSH and *arr default.
     */
    public static function fromLayout(string $layout): self
    {
        if ($layout === '' || preg_match('/\{([^}]*)Custom Formats([^}]*)\}/i', $layout, $m) !== 1) {
            return self::Brackets;
        }

        $before = rtrim($m[1]);
        $lead = $before === '' ? '' : substr($before, -1);

        return match ($lead) {
            '[' => self::Brackets,
            '(' => self::Parens,
            '.' => self::Dotted,
            default => self::Space,
        };
    }

    public function label(string $prefix): string
    {
        return match ($this) {
            self::Automatic => 'Automatic',
            self::Brackets => 'Brackets',
            self::Parens => 'Parentheses',
            self::Dotted => 'Dotted',
            self::Space => 'Space',
        };
    }

    /**
     * Characters that wrap the stamp on the left and right. Dotted and space use the same
     * delimiter on both sides, and the editor drops a side that would dangle at either end
     * of the stem or double an existing neighbor.
     *
     * @return array{0: string, 1: string}
     */
    public function sides(): array
    {
        return match ($this) {
            self::Automatic, self::Brackets => ['[', ']'],
            self::Parens => ['(', ')'],
            self::Dotted => ['.', '.'],
            self::Space => [' ', ' '],
        };
    }

    /**
     * The token as it appears as its own unit, wrapped on both sides.
     */
    public function wrapToken(string $stamp): string
    {
        [$left, $right] = $this->sides();

        return $left . $stamp . $right;
    }
}
