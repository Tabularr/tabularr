<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\ReadsFolders;

/**
 * Every page's head carries `data-page-head`, because `app/toast` keeps its toasts below the
 * element that carries it, so a toast in the corner never covers the head's buttons, such as the
 * Task Dashboard's Run Task beside the toast of a failed run.
 *
 * A page's head is the element that holds its `<h1>`. The Media Table has no heading, and its
 * toolbar is its head. A gate or sign-in page draws no topbar and centers its heading in a card,
 * where no toast in the corner reaches it, so it needs no mark.
 */
#[ReadsFolders('src/Web/Views')]
final class PageHeadsKeepToastsClearTest extends TestCase
{
    private const string VIEWS = __DIR__ . '/../../../../src/Web/Views';

    /** The pages drawn without the topbar, whose heading is in a card in the middle of the window. */
    private const array CENTERED_IN_A_CARD = [
        'pages/background-restore.php',
        'pages/claim.php',
        'pages/config-schema.php',
        'pages/connection-sign-in-return.php',
        'pages/database-renamed.php',
        'pages/database-unavailable.php',
        'pages/disk-full.php',
        'pages/login.php',
        'pages/migration.php',
        'pages/no-account.php',
        'pages/restore-offer.php',
        'pages/shared-copy-held.php',
        'pages/startup-failed.php',
    ];

    public function testEveryPageHeadingSitsInAMarkedHead(): void
    {
        $unmarked = [];
        foreach (self::views() as $relative => $source) {
            if (in_array($relative, self::CENTERED_IN_A_CARD, true)) {
                continue;
            }
            foreach (self::unmarkedHeadings($source) as $line) {
                $unmarked[] = $relative . ':' . $line;
            }
        }

        self::assertSame([], $unmarked, 'Put data-page-head on the element that holds this page heading, so app/toast keeps its toasts below the head.');
    }

    public function testTheMediaTableToolbarIsItsPageHead(): void
    {
        $source = (string) file_get_contents(self::VIEWS . '/pages/media-table.php');

        self::assertMatchesRegularExpression('/<section class="content-header" data-page-head>/', $source);
    }

    public function testTheGuardFindsAHeadingOutsideAMarkedHead(): void
    {
        $marked = "<header class=\"x\" data-page-head>\n    <div class=\"t\">\n        <h1>Title</h1>\n";
        $closed = "<header class=\"x\" data-page-head></header>\n<div>\n    <h1>Title</h1>\n";
        $none = "<div class=\"head\">\n    <h1>Title</h1>\n";

        self::assertSame([], self::unmarkedHeadings($marked));
        self::assertSame([3], self::unmarkedHeadings($closed));
        self::assertSame([2], self::unmarkedHeadings($none));
    }

    /**
     * The lines of the headings that no open element carrying `data-page-head` holds. An element
     * holds a heading when it opens before the heading and more `<div>`, `<header>`, and
     * `<section>` tags open than close between the two, which a walk of the tags from the element counts.
     *
     * @return list<int>
     */
    private static function unmarkedHeadings(string $source): array
    {
        $lines = explode("\n", $source);
        $unmarked = [];
        foreach ($lines as $index => $line) {
            if (!str_contains($line, '<h1')) {
                continue;
            }
            // The source before the heading, from the nearest element that carries the mark.
            $before = implode("\n", array_slice($lines, 0, $index)) . "\n" . strstr($line, '<h1', true);
            $mark = preg_match_all('/<(?:div|header|section)\b[^>]*\bdata-page-head\b/', $before, $matches, PREG_OFFSET_CAPTURE);
            $held = false;
            if ($mark > 0) {
                // Walk the tags from the mark: the marked element still holds the heading when
                // no tag closes it on the way.
                preg_match_all('#<(/?)(?:div|header|section)\b#', substr($before, (int) $matches[0][$mark - 1][1]), $tags);
                $depth = 0;
                $held = true;
                foreach ($tags[1] as $closing) {
                    $depth += $closing === '/' ? -1 : 1;
                    if ($depth === 0) {
                        $held = false;
                        break;
                    }
                }
            }
            if (!$held) {
                $unmarked[] = $index + 1;
            }
        }

        return $unmarked;
    }

    /** @return array<string, string> Each view's source by its path under src/Web/Views. */
    private static function views(): array
    {
        $views = [];
        $root = (string) realpath(self::VIEWS);
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            $views[$relative] = (string) file_get_contents($file->getPathname());
        }
        ksort($views);

        return $views;
    }
}
