<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Find;

use App\Config\Config;
use App\Connections\Servarr\Models\ServarrQualityProfile;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerFileReaders;
use App\MediaManager\MediaManagerNoItemReason;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\MediaManagerFiles;
use App\Tasks\User\Find\FindUpgradableFormatScore;
use App\Tasks\User\Find\ShowCustomFormatScore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\ProvidesBatchLogPresenter;
use Tests\Support\MediaManager\MediaManagerPorts;
use Tests\Support\Tasks\BuildsTaskFacts;

/** Score tasks resolve the title once and preserve every file's preparation outcome. */
final class FormatScoreBatchPreparationTest extends TestCase
{
    use BuildsTaskFacts;
    use ProvidesBatchLogPresenter;

    /** @return array<string, array{bool}> */
    public static function scoreTasks(): array
    {
        return ['inspection' => [false], 'upgrade finder' => [true]];
    }

    /** Builds either score task over the same isolated collaborators. */
    private function task(bool $upgrade, TitlePathResolver $paths, ServarrProcessor $servarr, ?ResultHandler $results = null): FindUpgradableFormatScore|ShowCustomFormatScore
    {
        $arguments = [
            self::createStub(Config::class), self::createStub(LoggerInterface::class),
            $results ?? self::createStub(ResultHandler::class), self::libraryLookups($paths),
            new MediaManagerFiles(
                MediaManagerPorts::router(self::createStub(LoggerInterface::class)),
                new MediaManagerFileReaders(MediaManagerPorts::keyed(MediaManagerPorts::servarrRecords($servarr))),
                MediaManagerPorts::pathContexts(),
            ),
            self::createStub(DisplayUtils::class), $this->silentBatchLogPresenter(),
        ];
        return $upgrade
            ? new FindUpgradableFormatScore(...[...$arguments, new TaskRunOptions()])
            : new ShowCustomFormatScore(...$arguments);
    }

    private function profile(bool $allowed): ServarrQualityProfile
    {
        return new ServarrQualityProfile('HD', $allowed, 0, [], 0, 253, 10, [], [], 1);
    }

    #[DataProvider('scoreTasks')]
    public function testEmptyBatchStopsBeforeRequestingTitleData(bool $upgrade): void
    {
        $paths = $this->createMock(TitlePathResolver::class);
        $paths->expects(self::never())->method('getTitlePath');
        $servarr = $this->createMock(ServarrProcessor::class);
        $servarr->expects(self::never())->method('getEpisodeFilesCustomFormatScores');
        $batch = new BatchContext([]);

        $this->task($upgrade, $paths, $servarr)->beforeBatch($batch);

        self::assertFalse($batch->shouldContinueBatch());
        self::assertNull($batch->getBatchDataValue('episodeFileScores'));
    }

    #[DataProvider('scoreTasks')]
    public function testPreparationUsesTheFirstFilesResolvedTitle(bool $upgrade): void
    {
        $files = [new TaskRunFile('/library/Alpha/Season 01/a.mkv'), new TaskRunFile('/library/Alpha/Season 02/b.mkv')];
        $scores = ['/library/Alpha/Season 01/a.mkv' => ['totalScore' => 12, 'breakdown' => []]];
        $paths = $this->createMock(TitlePathResolver::class);
        $paths->expects(self::once())->method('getTitlePath')->with($files[0]->getRealPath())->willReturn('/library/Alpha');
        $servarr = $this->createMock(ServarrProcessor::class);
        $servarr->expects(self::once())->method('getEpisodeFilesCustomFormatScores')->with('/library/Alpha')->willReturn($scores);
        $servarr->expects($upgrade ? self::once() : self::never())->method('getQualityProfile')->with('/library/Alpha')->willReturn($this->profile(true));
        $batch = new BatchContext($files);

        $this->task($upgrade, $paths, $servarr)->beforeBatch($batch);

        self::assertTrue($batch->shouldContinueBatch());
        self::assertSame($scores, $batch->getBatchDataValue('episodeFileScores'));
        self::assertSame($upgrade ? 253 : null, $batch->getBatchDataValue('targetScore'));
        foreach ($files as $file) {
            self::assertNull($batch->getOutcome($file));
        }
    }

