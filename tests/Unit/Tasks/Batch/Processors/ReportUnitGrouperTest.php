<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Batch\Models\ReportUnitGroup;
use App\Tasks\Batch\Processors\ReportUnitGrouper;
use App\Tasks\Execution\History\JobReportUnitRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReportUnitGrouper::class)]
#[CoversClass(ReportUnitGroup::class)]
final class ReportUnitGrouperTest extends TestCase
{
    private const string SERIES = '/media/Series/Show';
    private const string MOVIE = '/media/Movies/Film (2020)';

    public function testATitleUnitHoldsEveryFileOfItsTitleInRunOrder(): void
    {
        $groups = $this->grouper()->group([
            self::SERIES . '/Season 01/e1.mkv',
            self::MOVIE . '/Film.mkv',
            self::SERIES . '/Season 02/e1.mkv',
        ], ReportUnit::Title);

        self::assertSame([self::SERIES, self::MOVIE], array_map(static fn(ReportUnitGroup $g): string => $g->key, $groups));
        self::assertSame('Show', $groups[0]->label);
        self::assertSame([self::SERIES . '/Season 01/e1.mkv', self::SERIES . '/Season 02/e1.mkv'], $groups[0]->paths);
    }

    public function testASeasonUnitSplitsASeriesAndKeepsAMovieWhole(): void
    {
        $groups = $this->grouper([self::SERIES . '/loose.mkv' => 0, self::SERIES . '/other.mkv' => 3])->group([
            self::SERIES . '/Season 01/e1.mkv',
            self::SERIES . '/Season 02/e1.mkv',
            self::SERIES . '/Season 01/e2.mkv',
            self::SERIES . '/loose.mkv',
            self::SERIES . '/other.mkv',
            self::SERIES . '/unknown.mkv',
            self::MOVIE . '/Film.mkv',
        ], ReportUnit::Season);

        self::assertSame([
            'Show: Season 01',
            'Show: Season 02',
            'Show: Specials',
            'Show: Season 3',
            'Show: ' . ReportUnitGrouper::UNKNOWN_SEASON,
            'Film (2020)',
        ], array_map(static fn(ReportUnitGroup $g): string => $g->label, $groups));
        self::assertCount(2, $groups[0]->paths);
        self::assertSame(self::SERIES . '|Season 01', $groups[0]->key);
        self::assertNull($groups[5]->seasonKey);
    }

    /**
     * A file the library database places in a season that a season folder of its title already
     * holds joins that folder's row, whatever the folder's spelling, so a season is one row.
     */
    public function testAFileOutsideASeasonFolderJoinsTheFolderOfItsSeason(): void
    {
        $groups = $this->grouper([self::SERIES . '/loose.mkv' => 1, self::SERIES . '/special.mkv' => 0])->group([
            self::SERIES . '/loose.mkv',
            self::SERIES . '/Season 01/e1.mkv',
            self::SERIES . '/special.mkv',
            self::SERIES . '/Season 00/s1.mkv',
        ], ReportUnit::Season);

        self::assertSame(['Show: Season 01', 'Show: Season 00'], array_map(static fn(ReportUnitGroup $g): string => $g->label, $groups));
        self::assertSame([self::SERIES . '/loose.mkv', self::SERIES . '/Season 01/e1.mkv'], $groups[0]->paths);
        self::assertSame('Season 01', $groups[0]->seasonKey);
        self::assertSame([self::SERIES . '/special.mkv', self::SERIES . '/Season 00/s1.mkv'], $groups[1]->paths);
    }

    public function testAFileInNoTitleFolderIsAUnitOfItsOwn(): void
    {
        $groups = $this->grouper()->group(['/media/Series/a.mkv', '/media/Series/b.mkv'], ReportUnit::Title);

        self::assertSame(['a.mkv', 'b.mkv'], array_map(static fn(ReportUnitGroup $g): string => $g->label, $groups));
    }

    /**
     * A title with folders of the same name in two libraries gives two units of one name, which a
     * person cannot tell apart, so each names its library after the title, and a unit whose name
     * no other unit shares keeps its name.
     */
    public function testUnitsOfOneNameInTwoLibrariesNameTheirLibrary(): void
    {
        $anime = '/media/Series/ANIME/Mage {tvdb-473642}';
        $dual = '/media/Series/ANIME-DUAL/Mage {tvdb-473642}';
        $other = '/media/Series/ANIME/Other';
        $grouper = $this->grouper(titles: [$anime, $dual, $other]);

        $seasons = $grouper->group([$anime . '/Season 01/e1.mkv', $dual . '/Season 01/e1.mkv', $other . '/Season 01/e1.mkv', $anime . '/Season 02/e1.mkv'], ReportUnit::Season);
        self::assertSame([
            'Mage {tvdb-473642} in Anime Shows: Season 01',
            'Mage {tvdb-473642} in Anime Shows Dual: Season 01',
            'Other: Season 01',
            'Mage {tvdb-473642}: Season 02',
        ], array_map(static fn(ReportUnitGroup $g): string => $g->label, $seasons));

        $titles = $grouper->group([$anime . '/Season 01/e1.mkv', $dual . '/Season 01/e1.mkv'], ReportUnit::Title);
        self::assertSame(['Mage {tvdb-473642} in Anime Shows', 'Mage {tvdb-473642} in Anime Shows Dual'], array_map(static fn(ReportUnitGroup $g): string => $g->label, $titles));

        $loose = $grouper->group(['/media/Series/ANIME/Loose.mkv', '/media/Series/ANIME-DUAL/Loose.mkv'], ReportUnit::Title);
        self::assertSame(['Loose.mkv in Anime Shows', 'Loose.mkv in Anime Shows Dual'], array_map(static fn(ReportUnitGroup $g): string => $g->label, $loose));
    }

