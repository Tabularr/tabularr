<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Tasks\Jobs\TaskHistorySearch;
use App\Tasks\Jobs\TaskJob;
use App\Web\Presenters\ScanSources;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/** A waiting scan names who asked for it, the launch that queued it counted with those that joined it. */
final class ScanSourcesTest extends TestCase
{
    use AssertsResults;

    public function testAScanOneLaunchQueuedHasNoLine(): void
    {
        self::assertSame('', ScanSources::line($this->job('sonarr'), []));
    }

    public function testTheSourcesReadTheMostFirstWithTheirNames(): void
    {
        self::assertSame(
            'Sonarr asked for this scan 41 times, the file watcher 12 times, and a person once.',
            ScanSources::line($this->job('sonarr'), ['watch' => 12, 'sonarr' => 40, 'manual' => 1]),
        );
    }

    public function testTheCountsOfSeveralScansAddUp(): void
    {
        $counts = ScanSources::counts($this->job('radarr'), ['radarr' => 2]);
        foreach (ScanSources::counts($this->job('watch'), []) as $source => $launches) {
            $counts[$source] = ($counts[$source] ?? 0) + $launches;
        }

        self::assertSame('Radarr asked for a scan of those folders 3 times and the file watcher once.', ScanSources::words($counts, ScanSources::THOSE_FOLDERS));
    }

    /**
     * A schedule's scan and a scan from the command line can wait and be joined, so their own
     * source is counted in the line, and it reads as the task list names it elsewhere.
     */
    #[DataProvider('sourcesThatAreNoConnection')]
    public function testASourceThatIsNoConnectionReadsAsItsName(string $source, string $name): void
    {
        self::assertSame('The file watcher asked for this scan 3 times and ' . $name . ' once.', ScanSources::line($this->job($source), ['watch' => 3]));
    }

    /** @return array<string, array{string, string}> */
    public static function sourcesThatAreNoConnection(): array
    {
        return [
            'a schedule at its time' => ['schedule', 'a schedule'],
            'a schedule catching up' => ['schedule-catchup', 'a schedule catching up'],
            'a schedule a person ran' => ['schedule-manual', 'a schedule a person ran'],
            'the command line' => ['cli', 'the command line'],
        ];
    }

    /**
     * The card of a queued scan that Check Files on Disk asked for 32 times said "Check Files on
     * Disk 32", which read as a disk named Disk 32. The count reads as a count of times.
     */
    public function testACountReadsAsTimesAndNeverAsPartOfTheName(): void
    {
        self::assertSame(
            'Check Files on Disk asked for this scan 32 times.',
            ScanSources::line($this->job('auto-missing'), ['auto-missing' => 31]),
        );
        self::assertSame('Sonarr asked for this scan twice.', ScanSources::words(['sonarr' => 2]));
        self::assertSame('Sonarr asked for this scan 1,204 times.', ScanSources::words(['sonarr' => 1204]));
    }

    /** Every source the task list names has a name here, so none reads as its stored key. */
    public function testEverySourceTheTaskListNamesHasAName(): void
    {
        foreach (array_keys(TaskHistorySearch::TRIGGER_LABELS) as $source) {
            $line = ScanSources::words([$source => 2]);
            self::assertStringEndsWith(' asked for this scan twice.', $line, $source);
            // A stored key is lower case and joins its words with a hyphen, and no name does.
            self::assertDoesNotMatchRegularExpression('/^[A-Z][a-z]*-[a-z]+ asked/', $line, $source);
            self::assertStringStartsNotWith('Cli ', $line);
        }
    }

    private function job(string $source): TaskJob
    {
        return self::assertSucceeded(TaskJob::fromRow([
            'id' => 5,
            'task_key' => 'bb3ab062',
            'status' => 'queued',
            'trigger_source' => $source,
            'target_paths_json' => '["/media/TV"]',
        ]));
    }
}
