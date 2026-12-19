<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * Every Check Again, Refresh, and Try Again button that answers in place carries `data-recheck`
 * and a rotate icon, so app/recheck-button keeps it busy, disabled, and turning for a second
 * at the least, and a check that answers at once still shows that it ran.
 *
 * The Libraries page's warning that library paths cannot be opened answered Check Again in a few
 * milliseconds with the same warning, so the button seemed to do nothing. A link with one of
 * these names loads a whole page, which the browser shows on its own, so only buttons count. So
 * does a button on a page drawn through layout-gate.php, which loads no script and no icon font,
 * and whose buttons post a form that loads the whole page.
 */
final class RecheckButtonsShowTheirWorkTest extends TestCase
{
    private const array LABELS = ['Check Again', 'Refresh', 'Try Again'];

    /** The pages drawn through layout-gate.php, from the repository's root. */
    private const array GATE_PAGES = [
        'src/Web/Views/pages/background-restore.php',
        'src/Web/Views/pages/database-unavailable.php',
        'src/Web/Views/pages/migration.php',
        'src/Web/Views/pages/restore-offer.php',
    ];

    /** The folders whose views, presenters, and scripts draw buttons. */
    private const array SOURCES = ['src/Web/Views', 'src/Web/Presenters', 'web/assets/js/app'];

    public function testEveryButtonThatChecksAgainInPlaceShowsItsWork(): void
    {
        $root = dirname(__DIR__, 4);
        $found = [];
        $missing = [];
        foreach (self::SOURCES as $folder) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $folder, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file instanceof \SplFileInfo || !in_array($file->getExtension(), ['php', 'js'], true)
                    || in_array(str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1)), self::GATE_PAGES, true)) {
                    continue;
                }
                // A presenter writes a button as PHP strings joined with dots, so the joins go first.
                $source = (string) preg_replace("/'\s*\.\s*'/", '', (string) file_get_contents($file->getPathname()));
                if (preg_match_all('/<button\b(?:(?!<\/button>).)*<\/button>/s', $source, $matches) === false) {
                    continue;
                }
                foreach ($matches[0] as $button) {
                    $label = trim((string) preg_replace('/\s+/', ' ', strip_tags((string) preg_replace('/<\?(?:php|=).*?\?>/s', '', $button))));
                    if (!in_array($label, self::LABELS, true)) {
                        continue;
                    }
                    $where = substr($file->getPathname(), strlen($root) + 1) . ': ' . $label;
                    $found[] = $where;
                    if (!str_contains($button, 'data-recheck="') || !str_contains($button, 'fa-rotate')) {
                        $missing[] = $where;
                    }
                }
            }
        }

        self::assertGreaterThanOrEqual(20, count($found), 'The scan finds the buttons it guards.');
        self::assertSame([], $missing, 'Each of these buttons carries data-recheck and a rotate icon.');
    }
}
