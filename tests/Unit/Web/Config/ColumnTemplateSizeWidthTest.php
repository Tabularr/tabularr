<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every shipped column template that gives its File Size column a fixed width gives it one that
 * holds the widest size the column shows, such as "1,023.99 MB", which is about 84 pixels in the
 * table's font, with the cell's 20 pixels of padding, so no size is cut. At 100 pixels
 * "1,016.31 MB" lost its last 2 pixels. The visual suite's own copy of Movie Browser, which
 * media-table-widths.spec.js opens, keeps the template's width, so its pictures show what a
 * person sees.
 */
final class ColumnTemplateSizeWidthTest extends TestCase
{
    private const string DIR = __DIR__ . '/../../../../web/assets/templates/column/';

    private const string VISUAL_SEED = __DIR__ . '/../../../Visual/VisualFixtureSeed.php';

    /** The narrowest fixed width that holds "1,023.99 MB" and the cell's padding with room to spare. */
    private const int WIDEST_SIZE_PIXELS = 110;

    /**
     * The shipped templates whose File Size column has a fixed width, which a template that leaves
     * the column to fit its values does not.
     *
     * @return array<string, array{string}>
     */
    public static function fixedSizeTemplates(): array
    {
        $cases = [];
        foreach (glob(self::DIR . '*.json') ?: [] as $file) {
            $width = self::sizeWidth(self::columns((string) file_get_contents($file)));
            if ($width !== null && $width !== 'auto') {
                $cases[basename($file)] = [$file];
            }
        }

        return $cases;
    }

    public function testTheTemplatesWithAFixedSizeWidthAreTheEightAndMovieBrowser(): void
    {
        self::assertSame(
            ['episode-anomalies.json', 'folder-review.json', 'movie-browser.json', 'music-browser.json', 'playback-summary.json',
                'quality-review.json', 'season-consistency.json', 'storage-review.json', 'tv-episode-browser.json'],
            array_keys(self::fixedSizeTemplates()),
        );
    }

    #[DataProvider('fixedSizeTemplates')]
    public function testTheSizeColumnHoldsTheWidestSize(string $file): void
    {
        self::assertWideEnough(self::sizeWidth(self::columns((string) file_get_contents($file))), basename($file));
    }

    public function testTheVisualSuitesMovieBrowserHoldsTheWidestSize(): void
    {
        $seed = (string) file_get_contents(self::VISUAL_SEED);
        $found = preg_match("/\\(9008, 'column', 'Movie Browser', 0, 0,\\s*'([^']+)'/", $seed, $match);
        self::assertSame(1, $found, 'The visual seed holds its copy of Movie Browser.');
        self::assertArrayHasKey(1, $match);

        self::assertWideEnough(self::sizeWidth(self::columns($match[1])), 'The visual seed\'s Movie Browser');
    }

    private static function assertWideEnough(?string $width, string $where): void
    {
        self::assertIsString($width, $where . ' shows File Size.');
        self::assertMatchesRegularExpression('/^\d+px$/', $width, $where . ' keeps a fixed width for File Size.');
        self::assertGreaterThanOrEqual(self::WIDEST_SIZE_PIXELS, (int) $width, $where . '\'s File Size column is wide enough for "1,023.99 MB".');
    }

    /**
     * The columns of a template file, whose columns are under `config`, or of a preset's saved
     * text, which is the list itself.
     *
     * @return list<mixed>
     */
    private static function columns(string $json): array
    {
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $columns = $decoded['config'] ?? $decoded;
        self::assertIsArray($columns);

        return array_values($columns);
    }

    /**
     * The width of the one File Size column, or null when there is none.
     *
     * @param list<mixed> $columns
     */
    private static function sizeWidth(array $columns): ?string
    {
        $widths = [];
        foreach ($columns as $column) {
            if (is_array($column) && ($column['key'] ?? '') === 'file.file_size') {
                $widths[] = $column['width'] ?? '';
            }
        }
        self::assertLessThanOrEqual(1, count($widths), 'A template shows File Size once.');

        return $widths === [] ? null : (is_string($widths[0]) ? $widths[0] : '');
    }
}
