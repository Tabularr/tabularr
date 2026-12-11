<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An Edit Tracks row stays on one line only while its Info column holds the chips of a 4K Dolby
 * Vision video whole, and a narrower list puts the row on two lines, where the chips have the
 * line under the fields to themselves.
 *
 * The test reads the widths of the one line grid from the stylesheet, works out how wide the
 * Info column is in a list exactly as wide as the two line layout's breakpoint, and compares it
 * with what the chips need. The chips of a 4K Dolby Vision video, "4K", "23.976 fps", "10-bit",
 * and "DV HDR10", measured 272 px in the browser on 2026-12-11, which is the widest set of Info
 * chips a video track shows.
 */
final class EditTracksInfoChipsShowWholeTest extends TestCase
{
    private const string SHEET = 'web/assets/css/app/edit-tracks.css';

    private const string TOKENS = 'web/assets/css/app/tokens.css';

    /** The width the Info chips of a 4K Dolby Vision video need, in CSS pixels. */
    private const float WIDEST_INFO_CHIPS = 272.0;

    /** The width of a rem, which the stylesheet's minimums use. */
    private const float REM = 16.0;

    #[Test]
    public function theOneLineRowKeepsTheInfoChipsOfA4kDolbyVisionVideoWhole(): void
    {
        $breakpoint = self::twoLineBreakpoint();

        self::assertGreaterThanOrEqual(
            self::WIDEST_INFO_CHIPS,
            self::infoColumnWidth($breakpoint),
            sprintf('In a list %d px wide the row is on one line, so its Info column has to hold the chips whole.', $breakpoint),
        );
    }

    #[Test]
    public function aListOnePixelNarrowerWouldStillCutTheChipsOnOneLine(): void
    {
        // The breakpoint sits where the chips first fit, so the two line row is not used in a
        // list that could show them on one line.
        self::assertLessThan(self::WIDEST_INFO_CHIPS, self::infoColumnWidth(self::twoLineBreakpoint() - 2));
    }

    /** The width below which a row takes two lines, the widest `@container et-list` query. */
    private static function twoLineBreakpoint(): int
    {
        preg_match_all('/@container\s+et-list\s*\(\s*width\s*<\s*(\d+)px\s*\)/', self::css(self::SHEET), $matches);
        $widths = array_map(intval(...), $matches[1]);
        if ($widths === []) {
            self::fail('The sheet has no container query for the two line row.');
        }

        return max($widths);
    }

    /**
     * The width of the Info column of a one line row in a list `$listWidth` wide. A row fills
     * the list, so the columns share what its padding, borders, gaps, and fixed columns leave,
     * by their `fr` weights, and an elastic column never goes below its minimum.
     */
    private static function infoColumnWidth(int $listWidth): float
    {
        $variables = self::variables();
        $tracks = self::tracks($variables['--et-cols'] ?? '');
        self::assertCount(8, $tracks, 'The one line row has eight columns.');

        $fixed = 0.0;
        $elastic = [];
        foreach ($tracks as $index => $track) {
            if (preg_match('/^minmax\((.+),\s*([\d.]+)fr\)$/', $track, $parts) === 1) {
                $elastic[$index] = ['min' => self::length($parts[1], $variables), 'fr' => (float) $parts[2]];
                continue;
            }
            $fixed += self::length($track, $variables);
        }

        $gap = self::length($variables['--et-col-gap'] ?? '', $variables);
        $padding = self::length('var(--space-3)', $variables);
        $free = $listWidth - 2 * $padding - 2 - (count($tracks) - 1) * $gap - $fixed;

        // An elastic column whose share falls below its minimum keeps the minimum, and the
        // others share the rest.
        $weights = array_sum(array_column($elastic, 'fr'));
        foreach ($elastic as $index => $column) {
            if ($free * $column['fr'] / $weights < $column['min']) {
                $free -= $column['min'];
                $weights -= $column['fr'];
                unset($elastic[$index]);
            }
        }

        // The Info column is the fourth: select, track, codec, then Info.
        self::assertArrayHasKey(3, $elastic, 'The Info column takes a share of the spare width.');

        return $free * $elastic[3]['fr'] / $weights;
    }

    /**
     * The custom properties of `.et-modal` and the spacing and control tokens they name.
     *
     * @return array<string, string>
     */
    private static function variables(): array
    {
        $variables = [];
        foreach ([self::TOKENS => ':root', self::SHEET => '.et-modal'] as $sheet => $selector) {
            self::assertSame(1, preg_match('/(?:^|\})\s*' . preg_quote($selector, '/') . '\s*\{([^}]*)\}/', self::css($sheet), $block), $selector . ' has a rule in ' . $sheet);
            preg_match_all('/(--[\w-]+)\s*:\s*([^;]+);/', $block[1] ?? '', $declarations, PREG_SET_ORDER);
            foreach ($declarations as $declaration) {
                $variables[$declaration[1]] ??= trim($declaration[2]);
            }
        }

        return $variables;
    }

    /**
     * The tracks of a grid template, split at the spaces outside parentheses.
     *
     * @return list<string>
     */
    private static function tracks(string $template): array
    {
        $tracks = [];
        $current = '';
        $depth = 0;
        foreach (str_split(trim($template)) as $character) {
            $depth += match ($character) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };
            if ($depth === 0 && ctype_space($character)) {
                if ($current !== '') {
                    $tracks[] = $current;
                }
                $current = '';
                continue;
            }
            $current .= $character;
        }

        return $current === '' ? $tracks : [...$tracks, $current];
    }

    /**
     * A length in pixels: a sum of terms, each a number with px or rem, a `var()`, or a whole
     * number times one of those, inside an optional `calc()`.
     *
     * @param array<string, string> $variables
     */
    private static function length(string $value, array $variables): float
    {
        $value = trim($value);
        if (preg_match('/^calc\((.*)\)$/s', $value, $inner) === 1) {
            $value = $inner[1];
        }

        $total = 0.0;
        foreach (preg_split('/\s+\+\s+/', $value) ?: [] as $term) {
            $factor = 1.0;
            if (preg_match('/^([\d.]+)\s*\*\s*(.+)$/', trim($term), $product) === 1) {
                $factor = (float) $product[1];
                $term = $product[2];
            }
            $total += $factor * self::term(trim($term), $variables);
        }

        return $total;
    }

    /** @param array<string, string> $variables */
    private static function term(string $term, array $variables): float
    {
        if (preg_match('/^var\((--[\w-]+)\)$/', $term, $name) === 1) {
            self::assertArrayHasKey($name[1], $variables, $name[1] . ' is declared.');

            return self::length($variables[$name[1]], $variables);
        }
        if (preg_match('/^([\d.]+)(px|rem)$/', $term, $number) === 1) {
            return (float) $number[1] * ($number[2] === 'rem' ? self::REM : 1.0);
        }
        self::fail('The length "' . $term . '" is not one this test reads.');
    }

    /** A stylesheet with its comments removed. */
    private static function css(string $sheet): string
    {
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/' . $sheet);

        return (string) preg_replace('#/\*.*?\*/#s', '', $css);
    }
}
