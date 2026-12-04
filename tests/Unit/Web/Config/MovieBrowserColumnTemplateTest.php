<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use PHPUnit\Framework\TestCase;

/**
 * Movie Browser, a shipped column template and a starter column preset, gives its Size column a
 * fixed width, as most shipped templates give theirs. That width holds the widest size the column
 * shows, such as "1,023.99 MB", which is about 84 pixels in the table's font, with the cell's 20
 * pixels of padding, so no size is cut. At 100 pixels "1,016.31 MB" lost its last 2 pixels.
 */
final class MovieBrowserColumnTemplateTest extends TestCase
{
    private const string FILE = __DIR__ . '/../../../../web/assets/templates/column/movie-browser.json';

    /** The narrowest fixed width that holds "1,023.99 MB" and the cell's padding with room to spare. */
    private const int WIDEST_SIZE_PIXELS = 110;

    public function testTheSizeColumnHoldsTheWidestSize(): void
    {
        $template = json_decode((string) file_get_contents(self::FILE), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($template);
        self::assertIsArray($template['config'] ?? null);
        $widths = [];
        foreach ($template['config'] as $column) {
            self::assertIsArray($column);
            if (($column['key'] ?? '') === 'file.file_size') {
                $widths[] = $column['width'] ?? '';
            }
        }

        self::assertCount(1, $widths, 'Movie Browser shows File Size once.');
        $width = $widths[0];
        self::assertIsString($width);
        self::assertMatchesRegularExpression('/^\d+px$/', $width, 'The Size column keeps a fixed width, as the other shipped templates give theirs.');
        self::assertGreaterThanOrEqual(self::WIDEST_SIZE_PIXELS, (int) $width, 'The Size column is wide enough for "1,023.99 MB".');
    }
}
