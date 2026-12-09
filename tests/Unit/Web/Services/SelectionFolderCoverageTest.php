<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Models\Result;
use App\Library\Files\MediaFileScopeRepository;
use App\Web\Http\Request;
use App\Web\Services\MediaTableService;
use App\Web\Services\SelectionFolderCoverage;
use PHPUnit\Framework\TestCase;

/**
 * A checked folder stands for the whole folder only while the table shows every file it holds,
 * and for the files it shows while a filter hides some.
 */
final class SelectionFolderCoverageTest extends TestCase
{
    /** @var array<int, string> the live files, by id */
    private const array LIVE = [
        1 => '/tv/Frasier/Season 09/E01.mkv',
        2 => '/tv/Frasier/Season 09/E01.en.srt',
        3 => '/tv/Frasier/Season 09/E02.en.srt',
        4 => '/tv/Frasier/Season 10/E01.en.srt',
        5 => '/tv/Frasier/Season 10/E02.en.srt',
        6 => '/movies/Eesha (2025)/Eesha.mkv',
        7 => '/movies/Eesha (2025)/Subs/Eesha.en.srt',
    ];

    /**
     * A subtitle filter case: the filter shows the subtitles of a season and hides its video, so
     * the season stands for its shown subtitles, while a season whose every file is shown stays
     * a whole folder.
     */
    public function testAFolderWhoseFilesAFilterHidesStandsForTheFilesItShows(): void
    {
        $coverage = $this->coverage(narrows: true, shown: [2, 3, 4, 5]);

        $result = $coverage->cover(new Request('POST', '/ui/media/selection/task-files'), [], ['/tv/Frasier/Season 09', '/tv/Frasier/Season 10']);

        self::assertTrue($result->isSuccess());
        self::assertSame(['/tv/Frasier/Season 10'], $result->getValue()['folders']);
        self::assertSame([2, 3], $result->getValue()['ids']);
        self::assertSame([2 => '/tv/Frasier/Season 09/E01.en.srt', 3 => '/tv/Frasier/Season 09/E02.en.srt'], $result->getValue()['paths']);
    }

    /** A hidden file in a subfolder keeps the folder above it from standing whole too. */
    public function testAHiddenFileInASubfolderMakesTheFolderAboveItPartial(): void
    {
        $coverage = $this->coverage(narrows: true, shown: [6]);

        $answer = $coverage->cover(new Request('POST', '/x'), [], ['/movies/Eesha (2025)'])->getValue();

        self::assertSame([], $answer['folders']);
        self::assertSame([6], $answer['ids']);
    }

    /** A checked file the table shows stays a file beside a folder that stands whole. */
    public function testACheckedFileStaysBesideAWholeFolder(): void
    {
        $coverage = $this->coverage(narrows: true, shown: [4, 5, 6]);

        $answer = $coverage->cover(new Request('POST', '/x'), [6], ['/tv/Frasier/Season 10'])->getValue();

        self::assertSame(['/tv/Frasier/Season 10'], $answer['folders']);
        self::assertSame([6], $answer['ids']);
    }

    /** While nothing narrows the table, every folder stands whole and nothing is read. */
    public function testEveryFolderStandsWholeWhileNothingNarrowsTheTable(): void
    {
        $table = $this->createStub(MediaTableService::class);
        $table->method('fetchTaskSelection')->willReturn(Result::successWithArray(['narrows' => false, 'ids' => []]));
        $scope = $this->createMock(MediaFileScopeRepository::class);
        $scope->expects(self::never())->method('streamLiveFilesByFolderPaths');

        $answer = (new SelectionFolderCoverage($table, $scope))->cover(new Request('POST', '/x'), [3], ['/tv/Frasier/Season 09'])->getValue();

        self::assertFalse($answer['narrows']);
        self::assertSame(['/tv/Frasier/Season 09'], $answer['folders']);
        self::assertSame([], $answer['ids']);
    }

    public function testAFailedReadFailsTheAnswer(): void
    {
        $table = $this->createStub(MediaTableService::class);
        $table->method('fetchTaskSelection')->willReturn(Result::successWithArray(['narrows' => true, 'ids' => [1]]));
        $scope = $this->createStub(MediaFileScopeRepository::class);
        $scope->method('streamLiveFilesByFolderPaths')->willReturn(false);

        self::assertTrue((new SelectionFolderCoverage($table, $scope))->cover(new Request('POST', '/x'), [], ['/tv'])->isFailure());
    }

    /** @param list<int> $shown */
    private function coverage(bool $narrows, array $shown): SelectionFolderCoverage
    {
        $table = $this->createStub(MediaTableService::class);
        $table->method('fetchTaskSelection')->willReturn(Result::successWithArray(['narrows' => $narrows, 'ids' => $shown]));
        $scope = $this->createStub(MediaFileScopeRepository::class);
        $scope->method('streamLiveFilesByFolderPaths')->willReturnCallback(
            static function (array $folders, callable $onFile): bool {
                foreach (self::LIVE as $id => $path) {
                    foreach ($folders as $folder) {
                        if (str_starts_with($path, \App\Core\Utils\Cast::toString($folder) . '/')) {
                            $onFile($id, $path);
                            break;
                        }
                    }
                }
                return true;
            },
        );

        return new SelectionFolderCoverage($table, $scope);
    }
}