    #[DataProvider('scoreTasks')]
    public function testMissingScoresStopEveryFileBeforeProfileLookup(bool $upgrade): void
    {
        $files = [new TaskRunFile('/library/Alpha/a.mkv'), new TaskRunFile('/library/Alpha/b.mkv')];
        $paths = self::createStub(TitlePathResolver::class);
        $paths->method('getTitlePath')->willReturn('/library/Alpha');
        $servarr = $this->createMock(ServarrProcessor::class);
        $servarr->expects(self::once())->method('getEpisodeFilesCustomFormatScores')->with('/library/Alpha')->willReturn(null);
        $servarr->expects(self::never())->method('getQualityProfile');
        // Both tasks ask for the files once, to tell a copy held elsewhere from a failure.
        $servarr->expects(self::once())->method('getKnownFilePathsByTitlePath')
            ->with('/library/Alpha')->willReturn(Result::dependencyFailure('Main did not answer series 47.'));
        $batch = new BatchContext($files);

        $this->task($upgrade, $paths, $servarr)->beforeBatch($batch);

        self::assertFalse($batch->shouldContinueBatch());
        self::assertNull($batch->getBatchDataValue('episodeFileScores'));
        foreach ($files as $file) {
            $outcome = $batch->getOutcome($file);
            self::assertSame(ItemResolution::Failed, $outcome?->resolution);
            self::assertSame('The custom format scores of this title could not be read', $outcome->report?->summary);
            self::assertStringContainsString('Main did not answer series 47.', $outcome->report->details[0]->text ?? '', 'the report carries the answer that failed');
        }
    }

    /** A media manager that listed the title's files but gave no scores is named in the cause. */
    #[DataProvider('scoreTasks')]
    public function testAnAnswerWithoutScoresNamesTheConnection(bool $upgrade): void
    {
        $paths = self::createStub(TitlePathResolver::class);
        $paths->method('getTitlePath')->willReturn('/library/Alpha');
        $servarr = self::createStub(ServarrProcessor::class);
        $servarr->method('getEpisodeFilesCustomFormatScores')->willReturn(null);
        $servarr->method('getKnownFilePathsByTitlePath')->willReturn(Result::successWithArray(['a.mkv']));
        $file = new TaskRunFile('/library/Alpha/a.mkv');
        $batch = new BatchContext([$file]);

        $this->task($upgrade, $paths, $servarr)->beforeBatch($batch);

        $report = $batch->getOutcome($file)?->report;
        self::assertSame('The custom format scores of this title could not be read', $report?->summary);
        self::assertSame(["The answer held no custom format scores.\nMain listed the files of this title without them."], array_map(static fn($detail): string => $detail->text, $report->details));
    }

    /**
     * On guest 1134 on 2026-12-10, Show Custom Format Score run while the connection monitor held
     * Lab Sonarr and Lab Radarr wrote an Events warning for each connection that read "The custom
     * format scores of this title could not be read | cause: Lab Radarr has been unavailable since",
     * which named no title and showed the joining text. Each title's line goes to the task log, and
     * the run's end writes one warning for each connection and reason, with how many titles it left
     * unread, and a new run counts its own titles.
     */
    #[DataProvider('scoreTasks')]
    public function testARunWarnsOnceForEachConnectionWithTheTitlesItLeftUnread(bool $upgrade): void
    {
        $paths = self::createStub(TitlePathResolver::class);
        $paths->method('getTitlePath')->willReturnCallback(static fn(string $path): string => dirname($path));
        $servarr = self::createStub(ServarrProcessor::class);
        $servarr->method('getEpisodeFilesCustomFormatScores')->willReturn(null);
        $servarr->method('getKnownFilePathsByTitlePath')->willReturnCallback(static fn(string $title): Result => match ($title) {
            '/library/Beta' => Result::successWithArray(['b.mkv']),
            '/library/Delta' => Result::dependencyFailure("The request timed out\nThe task log has the error."),
            default => Result::dependencyFailure('Main has been unavailable since 2026-12-10 19:59:42.'),
        });
        /** @var list<array{LogLevel, string}> $logged */
        $logged = [];
        $results = self::createStub(ResultHandler::class);
        $results->method('log')->willReturnCallback(static function (Result $result) use (&$logged): Result {
            $logged[] = [$result->getLogLevel(), $result->getMessage()];

            return $result;
        });
        $task = $this->task($upgrade, $paths, $servarr, $results);
        $run = static function (string ...$titles) use ($task, &$logged): array {
            $logged = [];
            self::assertTrue($task->prepareDiscovery()->isSuccess());
            foreach ($titles as $title) {
                $task->beforeBatch(new BatchContext([new TaskRunFile('/library/' . $title . '/a.mkv')]));
            }
            $titleLevels = array_unique(array_column($logged, 0), SORT_REGULAR);
            self::assertSame([LogLevel::Debug], array_values($titleLevels), "each title's line goes to the task log");
            $logged = [];
            $task->afterRun();

            return $logged;
        };

        self::assertSame([
            [LogLevel::Warning, 'The custom format scores of 3 titles could not be read, because Main has been unavailable since 2026-12-10 19:59:42.'],
            [LogLevel::Warning, 'The custom format scores of 1 title could not be read, because Main answered without any custom format scores.'],
            [LogLevel::Warning, 'The custom format scores of 1 title could not be read from Main. The request timed out.'],
        ], $run('Alpha', 'Beta', 'Gamma', 'Delta', 'Epsilon'));
        self::assertSame([
            [LogLevel::Warning, 'The custom format scores of 1 title could not be read, because Main has been unavailable since 2026-12-10 19:59:42.'],
        ], $run('Gamma'), 'a new run counts its own titles');
    }

