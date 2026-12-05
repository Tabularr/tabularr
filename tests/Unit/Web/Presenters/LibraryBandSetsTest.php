<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Library\Statistics\LibraryStatisticsCalculator;
use App\Web\Presenters\LibraryBandSets;
use PHPUnit\Framework\TestCase;

/** Verifies the drawer's bar lists: the cap, the All and Manage links, the columns and the escaping. */
final class LibraryBandSetsTest extends TestCase
{
    public function testADimensionIsCappedAndLinkedToItsFilter(): void
    {
        $sets = new LibraryBandSets(null);
        $rows = array_map(static fn(int $index): array => ['format' => 'Codec ' . $index, 'count' => 100 - $index], range(1, 14));

        $set = $sets->dimension('Codecs', $rows, 'video.codecs', 1000, 'format');

        self::assertNotNull($set);
        self::assertCount(LibraryStatisticsCalculator::TOP_N, $set['rows']);
        self::assertSame('Codec 1', $set['rows'][0]['label']);
        self::assertSame([['source' => 'video', 'field' => 'format', 'operator' => 'eq', 'values' => ['Codec 1']]], $set['rows'][0]['rules'] ?? null);
        self::assertStringContainsString('dimension=video.codecs', $sets->setHtml($set));
    }

    public function testAnEmptyOrMissingDimensionIsNoSet(): void
    {
        $sets = new LibraryBandSets(3);

        self::assertNull($sets->dimension('Codecs', [], 'video.codecs', 10));
        self::assertNull($sets->dimension('Codecs', null, 'video.codecs', 10));
        self::assertNull($sets->dimension('Codecs', 'not rows', 'video.codecs', 10));
    }

    public function testTheBarsShowEachRowsShareOfTheWholeAndAWidthAgainstTheLargest(): void
    {
        $sets = new LibraryBandSets(null);
        $set = $sets->built('Status', [['label' => 'Ended', 'count' => 30], ['label' => 'Continuing', 'count' => 15]], 60);
        self::assertNotNull($set);

        $html = $sets->setHtml($set);

        self::assertStringContainsString('<span class="library-stats-bars__pct">50%</span>', $html);
        self::assertStringContainsString('<span class="library-stats-bars__pct">25%</span>', $html);
        self::assertStringContainsString('style="width: 100%"', $html);
        self::assertStringContainsString('style="width: 50%"', $html);
        // A row with no rules is plain text, never a link to nothing.
        self::assertStringContainsString('<span class="library-stats-bars__label">Ended</span>', $html);
        self::assertStringNotContainsString('library-stats-set__all', $html);
    }

    public function testEveryLabelAndTitleIsEscaped(): void
    {
        $sets = new LibraryBandSets(null);
        $set = $sets->built('<b>Studio</b>', [[
            'label' => '<script>x</script>',
            'count' => 1,
            'rules' => [['source' => 'title', 'field' => 'studio', 'operator' => 'eq', 'values' => ['"quoted"']]],
        ]], 1);
        self::assertNotNull($set);

        $html = $sets->setHtml($set);

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<b>Studio</b>', $html);
        self::assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $html);
    }

    /** An Overview list names its section, and its All opens that section rather than the modal. */
    public function testAShortListOffersItsSectionRatherThanTheModal(): void
    {
        $sets = new LibraryBandSets(null);
        $rows = array_map(static fn(int $index): array => ['label' => 'Res ' . $index, 'count' => 10 - $index], range(1, 6));

        $set = $sets->dimension('Resolution', $rows, 'video.resolutions', 40, limit: 4, section: 'video');

        self::assertNotNull($set);
        self::assertCount(4, $set['rows']);
        $html = $sets->setHtml($set);
        self::assertStringContainsString('data-action="library-band.section" data-section="video">All 6</button>', $html);
        self::assertStringNotContainsString('breakdown', $html);

        $whole = $sets->dimension('Resolution', array_slice($rows, 0, 3), 'video.resolutions', 40, limit: 4, section: 'video');
        self::assertNotNull($whole);
        self::assertArrayNotHasKey('section', $whole);
    }

    /** Either All names how many values it leads to, and a count at the stored cap is a floor. */
    public function testAllCarriesTheCountOfValuesTheDimensionHolds(): void
    {
        $sets = new LibraryBandSets(2);
        $rows = static fn(int $count): array => array_map(
            static fn(int $index): array => ['label' => 'Language ' . $index, 'count' => 5000 - $index],
            range(1, $count),
        );

        $modal = $sets->dimension('Languages', $rows(37), 'audio.languages', 9000);
        $section = $sets->dimension('Audio Languages', $rows(37), 'audio.languages', 9000, limit: 4, section: 'audio');
        $capped = $sets->dimension('Studio / Network', $rows(LibraryStatisticsCalculator::STORE_N), 'title.studios', 9000);
        self::assertNotNull($modal);
        self::assertNotNull($section);
        self::assertNotNull($capped);

        self::assertStringContainsString('</i>All 37</a>', $sets->setHtml($modal));
        self::assertStringContainsString('data-section="audio">All 37</button>', $sets->setHtml($section));
        self::assertStringContainsString('</i>All 100+</a>', $sets->setHtml($capped));
    }

    /** A set edited elsewhere offers Manage where a list offers All. */
    public function testASetWithAManageUrlOffersManage(): void
    {
        $sets = new LibraryBandSets(null);
        $set = $sets->built('Libraries', [['label' => 'Movies', 'count' => 5, 'library_id' => 4], ['label' => 'Series', 'count' => 3, 'library_id' => 5]], 8);
        self::assertNotNull($set);
        $set['manage'] = '/settings/libraries';

        $html = $sets->setHtml($set);

        self::assertStringContainsString('<a class="library-stats-set__all" href="/settings/libraries">Manage</a></h4>', $html);
        self::assertStringNotContainsString('All', $html);
    }

    /** A row of another library links to that library's band, under its own tip. */
    public function testALibraryRowLinksToItsLibrary(): void
    {
        $sets = new LibraryBandSets(null);
        $set = $sets->built('Libraries', [['label' => 'Movies', 'count' => 5, 'library_id' => 4, 'tip' => 'Show the Movies library']], 5);

        self::assertNotNull($set);
        self::assertMatchesRegularExpression('/href="[^"]*library_ids=4" data-tooltip="Show the Movies library">Movies<\/a>/', $sets->setHtml($set));
    }

    public function testColumnsDealTheSetsInOrderIntoTheShortestColumn(): void
    {
        $sets = new LibraryBandSets(null);
        $set = static fn(string $title, int $rows): ?array => $sets->built(
            $title,
            array_map(static fn(int $index): array => ['label' => (string) $index, 'count' => 1], range(1, $rows)),
            $rows,
        );

        $columns = LibraryBandSets::columns([$set('A', 2), null, $set('B', 9), $set('C', 5), $set('D', 4)], 3);

        self::assertSame([['A', 'D'], ['B'], ['C']], array_map(
            static fn(array $column): array => array_column($column, 'title'),
            $columns,
        ));
        self::assertSame([], LibraryBandSets::columns([null], 3));
    }
}
