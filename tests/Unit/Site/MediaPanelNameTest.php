<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The manual, the guides, and the website call the side panel of the Media Table the media
 * panel, because that is the name Tabularr shows on its button, on its landmark, and on
 * Settings → Media Table. A page that says "detail panel" names something the reader never
 * finds on screen.
 *
 * Released changelog entries keep the words they shipped with. The manual page keeps its
 * file name `the-detail-panel.md`, because the app opens the page by that path and
 * site/README.md gives no way to move a page.
 */
final class MediaPanelNameTest extends TestCase
{
    private const string REPO_ROOT = __DIR__ . '/../../..';

    /** A space, or a line break inside a paragraph. */
    private const string GAP = '(?:[ \t]+|[ \t]*\R[ \t]*)';

    /** About 300 pages are read, so a shorter list means the test is not reading them. */
    private const int FILE_FLOOR = 200;

    public function testNoPageCallsTheMediaPanelTheDetailPanel(): void
    {
        $read = 0;
        $offenders = [];
        foreach (self::files() as $file) {
            $read++;
            $text = (string) file_get_contents(self::REPO_ROOT . '/' . $file);
            // A link's target is a path and not a name, so the file name in it is not read.
            $text = (string) preg_replace('/\]\([^)]*\)/', '](link)', $text);
            if (preg_match_all('/\bdetail' . self::GAP . 'panel/i', $text, $matches, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($matches[0] as [, $offset]) {
                    $offenders[] = $file . ':' . (substr_count(substr($text, 0, $offset), "\n") + 1);
                }
            }
        }

        self::assertGreaterThan(self::FILE_FLOOR, $read);
        self::assertSame([], $offenders, "Write media panel:\n  " . implode("\n  ", $offenders));
    }

    public function testThePanelsManualPageIsTitledTheMediaPanel(): void
    {
        $page = (string) file_get_contents(self::REPO_ROOT . '/site/content/manual/media-table/the-detail-panel.md');

        self::assertMatchesRegularExpression('/^---\R(?:.*\R)*?title: The media panel\R/', $page);
    }

    /** @return list<string> */
    private static function files(): array
    {
        $files = [];
        foreach (['site/content', 'site/templates'] as $tree) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::REPO_ROOT . '/' . $tree, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if (!$file instanceof SplFileInfo || !in_array($file->getExtension(), ['md', 'php'], true)) {
                    continue;
                }
                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen(self::REPO_ROOT) + 1));
                if (str_starts_with($relative, 'site/content/changelog/')) {
                    continue;
                }
                $files[] = $relative;
            }
        }
        sort($files);

        return $files;
    }
}
