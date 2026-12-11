<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * When the Edit Tracks list is too narrow for the one line grid, each track's codec and its pills,
 * such as 704x384 or 228 cues, move to a second line, and that line follows the columns of the
 * first: the codec starts under the language field and the pills under the title field, so the two
 * lines read as columns at every width where the layout is used.
 */
final class EditTracksNarrowLineFollowsTheColumnsTest extends TestCase
{
    private const string SHEET = 'web/assets/css/app/edit-tracks.css';

    /** @return iterable<string, array{int}> */
    public static function widths(): iterable
    {
        yield 'below 1082 pixels' => [1082];
        yield 'below 780 pixels' => [780];
    }

    #[Test]
    #[DataProvider('widths')]
    public function theCodecStartsUnderTheLanguageAndThePillsUnderTheTitle(int $width): void
    {
        $rows = self::areas(self::rule(self::block($width), '.et-track'));
        self::assertCount(2, $rows, 'The narrow track is two lines.');
        [$first, $second] = $rows;

        self::assertSame(array_search('language', $first, true), array_search('codec', $second, true), 'The codec starts under the language field.');
        self::assertSame(array_search('title', $first, true), array_search('spec', $second, true), 'The pills start under the title field.');
        self::assertNotContains('info', $second, 'The codec and the pills each have their own area.');
    }

    #[Test]
    #[DataProvider('widths')]
    public function noPaddingPutsThePillsInAPlaceOfTheirOwn(int $width): void
    {
        self::assertStringNotContainsString('padding-inline-start', self::block($width));
    }

    #[Test]
    public function thePillsKeepALittleMoreSpaceFromTheFieldsAbove(): void
    {
        $track = self::rule(self::block(1082), '.et-track');
        self::assertSame(1, preg_match('/row-gap:\s*var\(--space-(\d+)\);/', $track, $gap));
        self::assertGreaterThan(1, (int) ($gap[1] ?? 0));
    }

    /**
     * The block of the container query that applies below the width, with its comments removed.
     */
    private static function block(int $width): string
    {
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/' . self::SHEET);
        $css = (string) preg_replace('#/\*.*?\*/#s', '', $css);
        $head = '@container et-list (width < ' . $width . 'px) {';
        $start = strpos($css, $head);
        self::assertNotFalse($start, $head . ' is not in ' . self::SHEET);
        $depth = 0;
        for ($index = $start + strlen($head) - 1, $length = strlen($css); $index < $length; $index++) {
            $depth += match ($css[$index]) {
                '{' => 1,
                '}' => -1,
                default => 0,
            };
            if ($depth === 0) {
                return substr($css, $start, $index - $start + 1);
            }
        }
        self::fail($head . ' is not closed.');
    }

    /** The declarations of the rule whose selector is exactly the one given, within the block. */
    private static function rule(string $block, string $selector): string
    {
        self::assertSame(1, preg_match('/(?:^|[{}])\s*' . preg_quote($selector, '/') . '\s*\{([^}]*)\}/', $block, $match), $selector . ' has no rule of its own.');

        return $match[1] ?? '';
    }

    /**
     * The rows of the rule's grid-template-areas, each a list of its area names.
     *
     * @return list<list<string>>
     */
    private static function areas(string $declarations): array
    {
        self::assertSame(1, preg_match('/grid-template-areas:([^;]+);/', $declarations, $match));
        preg_match_all('/"([^"]+)"/', $match[1] ?? '', $rows);

        return array_map(static fn(string $row): array => preg_split('/\s+/', trim($row)) ?: [], $rows[1]);
    }
}
