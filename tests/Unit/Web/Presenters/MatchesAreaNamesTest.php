<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\MatchesArea;
use App\Web\Presenters\MatchesFigures;
use App\Web\Presenters\MatchesMenu;
use App\Web\Presenters\MatchesOverviewModel;
use PHPUnit\Framework\TestCase;

/**
 * The names of the areas of Metadata Matches and of their views: Title Matching, Episode Matching,
 * Media Server Matching with its views Wrong Episodes and Order Pending, and Compare
 * Providers. An area holds work, not results, so its
 * name says the work. A sentence that names an area as a place links to it, and no text of
 * Tabularr, the manual, or the website keeps a retired name, because a reader looks for the name
 * the menu shows.
 */
final class MatchesAreaNamesTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    /** The names the areas and views had before, which no text may use for them again. */
    private const array RETIRED = ['Episodes on Servers', 'Shown Wrong', 'Waiting for Episodes', 'Waiting for Titles', 'under Titles', 'under Episodes', 'the Titles area', 'the Episodes area', '*Titles* area', '*Episodes* area'];

    public function testEachAreaHasItsName(): void
    {
        self::assertSame(
            ['Title Matching', 'Episode Matching', 'Media Server Matching', 'Compare Providers'],
            array_map(static fn(MatchesArea $area): string => $area->label(), MatchesArea::cases()),
        );
    }

    public function testTheViewsOfMediaServerEpisodesHaveTheirNames(): void
    {
        $menu = MatchesMenu::of(new MatchesFigures(), MatchesOverviewModel::of(new MatchesFigures()), null);
        $servers = array_values(array_filter($menu->areas, static fn(array $area): bool => $area['area'] === MatchesArea::Servers))[0] ?? ['views' => []];

        self::assertSame(['Wrong Episodes', 'Order Pending'], array_column($servers['views'], 'label'));
    }

    /** A sentence that names an area after "under" or "in" links the name to the area, and leaves the rest as escaped text. */
    public function testAnAreaNamedAsAPlaceIsALinkToIt(): void
    {
        self::assertSame(
            '2 files show the wrong episode in series that wait under <a class="reference-link" href="/metadata-matches/episodes">Episode Matching</a> &amp; more.',
            MatchesArea::sentenceHtml('2 files show the wrong episode in series that wait under Episode Matching & more.'),
        );
        self::assertSame(
            'Start in <a class="reference-link" href="/metadata-matches/compare">Compare Providers</a>.',
            MatchesArea::sentenceHtml('Start in Compare Providers.'),
        );
        self::assertSame('The Title Matching section of Settings.', MatchesArea::sentenceHtml('The Title Matching section of Settings.'), 'Only a name after "under" or "in" names the area as a place.');
        self::assertSame('Turn it on in Title Matching section of Settings.', MatchesArea::sentenceHtml('Turn it on in Title Matching section of Settings.'), 'A name followed by "section" is the section of Settings.');
    }

    public function testNoTextKeepsARetiredName(): void
    {
        $found = [];
        foreach (['src', 'web/assets/js', 'site/content', 'site/templates', 'docs'] as $folder) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/' . $folder, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file instanceof \SplFileInfo || !in_array($file->getExtension(), ['php', 'js', 'md'], true) || str_contains($file->getPathname(), 'changelog')) {
                    continue;
                }
                $text = (string) file_get_contents($file->getPathname());
                foreach (self::RETIRED as $name) {
                    if (str_contains($text, $name)) {
                        $found[] = substr($file->getPathname(), strlen(self::ROOT) + 1) . ': ' . $name;
                    }
                }
            }
        }

        self::assertSame([], $found);
    }

    /** Episode Matching compares the orders of both providers, so the sentence under its heading names both. */
    public function testEpisodeMatchingsPurposeNamesTheOrdersOfBothProviders(): void
    {
        self::assertStringContainsString('checks which episode order of TMDB or TVDB has the files of each series at the same episode number.', MatchesArea::Episodes->purposeHtml());
    }
}
