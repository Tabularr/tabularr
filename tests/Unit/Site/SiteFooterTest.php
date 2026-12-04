<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;
use Site\View\LayoutView;
use Site\View\SiteUrls;
use Site\View\Templates;

/**
 * Holds the footer that the three websites share to its Project column and to its first column on
 * a phone.
 */
final class SiteFooterTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /**
     * Each link of the Project column is one word, and License still leads to the license section
     * of the download page, on every host that draws the footer.
     */
    public function testTheProjectColumnReadsOneWordALink(): void
    {
        foreach ([SiteUrls::MAIN, SiteUrls::PRESETS, SiteUrls::FEEDBACK] as $host) {
            $page = $this->render($host);
            if (preg_match('~<div><h4[^>]*>Project</h4>(.*?)</div>~s', $page, $column) !== 1) {
                self::fail("The footer on {$host} has no Project column.");
            }
            preg_match_all('~<a href="([^"]*)">([^<]*)</a>~', $column[1], $links, PREG_SET_ORDER);

            self::assertSame(['About', 'Brand', 'License', 'Feedback', 'Privacy'], array_column($links, 2), $host);
            $base = $host === SiteUrls::MAIN ? '' : SiteUrls::MAIN;
            self::assertSame($base . '/download#license', $links[2][1], $host);
            self::assertSame($base . '/feedback', $links[3][1], $host);
        }
    }

    /**
     * On a screen 500 pixels wide or narrower, the first column with the logo, the line under it,
     * and the credit spans the whole width, so the credit wraps as it does on a desktop.
     */
    public function testTheFirstColumnSpansAPhonesWidth(): void
    {
        $css = (string) file_get_contents(self::ROOT . '/site/public/assets/site.css');
        preg_match_all('~@media \(width <= 500px\) \{(.*?)\n\}~s', $css, $blocks);

        self::assertMatchesRegularExpression('~footer \.wrap > :first-child \{ grid-column: 1 / -1; \}~', implode("\n", $blocks[1]));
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
