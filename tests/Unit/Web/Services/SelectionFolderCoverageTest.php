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

    /**
     * A dialog asks the table once about more than the selection, the folders its files are in
     * included, and hands the answer over, so the coverage asks nothing and keeps only the files
     * that are checked or under a checked folder.
     */
    public function testAnAnswerAboutMoreThanTheSelectionKeepsOnlyTheSelectionsFiles(): void
    {
        $table = $this->createMock(MediaTableService::class);
        $table->expects(self::never())->method('fetchTaskSelection');
        $coverage = new SelectionFolderCoverage($table, $this->scope());
        $answer = ['narrows' => true, 'ids' => [2, 3, 6, 7]];

        $files = $coverage->cover(new Request('POST', '/x'), [1, 2], [], $answer)->getValue();
        $folders = $coverage->cover(new Request('POST', '/x'), [6], ['/tv/Frasier/Season 09'], $answer)->getValue();

        self::assertSame([2], $files['ids']);
        self::assertSame([2, 3, 6], $folders['ids'], 'Season 09 holds a hidden video, so it stands for its shown subtitles.');
        self::assertSame([], $folders['folders']);
        self::assertSame([6, 7], $coverage->shownUnder($answer['ids'], ['/movies/Eesha (2025)'])->getValue());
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

        return new SelectionFolderCoverage($table, $this->scope());
    }

    /** The live files of {@see self::LIVE}, streamed by folder. */
    private function scope(): MediaFileScopeRepository
    {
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

        return $scope;
    }
}
