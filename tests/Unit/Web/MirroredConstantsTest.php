<?php

declare(strict_types=1);

namespace Tests\Unit\Web;

use App\Config\SettingsRegistry;
use App\Core\AppVersion;
use App\MediaTable\Fields\MediaTableMetadata;
use App\Web\Services\MediaTableService;
use App\Web\Services\MediaTreeService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Numbers that exist in more than one file and are held together by a comment.
 *
 * Each of these is documented in its own source as needing to match something else.
 * "kept in sync manually", "Must match … in state.js", "Do NOT change this number in
 * isolation". A comment is the weakest possible enforcement: it is addressed to whoever
 * reads that file, and the person changing the value is usually reading the other one.
 *
 * These are all correct today. They are gated because the failure mode is a wrong number
 * rather than an error. Nothing throws when two "row height in pixels" constants differ,
 * the table just anchors to a different row than it scrolled to.
 */
final class MirroredConstantsTest extends TestCase
{
    /**
     * The table's row height has three homes and one authority. PHP owns it; layout.php
     * injects it into CSS as `--table-row-height` and media-table.php as `data-row-height`,
     * so those two are derived and cannot drift. The grid's number is a fallback for a shell
     * that carries no height, and it can.
     *
     * Two fallbacks for the same height have drifted before, 38 against 36, and the table
     * then jumped to the wrong row on a cold start.
     */
    public function testTheJavascriptRowHeightFallbacksMatchThePhpAuthority(): void
    {
        $authoritative = MediaTableMetadata::VIRTUAL_SCROLL_ROW_HEIGHT_PX;

        self::assertSame(
            $authoritative,
            $this->intFromJs('web/assets/js/app/media-grid.js', '/Number\(shell\.dataset\.rowHeight\)\s*\|\|\s*(\d+)/'),
            'media-grid.js has a different fallback row height from the PHP constant.',
        );
    }

    /**
     * Two descendant caps, in two services, one of which says in as many words that it is
     * "kept in sync manually". MediaTableService's cap decides how many rows are
     * actually fetched; MediaTreeService's decides whether the "showing first N files"
     * truncation notice appears and what N it names.
     *
     * Raising only the fetching one gives the user 5,000 rows and a message insisting
     * they are seeing the first 2,000. Raising only the message one promises rows that
     * were never fetched. Neither errors.
     */
    public function testBothDescendantCapsAgree(): void
    {
        self::assertSame(
            $this->privateInt(MediaTableService::class, 'DESCENDANTS_CAP'),
            $this->privateInt(MediaTreeService::class, 'DESCENDANTS_CAP'),
            'The fetch cap and the truncation-message cap disagree, so the notice would '
            . 'quote a number of rows that is not the number fetched.',
        );
    }

    /** Sanity: the caps are a real bound, not a leftover 0 that disables the guard. */
    public function testTheDescendantCapIsAMeaningfulBound(): void
    {
        self::assertGreaterThan(0, $this->privateInt(MediaTableService::class, 'DESCENDANTS_CAP'));
    }

    /**
     * The most paths one copy or drag carries. The server refuses a lookup past its number,
     * and the page refuses a drag and a copy past its own, with a toast naming it.
     *
     * A page number above the server's sends lookups the server answers with a 422, and the
     * copy is refused with "could not be looked up". A page number below it refuses drags the
     * server would have answered, and the toast names a limit the server does not have.
     */
    public function testTheJavascriptSelectionPathCapMatchesThePhpAuthority(): void
    {
        self::assertSame(
            SettingsRegistry::SELECTION_PATHS_MAX,
            $this->intFromJs('web/assets/js/app/selection-paths.js', '/export const SELECTION_PATHS_MAX\s*=\s*(\d+)/'),
            'selection-paths.js SELECTION_PATHS_MAX has a different value from SettingsRegistry::SELECTION_PATHS_MAX.',
        );
    }

    /** @param class-string $class */
    private function privateInt(string $class, string $name): int
    {
        $value = (new ReflectionClass($class))->getConstant($name);
        self::assertIsInt($value, $class . '::' . $name . ' is no longer an int constant.');

        return $value;
    }

    /**
     * Reads a single integer out of a JavaScript source. The pattern must match exactly
     * once-ish: a miss fails loudly here rather than letting the comparison pass against
     * a default.
     */
    /**
     * The app's display name has one authority in PHP. The browser modules that name the app,
     * the tab title, desktop notifications and the desktop settings page, read core.js's copy.
     */
    public function testTheJavascriptAppNameMatchesThePhpAuthority(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/web/assets/js/app/core.js');
        self::assertIsString($source, 'Could not read core.js');
        if (preg_match('/export const APP_NAME = "([^"]+)";/', $source, $match) !== 1) {
            self::fail('core.js no longer exports APP_NAME; the scan has collapsed.');
        }

        self::assertSame(AppVersion::NAME, $match[1], 'core.js APP_NAME differs from AppVersion::NAME.');
    }

    private function intFromJs(string $relativePath, string $pattern): int
    {
        $path = dirname(__DIR__, 3) . '/' . $relativePath;
        $source = file_get_contents($path);
        self::assertIsString($source, 'Could not read ' . $relativePath);

        if (preg_match($pattern, $source, $match) !== 1) {
            self::fail($relativePath . ' no longer contains ' . $pattern . '; the scan has collapsed.');
        }

        return (int) $match[1];
    }
}
