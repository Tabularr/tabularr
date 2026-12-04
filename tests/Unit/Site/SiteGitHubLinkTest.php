<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use App\Core\AppVersion;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Site\View\LayoutView;
use Site\View\SiteUrls;
use Site\View\Templates;
use SplFileInfo;

/**
 * Holds the links to Tabularr's GitHub repository to the one address `SiteUrls::GITHUB` keeps, and
 * the header's GitHub mark to the size and the colors of the theme button beside it.
 */
final class SiteGitHubLinkTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /** The folders of the three websites' code and templates, which name the repository only through `SiteUrls`. */
    private const array CODE = [
        'site/src',
        'site/templates',
        'site/bin',
        'site/public',
        'presets/src',
        'presets/templates',
        'feedback/src',
        'feedback/templates',
    ];

    /** The websites name the repository that Tabularr itself names. */
    public function testTheRepositoryAddressIsTheOneTabularrNames(): void
    {
        self::assertSame(AppVersion::REPOSITORY_URL, SiteUrls::GITHUB);
    }

    /**
     * Only `SiteUrls` writes the repository's address, so every link to the repository changes with it.
     */
    public function testOnlySiteUrlsWritesTheRepositoryAddress(): void
    {
        $writers = [];
        foreach (self::CODE as $folder) {
            if (!is_dir(self::ROOT . '/' . $folder)) {
                continue;
            }
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::ROOT . '/' . $folder, RecursiveDirectoryIterator::SKIP_DOTS));
            /** @var SplFileInfo $file */
            foreach ($files as $file) {
                if (!in_array($file->getExtension(), ['php', 'js', 'css', 'html'], true)) {
                    continue;
                }
                if (stripos((string) file_get_contents($file->getPathname()), 'github.com/tabularr') !== false) {
                    $writers[] = $folder . '/' . substr($file->getPathname(), strlen(self::ROOT . '/' . $folder) + 1);
                }
            }
        }

        self::assertSame(['site/src/View/SiteUrls.php'], array_map(static fn(string $path): string => str_replace('\\', '/', $path), $writers));
    }

    /**
     * The Feedback page's two buttons lead to the repository's issues and to its private reporting.
     */
    public function testTheFeedbackButtonsLeadToTheRepository(): void
    {
        $page = (new Templates(self::ROOT . '/site/templates'))->render('feedback', new \stdClass());

        self::assertStringContainsString('href="' . SiteUrls::GITHUB . '/issues">Open an issue</a>', $page);
        self::assertStringContainsString('href="' . SiteUrls::GITHUB . '/security/advisories/new">Report a security problem</a>', $page);
    }

    /**
     * The header of every host shows the GitHub mark just before the theme button, as a link to the
     * repository with a name a screen reader reads and a picture it skips.
     */
    public function testTheHeaderLinksToTheRepositoryBesideTheThemeButton(): void
    {
        foreach ([SiteUrls::MAIN, SiteUrls::PRESETS, SiteUrls::FEEDBACK] as $host) {
            $page = $this->render($host);
            if (preg_match('~<div class="head-right">(.*?)</div>\s*</div>\s*</header>~s', $page, $right) !== 1) {
                self::fail("The header on {$host} has no right side.");
            }

            self::assertMatchesRegularExpression(
                '~<a class="head-icon" href="' . preg_quote(SiteUrls::GITHUB, '~') . '" title="Tabularr on GitHub" aria-label="Tabularr on GitHub">\s*<svg [^>]*aria-hidden="true">.*?</svg>\s*</a>\s*<button class="theme-btn head-icon" type="button" id="theme-btn"~s',
                $right[1],
                $host,
            );
        }
    }

    /**
     * One rule draws the theme button and the GitHub link, so the two share their size, their
     * colors in either theme, and their hover.
     */
    public function testTheThemeButtonAndTheGitHubLinkShareOneLook(): void
    {
        $css = (string) file_get_contents(self::ROOT . '/site/public/assets/site.css');

        self::assertMatchesRegularExpression('~^\.head-icon \{ display: grid; place-items: center; width: 36px; height: 34px; color: var\(--text\); background: var\(--surface\); border: 1px solid var\(--border\); border-radius: 8px; cursor: pointer; \}$~m', $css);
        self::assertMatchesRegularExpression('~^\.head-icon:hover \{ color: var\(--accent-text\); text-decoration: none; border-color: var\(--accent\); \}$~m', $css);
        self::assertMatchesRegularExpression('~^\.head-icon svg \{ width: 17px; height: 17px; \}$~m', $css);
        self::assertDoesNotMatchRegularExpression('~^\.theme-btn(:hover| svg)? \{~m', $css);
    }

    /**
     * The GitHub link makes the header's right side 46 pixels wider, so the search box gives way at
     * 1120 pixels and not 1080, which keeps the logo from running into the menu at the widths
     * between. A browser at 1081 to 1108 pixels wide showed them touching with the old width.
     */
    public function testTheSearchBoxGivesWayBeforeTheLogoMeetsTheMenu(): void
    {
        $css = (string) file_get_contents(self::ROOT . '/site/public/assets/site.css');

        self::assertMatchesRegularExpression('~@media \(width <= 1120px\) \{\n    header\.site \.wrap \{ gap: 18px; \}\n(?:    [^\n]*\n)*?    \.search-pill \{ display: none; \}\n\}~', $css);
    }

    private function render(string $here): string
    {
        return (new Templates(self::ROOT . '/site/templates'))->render('layout', new LayoutView(
            'A page',
            '',
            'about',
            'about',
            '<main>A page</main>',
            ['guides', 'manual', 'api'],
            new SiteUrls($here),
            true,
        ));
    }
}
