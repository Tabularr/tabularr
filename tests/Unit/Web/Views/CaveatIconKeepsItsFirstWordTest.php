<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The warning icon of a caveat in a description stays on the line of the caveat's first word.
 *
 * Font Awesome draws an icon as an inline block, and a line may break after an inline block. The
 * caveat icon is an inline glyph instead, in the app and on the website, and the caveat's text
 * follows it with no space between them, so no line breaks there.
 */
final class CaveatIconKeepsItsFirstWordTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    #[Test]
    public function theIconIsAnInlineGlyphInTheAppAndOnTheWebsite(): void
    {
        foreach (['web/assets/css/app/base.css', 'site/public/assets/site.css'] as $sheet) {
            $css = (string) file_get_contents(self::ROOT . '/' . $sheet);
            self::assertMatchesRegularExpression('/\.caveat-icon \{[^}]*--fa-display: inline;/', $css, $sheet);
        }
    }

    #[Test]
    public function noSpaceFollowsTheIcon(): void
    {
        $found = 0;
        $wrong = [];
        foreach (['src/Web/Views', 'web/assets/js/app'] as $folder) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::ROOT . '/' . $folder, FilesystemIterator::SKIP_DOTS)) as $file) {
                if (!$file instanceof SplFileInfo || !in_array($file->getExtension(), ['php', 'js'], true)) {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                preg_match_all('~caveat-icon[^<]*</i>(.)~', $source, $matches);
                foreach ($matches[1] as $next) {
                    $found++;
                    if (trim($next) === '') {
                        $wrong[] = $file->getFilename();
                    }
                }
            }
        }

        self::assertGreaterThanOrEqual(3, $found);
        self::assertSame([], $wrong, 'A space after the caveat icon lets a line break between it and its first word.');
    }
}
