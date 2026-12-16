<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Jobs\RunsDueNow;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Staging\StagedOutputRepository;
use App\Web\Config\AppDestination;
use App\Web\Config\Feature;
use App\Web\Services\FeatureSwitches;
use App\Web\Services\MatchesOverview;
use App\Web\Services\NewSubtitlesPage;
use App\Web\Services\TopbarCounts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Each count reads its own repository, and a failed read hides the count rather than the page. An
 * alert page whose feature is off is left out with its count, except Metadata Matches, which stays
 * while matching is off whenever something waits. Metadata Matches counts what waits in the area
 * the overview suggests, names that area in its tooltip, and always links to the overview.
 */
final class TopbarCountsTest extends TestCase
{
    /** @var array<string, bool> Each feature switch's value, on unless a test turns it off. */
    private array $switches = [];

    /** When the first run that waits for its start time starts, which the task count reads. */
    private ?int $nextStartAt = null;

    /**
     * @param Result<int> $staged
     * @param Result<int> $active
     * @param array{count: int, name: string} $matches What {@see MatchesOverview::waiting()} answers.
     */
    private function counts(Result $staged, Result $active, array $matches = ['count' => 0, 'name' => 'Metadata Matches, nothing waits'], int $subtitles = 0): TopbarCounts
    {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturnCallback(fn(string $key): bool => $this->switches[$key] ?? true);
        $overview = self::createStub(MatchesOverview::class);
        $overview->method('waiting')->willReturn($matches);
        $newSubtitles = self::createStub(NewSubtitlesPage::class);
        $newSubtitles->method('topbarCount')->willReturn($subtitles);
        $stagedOutputs = self::createStub(StagedOutputRepository::class);
        $stagedOutputs->method('countWaiting')->willReturn($staged);
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('countActiveJobs')->willReturn(Result::successWithInt(99));
        $jobs->method('countRunsDueNow')->willReturn($active->isSuccess() ? Result::successWithObject(new RunsDueNow($active->getValue(), $this->nextStartAt)) : $active);

        return new TopbarCounts($stagedOutputs, $jobs, $overview, $newSubtitles, new FeatureSwitches($config), new ResultHandler(self::createStub(LoggerInterface::class)));
    }

    public function testEachCountReadsItsOwnRepository(): void
    {
        $counts = $this->counts(Result::successWithInt(12), Result::successWithInt(3));

        self::assertSame([12, 3], [$counts->stagedFiles(), $counts->activeTasks()->count]);
    }

    /**
     * The owner's rule of 2026-12-16: the count leaves out a run that waits for its start time,
     * because it is not supposed to run yet, and says when the first such run starts. Every
     * unfinished run, which countActiveJobs() still counts, is not what the bar shows.
     */
    public function testTheTaskCountLeavesOutARunThatWaitsForItsStartTime(): void
    {
        $this->nextStartAt = 1_800_000_600;

        $active = $this->counts(Result::successWithInt(0), Result::successWithInt(3))->activeTasks();

        self::assertSame(3, $active->count);
        self::assertSame(600_000, $active->msUntilNextStart(1_800_000_000));
    }

    public function testAFailedReadCountsAsZero(): void
    {
        $counts = $this->counts(Result::databaseFailure('No count.'), Result::databaseFailure('No count.'));

        self::assertSame([0, 0], [$counts->stagedFiles(), $counts->activeTasks()->count]);
    }

    /**
     * A feature that is off has no link in the bar, no count, and no row in the Pages menu, and
     * Metadata Matches with nothing waiting while matching is off is no exception.
     */
    public function testAnAlertPageWhoseFeatureIsOffIsLeftOutWithItsCount(): void
    {
        $this->switches[Feature::NewSubtitles->switches()[0]->key] = false;
        $subtitlesOff = $this->counts(Result::successWithInt(1), Result::successWithInt(0), ['count' => 4, 'name' => 'Metadata Matches, 4 titles wait under Title Matching'], subtitles: 5)->alerts();
        $this->switches = [Feature::TitleMatching->switches()[0]->key => false];
        $matchingOff = $this->counts(Result::successWithInt(1), Result::successWithInt(0), subtitles: 5)->alerts();

        self::assertSame([AppDestination::Staged, AppDestination::ReviewMatches], $subtitlesOff->pages);
        self::assertSame(['staged' => 1, 'review-matches' => 4], $subtitlesOff->counts);
        self::assertSame(0, $subtitlesOff->count(AppDestination::NewSubtitles));
        self::assertSame([AppDestination::Staged, AppDestination::NewSubtitles], $matchingOff->pages, 'Nothing waits, so Metadata Matches leaves the bar and the menu.');
        self::assertSame(['staged' => 1, 'new-subtitles' => 5], $matchingOff->counts);
    }

    /** @return iterable<string, array{bool, array{count: int, name: string}}> */
    public static function waiting(): iterable
    {
        yield 'titles wait while matching is on' => [true, ['count' => 28, 'name' => 'Metadata Matches, 28 titles wait under Title Matching']];
        yield 'series wait while matching is off' => [false, ['count' => 451, 'name' => 'Metadata Matches, 451 series wait under Episode Matching']];
        yield 'files wait while matching is off' => [false, ['count' => 8231, 'name' => 'Metadata Matches, 8,231 files wait under Media Server Matching']];
        yield 'nothing waits while matching is on' => [true, ['count' => 0, 'name' => 'Metadata Matches, nothing waits']];
    }

    /**
     * Metadata Matches counts what waits in the Suggested area and names it in the tooltip, stays
     * while matching is off whenever something waits, and its link opens the overview whatever
     * waits, because the overview's Suggested box says where to start.
     *
     * @param array{count: int, name: string} $waiting
     */
    #[DataProvider('waiting')]
    public function testReviewMatchesCountsTheSuggestedAreaAndLinksToTheOverview(bool $matching, array $waiting): void
    {
        $this->switches[Feature::TitleMatching->switches()[0]->key] = $matching;

        $alerts = $this->counts(Result::successWithInt(0), Result::successWithInt(0), $waiting)->alerts();

        self::assertSame(AppDestination::alertPages(), $alerts->pages);
        self::assertSame($waiting['count'], $alerts->count(AppDestination::ReviewMatches));
        self::assertSame($waiting['name'], $alerts->name(AppDestination::ReviewMatches));
        self::assertSame('/metadata-matches', $alerts->link(AppDestination::ReviewMatches));
        self::assertSame('/staged', $alerts->link(AppDestination::Staged));
    }

    /** A page that gives no name of its own keeps the name its count gives. */
    public function testEveryOtherAlertPageKeepsItsOwnName(): void
    {
        $alerts = $this->counts(Result::successWithInt(1), Result::successWithInt(0), ['count' => 4, 'name' => 'Metadata Matches, 4 titles wait under Title Matching'], subtitles: 5)->alerts();

        self::assertSame(AppDestination::alertPages(), $alerts->pages);
        self::assertSame([1, 4, 5], array_values($alerts->counts));
        self::assertSame((string) AppDestination::Staged->waitingName(1), $alerts->name(AppDestination::Staged));
    }
}