    /**
     * Two folders of one library share the library's name, so units of one name there name the
     * library's folder too, and units the library's folder cannot tell apart name the folder that
     * holds them, as do units outside every library.
     */
    public function testUnitsOfOneNameInOneLibraryNameTheirFolder(): void
    {
        $hq = '/media/Series/KIDS-HQ/Show';
        $lq = '/media/Series/KIDS-LQ/Show';
        $deepA = '/media/Series/KIDS-HQ/A/Deep';
        $deepB = '/media/Series/KIDS-HQ/B/Deep';
        $outA = '/elsewhere/one/Show';
        $outB = '/elsewhere/two/Show';
        $grouper = $this->grouper(titles: [$hq, $lq, $deepA, $deepB, $outA, $outB]);

        $groups = $grouper->group([$hq . '/a.mkv', $lq . '/a.mkv', $deepA . '/a.mkv', $deepB . '/a.mkv'], ReportUnit::Title);
        self::assertSame([
            'Show in the KIDS-HQ folder of Kids Shows',
            'Show in the KIDS-LQ folder of Kids Shows',
            'Deep in /media/Series/KIDS-HQ/A',
            'Deep in /media/Series/KIDS-HQ/B',
        ], array_map(static fn(ReportUnitGroup $g): string => $g->label, $groups));

        $outside = $grouper->group([$outA . '/a.mkv', $outB . '/a.mkv'], ReportUnit::Title);
        self::assertSame(['Show in /elsewhere/one', 'Show in /elsewhere/two'], array_map(static fn(ReportUnitGroup $g): string => $g->label, $outside));
    }

    public function testAFileTaskHasNoUnits(): void
    {
        self::assertSame([], $this->grouper()->group([self::MOVIE . '/Film.mkv'], ReportUnit::File));
    }

    /**
     * @param array<string, int> $dbSeasons
     * @param list<string>       $titles
     */
    private function grouper(array $dbSeasons = [], array $titles = [self::SERIES, self::MOVIE]): ReportUnitGrouper
    {
        $titleFolders = $titles;
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturnCallback(static function (string $path) use ($titleFolders): string {
            foreach ($titleFolders as $title) {
                if (str_starts_with($path, $title . '/')) {
                    return $title;
                }
            }

            return '';
        });
        $titles->method('extractSeasonFolder')->willReturnCallback(
            static fn(string $path): ?string => preg_match('#/(Season \d+|Specials)/#', $path, $m) === 1 ? $m[1] : null,
        );
        $kinds = self::createStub(MediaTypeClassifier::class);
        $kinds->method('getMediaKind')->willReturnCallback(
            static fn(string $path): MediaKind => str_starts_with($path, '/media/Series/') ? MediaKind::Series : MediaKind::Movie,
        );
        $units = self::createStub(JobReportUnitRepository::class);
        $units->method('seasonNumbersOf')->willReturn(Result::successWithArray($dbSeasons, 'Seasons read.'));

        $libraries = [
            new Library('anime', 'Anime Shows', '', [new LibraryPath('/media/Series/ANIME', 'series', 1, null, false)]),
            new Library('dual', 'Anime Shows Dual', '', [new LibraryPath('/media/Series/ANIME-DUAL', 'series', 1, null, false)]),
            new Library('kids', 'Kids Shows', '', [new LibraryPath('/media/Series/KIDS-HQ', 'series', 2, null, false), new LibraryPath('/media/Series/KIDS-LQ', 'series', 1, null, false)]),
        ];
        $registry = self::createStub(LibraryRegistry::class);
        $registry->method('findLibraryForPath')->willReturnCallback(static function (string $path) use ($libraries): ?array {
            foreach ($libraries as $library) {
                foreach ($library->paths as $root) {
                    if (str_starts_with($path, $root->path . '/')) {
                        return [$library, $root];
                    }
                }
            }

            return null;
        });

        return new ReportUnitGrouper($titles, $kinds, $units, $registry, self::createStub(LoggerInterface::class));
    }
}
