<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;
use Site\Content\Credits;
use Site\Data\SiteData;
use Site\Releases\Releases;
use Site\View\ProductView;
use Site\View\Shots;
use Site\View\SiteUrls;
use Site\View\Templates;

/**
 * Holds the home page's section on sharing to what it describes: a screenshot of the preset
 * menu that exports, imports, and shares a preset, one of the preset browser with the templates that come with Tabularr,
 * and, once the preset website is up, a link to it.
 */
final class SiteHomeSharingTest extends TestCase
{
    private const string SITE = __DIR__ . '/../../../site';

    public function testTheSectionShowsWhatItDescribes(): void
    {
        $section = $this->section(null);

        self::assertStringContainsString('src="/shots/dark/share-preset-menu.jpg"', $section);
        self::assertStringContainsString('src="/shots/dark/template-browser.jpg"', $section);
    }

    public function testTheSectionLinksToThePresetWebsiteOnceItIsUp(): void
    {
        self::assertStringContainsString('<a class="btn" href="https://presets.tabularr.com/">', $this->section(new SiteUrls(SiteUrls::MAIN)));
        self::assertStringNotContainsString('presets.tabularr.com', $this->section(null));
    }

    /** The section's markup, from its heading to the end of the section. */
    private function section(?SiteUrls $presets): string
    {
        $data     = SiteData::load(self::SITE);
        $releases = Releases::load($data->contentDir());
        self::assertInstanceOf(Releases::class, $releases);
        $view = new ProductView(new Shots(self::SITE . '/public/shots'), $releases, $data->menu(), Credits::load($data->contentDir()), $presets);
        $html = (new Templates(self::SITE . '/templates'))->render('home', $view);

        self::assertSame(1, preg_match('~<h2>Built for sharing what you make</h2>(.*?)</section>~s', $html, $match), 'The home page has no section on sharing.');

        return $match[1] ?? '';
    }
}
