<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Core\Utils\Cast;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The File Size column of every shipped column template is Auto and holds the widest size it shows,
 * such as "1,023.99 MB", which is about 84 pixels in the table's font, with the cell's 20 pixels of
 * padding, so no size is cut. While Auto-Expand Columns is on the column fits its sizes, and while it
 * is off the column stays at the width it opens at, so that width holds the size too. At 100 pixels
 * "1,016.31 MB" lost its last 2 pixels. The visual suite's own copy of Movie Browser, which
 * media-table-widths.spec.js opens, keeps the template's widths, so its pictures show what a
 * person sees.
 */
final class ColumnTemplateSizeWidthTest extends TestCase
{
    private const string DIR = __DIR__ . '/../../../../web/assets/templates/column/';

    private const string VISUAL_SEED = __DIR__ . '/../../../Visual/VisualFixtureSeed.php';

    /** The narrowest width that holds "1,023.99 MB" and the cell's padding with room to spare. */
    private const int WIDEST_SIZE_PIXELS = 110;

    /** @return array<string, array{string}> The shipped templates that show File Size. */
    public static function templatesWithASize(): array
    {
        $cases = [];
        foreach (glob(self::DIR . '*.json') ?: [] as $file) {
            if (isset(self::widths((string) file_get_contents($file))['file.file_size'])) {
                $cases[basename($file)] = [$file];
            }
        }

        return $cases;
    }

    #[DataProvider('templatesWithASize')]
    public function testTheSizeColumnIsAuto(string $file): void
    {
        self::assertSame('auto', self::widths((string) file_get_contents($file))['file.file_size'] ?? null, basename($file));
    }

    public function testAnAutoSizeColumnOpensWideEnoughForTheWidestSize(): void
    {
        self::assertGreaterThanOrEqual(10, count(self::templatesWithASize()));
        $size = MediaColumnReferenceCatalog::columns()['file.file_size'] ?? [];

        self::assertGreaterThanOrEqual(self::WIDEST_SIZE_PIXELS, (int) Cast::toString($size['default_width'] ?? ''));
        self::assertGreaterThanOrEqual(self::WIDEST_SIZE_PIXELS, (int) MediaColumnReferenceCatalog::autoBarWidth('file.file_size'), 'A size bar is as long as the column, so it never makes the column narrower.');
    }

    public function testTheVisualSuitesMovieBrowserHasTheTemplatesWidths(): void
    {
        $seed = (string) file_get_contents(self::VISUAL_SEED);
        $found = preg_match("/\\(9008, 'column', 'Movie Browser', 0, 0,\\s*'([^']+)'/", $seed, $match);
        self::assertSame(1, $found, 'The visual seed holds its copy of Movie Browser.');
        self::assertArrayHasKey(1, $match);
        $template = self::widths((string) file_get_contents(self::DIR . 'movie-browser.json'));
        $copy = self::widths($match[1]);

        self::assertSame('auto', $copy['file.file_size'] ?? null);
        $shared = array_intersect_key($template, $copy);
        self::assertGreaterThanOrEqual(6, count($shared));
        self::assertSame($shared, array_intersect_key($copy, $template));
    }

    /**
     * Each column's width by its key, from a template file, whose columns are under `config`, or from a
     * preset's saved text, which is the list itself.
     *
     * @return array<string, string>
     */
    private static function widths(string $json): array
    {
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $widths = [];
        foreach (Cast::toList($decoded['config'] ?? $decoded) as $column) {
            $column = Cast::toStringKeyedArray($column);
            $widths[Cast::toString($column['key'] ?? '')] = Cast::toString($column['width'] ?? '');
        }

        return $widths;
    }
}
