<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Model\MediaKind;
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

    public function testAFileTaskHasNoUnits(): void
    {
        self::assertSame([], $this->grouper()->group([self::MOVIE . '/Film.mkv'], ReportUnit::File));
    }

    /** @param array<string, int> $dbSeasons */
    private function grouper(array $dbSeasons = []): ReportUnitGrouper
    {
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturnCallback(static function (string $path): string {
            foreach ([self::SERIES, self::MOVIE] as $title) {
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

        return new ReportUnitGrouper($titles, $kinds, $units, self::createStub(LoggerInterface::class));
    }
}
