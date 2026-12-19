<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use App\Core\Utils\NameMark;
use App\Web\About\ProjectCredits;
use PHPUnit\Framework\TestCase;
use Site\Content\Credits;
use Site\Data\SiteData;
use Site\Http\Request;
use Site\SiteApp;

require_once __DIR__ . '/../../../tools/export-site-credits.php';

/**
 * Holds `site/content/credits.json` to the app's credits, and the home page's "Built with"
 * strip and the About page's lists to the file.
 */
final class SiteCreditsTest extends TestCase
{
    private const string SITE = __DIR__ . '/../../../site';

    public function testTheCreditsFileMatchesTheApp(): void
    {
        self::assertSame(
            site_credits_json(),
            (string) file_get_contents(self::SITE . '/content/' . Credits::FILE),
            "site/content/credits.json is stale. Run:\n    php tools/export-site-credits.php\n",
        );
    }

    /**
     * README.md's Thank you section holds the same two lists as the About page, between the
     * exporter's two marker comments, so the README cannot fall behind the app's credits.
     */
    public function testTheReadmeCreditsMatchTheApp(): void
    {
        $readme = (string) file_get_contents(dirname(self::SITE) . '/README.md');

        self::assertSame(1, substr_count($readme, SITE_CREDITS_README_START), 'README.md has no start marker of the credits, or more than one.');
        self::assertSame(1, substr_count($readme, SITE_CREDITS_README_END), 'README.md has no end marker of the credits, or more than one.');
        self::assertSame(
            site_credits_readme_with_lists($readme),
            $readme,
            "The credits in README.md are stale. Run:\n    php tools/export-site-credits.php\n",
        );
    }

    /**
     * Each list in README.md opens with the sentence the About page puts before it, so the
     * README thanks the projects in the website's words. The About page keeps a navigation path's
     * arrow on its line with no-break spaces, which the README writes as plain spaces.
     */
    public function testTheReadmeListsOpenWithTheAboutPageSentences(): void
    {
        $about = str_replace("\u{00A0}", ' ', html_entity_decode($this->page('/about'), ENT_QUOTES | ENT_HTML5));

        self::assertStringContainsString('<p>' . SITE_CREDITS_THANKS_LEAD . '</p>', $about);
        self::assertStringContainsString('<p>' . SITE_CREDITS_INSPIRED_LEAD . '</p>', $about);
        self::assertStringContainsString(SITE_CREDITS_THANKS_LEAD . "\n", site_credits_readme_lists());
        self::assertStringContainsString(SITE_CREDITS_INSPIRED_LEAD . "\n", site_credits_readme_lists());
    }

    public function testTheHomePageNamesEachBuiltWithProjectAndLinksTheFullList(): void
    {
        $html = $this->page('/');
        $credits = Credits::load(self::SITE . '/content');

        self::assertGreaterThanOrEqual(8, count($credits->homepage()));
        foreach ($credits->homepage() as $credit) {
            self::assertStringContainsString('<li><a href="' . $credit['url'] . '" rel="noopener">' . htmlspecialchars($credit['name']) . '</a></li>', $html);
        }
        self::assertStringContainsString('href="/about#thanks"', $html);
        self::assertStringNotContainsString('<img', (string) preg_replace('/.*<section class="group built-with"(.*?)<\/section>.*/s', '$1', $html), 'The strip names projects and shows no logo.');
    }

    public function testTheAboutPageListsEveryCreditWithItsLicense(): void
    {
        $html = html_entity_decode($this->page('/about'), ENT_QUOTES | ENT_HTML5);

        self::assertStringContainsString('id="thanks"', $html);
        self::assertStringContainsString('id="inspired"', $html);
        foreach ([...ProjectCredits::thanks(), ...ProjectCredits::inspiredBy()] as $credit) {
            self::assertStringContainsString('>' . $credit->name . '</a>', $html);
            self::assertStringContainsString(NameMark::plain($credit->role), $html);
            self::assertStringContainsString('<span class="credit-license">' . $credit->license . '</span>', $html);
        }
    }

    /**
     * subcleaner, among the projects that inspired Tabularr, is credited as where Clean Subtitle Files
     * began and nothing more, in Tabularr, on
     * the website, and in the notices file every package ships, so no copy says how far the port
     * has grown past it.
     */
    public function testSubcleanerIsCreditedAsWhereCleanSubtitleFilesBegan(): void
    {
        $subcleaner = array_values(array_filter(ProjectCredits::inspiredBy(), static fn($credit): bool => $credit->name === 'subcleaner'));
        self::assertCount(1, $subcleaner);
        self::assertSame(NameMark::fromStars('Removes ads from subtitle files, written in Python by KBlixt. *Clean Subtitle Files* began as a PHP port of its scoring and its English regex profile.'), $subcleaner[0]->role);

        $root = dirname(self::SITE);
        foreach (['site/content/credits.json', 'deploy/notices/components.json', 'THIRD-PARTY-NOTICES.txt'] as $file) {
            $text = (string) preg_replace('/\s+/', ' ', (string) file_get_contents($root . '/' . $file));
            self::assertStringNotContainsString('grown well beyond', $text, $file . ' still says the port grew beyond subcleaner.');
        }
    }

    /**
     * Tdarr inspired Tabularr, so Settings → About in Tabularr and the website's About page both say
     * so in one sentence, with a link to Tdarr's own website and no logo of Tdarr's.
     */
    public function testTdarrIsCreditedAsTheProjectThatInspiredTabularr(): void
    {
        $tdarr = array_values(array_filter(ProjectCredits::inspiredBy(), static fn($credit): bool => $credit->name === 'Tdarr'));
        self::assertCount(1, $tdarr, 'Tdarr is not among the projects Tabularr was inspired by.');
        self::assertSame('https://tdarr.io', $tdarr[0]->url);
        self::assertStringEndsWith('Tabularr was inspired by Tdarr.', $tdarr[0]->role);

        $about = html_entity_decode($this->page('/about'), ENT_QUOTES | ENT_HTML5);
        self::assertSame(1, preg_match('~<h2 id="inspired">(.*?)<h2~s', $about, $inspired), 'The About page has no Inspired by section.');
        $section = $inspired[1] ?? '';
        self::assertStringContainsString('<a href="https://tdarr.io" rel="noopener">Tdarr</a>', $section);
        self::assertStringContainsString('Tabularr was inspired by Tdarr.', $section);
        self::assertStringNotContainsStringIgnoringCase('<img', $section, 'The credit shows no logo.');
        self::assertStringNotContainsString('data-logo="tdarr"', $about);
    }

    private function page(string $path): string
    {
        $response = (new SiteApp(self::SITE, SiteData::load(self::SITE)))->handle(new Request('GET', $path));
        self::assertSame(200, $response->status);

        return $response->body;
    }
}