    /** @return iterable<string, array{Result<list<string>>, ItemResolution, string}> */
    public static function titlesWithNoScores(): iterable
    {
        yield 'a title the media manager does not hold' => [
            Result::noOp('Main has no series for /library/Alpha.'),
            ItemResolution::Evaluated,
            'Main has no score for this file',
        ];
        yield 'a copy in a second root folder' => [
            Result::noOp('Main holds this series at /tv/Alpha.')->withFailureReason(MediaManagerNoItemReason::HeldAtAnotherFolder),
            ItemResolution::Skipped,
            'Main holds this title at another folder',
        ];
    }

    /** @param Result<list<string>> $known */
    #[DataProvider('titlesWithNoScores')]
    public function testTheInspectionNamesWhyATitleHasNoScores(Result $known, ItemResolution $resolution, string $summary): void
    {
        $file = new TaskRunFile('/library/Alpha/a.mkv');
        $paths = self::createStub(TitlePathResolver::class);
        $paths->method('getTitlePath')->willReturn('/library/Alpha');
        $servarr = self::createStub(ServarrProcessor::class);
        $servarr->method('getEpisodeFilesCustomFormatScores')->willReturn(null);
        $servarr->method('getKnownFilePathsByTitlePath')->willReturn($known);
        $batch = new BatchContext([$file]);

        $this->task(false, $paths, $servarr)->beforeBatch($batch);

        self::assertFalse($batch->shouldContinueBatch());
        self::assertSame($resolution, $batch->getOutcome($file)?->resolution);
        self::assertSame($summary, $batch->getOutcome($file)->report?->summary);
    }

    /** @return array<string, array{bool, ItemResolution, ?string}> */
    public static function unavailableProfiles(): array
    {
        return [
            'missing profile' => [false, ItemResolution::Failed, 'The quality profile of this title could not be read from Main'],
            'upgrades disabled' => [true, ItemResolution::Skipped, "The title's quality profile does not allow upgrades"],
        ];
    }

    #[DataProvider('unavailableProfiles')]
    public function testUnavailableUpgradeProfilesSetEveryFilesOutcome(bool $disabled, ItemResolution $resolution, ?string $summary): void
    {
        $files = [new TaskRunFile('/library/Alpha/a.mkv'), new TaskRunFile('/library/Alpha/b.mkv')];
        $paths = self::createStub(TitlePathResolver::class);
        $paths->method('getTitlePath')->willReturn('/library/Alpha');
        $servarr = self::createStub(ServarrProcessor::class);
        $servarr->method('getEpisodeFilesCustomFormatScores')->willReturn([]);
        $servarr->method('getQualityProfile')->willReturn($disabled ? $this->profile(false) : null);
        $batch = new BatchContext($files);

        $this->task(true, $paths, $servarr)->beforeBatch($batch);

        self::assertFalse($batch->shouldContinueBatch());
        self::assertNull($batch->getBatchDataValue('episodeFileScores'));
        self::assertNull($batch->getBatchDataValue('targetScore'));
        foreach ($files as $file) {
            $outcome = $batch->getOutcome($file);
            self::assertSame($resolution, $outcome?->resolution);
            self::assertSame($summary, $outcome->report?->summary);
            self::assertFalse($outcome->matched);
        }
    }
}
