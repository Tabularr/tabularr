<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Rename\RenameFromMediaInfo;
use App\Web\Presenters\TaskFileCard;
use PHPUnit\Framework\TestCase;

/**
 * The card a click on a file's status chip opens says what the run did to the file in plain
 * words, from the run's own result, and leaves the command output to the task log.
 */
final class TaskFileCardTest extends TestCase
{
    private static function job(string $status = 'completed', ?string $finishedAt = '2026-12-08 19:05:00'): TaskJob
    {
        $job = TaskJob::fromRow([
            'id'                => 12,
            'task_key'          => 'fa5b0d84',
            'status'            => $status,
            'target_paths_json' => '[]',
            'started_at'        => '2026-12-08 19:04:00',
            'finished_at'       => $finishedAt,
            'updated_at'        => '2026-12-08 19:05:00',
        ])->getValue();
        self::assertInstanceOf(TaskJob::class, $job);

        return $job;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function card(string $class, array $row, string $lane, string $status = 'completed'): TaskFileCard
    {
        $registry = new TaskRegistry();

        return TaskFileCard::of(self::job($status), $registry->forClass($class), $row, $lane);
    }

    /** A name that holds a backslash is shown whole on Linux and a Mac, and on Windows a backslash separates names. */
    public function testARenamedFileWithABackslashInItsNameIsNamedWhole(): void
    {
        $row = ['status' => 'completed', 'effect' => 'changed', 'file_path' => '/music/AC\\DC.mkv', 'new_file_path' => '/music/AC\\DC Live.mkv'];
        $names = static function (HostPlatform $host) use ($row): array {
            $card = TaskFileCard::of(self::job(), new TaskRegistry()->forClass(RenameFromMediaInfo::class), $row, 'updated', $host);

            return [$card->oldName, $card->newName];
        };

        self::assertSame(['AC\\DC.mkv', 'AC\\DC Live.mkv'], $names(HostPlatform::Linux));
        self::assertSame(['AC\\DC.mkv', 'AC\\DC Live.mkv'], $names(HostPlatform::MacOs));
        self::assertSame(['DC.mkv', 'DC Live.mkv'], $names(HostPlatform::Windows));
    }

    public function testARenamedFileNamesItsOldNameAndItsNewName(): void
    {
        $card = self::card(RenameFromMediaInfo::class, [
            'status'            => 'completed',
            'effect'            => 'changed',
            'new_media_file_id' => 8,
            'file_path'         => '/tv/Show/Show S01E01 [x264].mkv',
            'new_file_path'     => '/tv/Show/Show S01E01 [HEVC].mkv',
            'report_json'       => new FileReport('Renamed to match MediaInfo')->toJson(),
        ], 'updated');

        self::assertSame('Rename from MediaInfo', $card->taskName);
        self::assertSame('fa-solid fa-pen-ruler', $card->taskIcon);
        self::assertSame('updated', $card->laneState);
        self::assertSame('ended', $card->runState);
        self::assertSame('2026-12-08 19:05:00', $card->endedAt);
        self::assertSame('The task renamed this file.', $card->said);
        self::assertSame('Renamed to match MediaInfo.', $card->reason);
        self::assertSame('Show S01E01 [x264].mkv', $card->oldName);
        self::assertSame('Show S01E01 [HEVC].mkv', $card->newName);
    }

    public function testAnUnchangedFileSaysWhyTheTaskLeftIt(): void
    {
        $card = self::card(RenameFromMediaInfo::class, [
            'status'      => 'completed',
            'effect'      => 'unchanged',
            'file_path'   => '/tv/Show/Show S01E02.mkv',
            'report_json' => new FileReport('The name already matches MediaInfo')->toJson(),
        ], 'unchanged');

        self::assertSame('The task left this file unchanged.', $card->said);
        self::assertSame('The name already matches MediaInfo.', $card->reason);
        self::assertSame('', $card->oldName);
    }

    public function testABlockedFileSaysTheTaskCouldNotChangeIt(): void
    {
        $card = self::card(EditTracks::class, [
            'status'      => 'skipped',
            'file_path'   => '/tv/Show/Show S01E03.mkv',
            'report_json' => new FileReport(FileReport::REASON_OUTSIDE_LIBRARY)->toJson(),
        ], 'blocked');

        self::assertSame('Edit Tracks', $card->taskName);
        self::assertSame('The task could not change this file.', $card->said);
        self::assertSame('Outside every library.', $card->reason);
    }

    public function testAFailedFileGivesTheFailureAndLeavesTheCommandOutputToTheLog(): void
    {
        $report = FileReport::failure(Result::commandFailure("mkvmerge could not write the file\nError: disk full"))
            ->withDetail(FileReportDetail::tags('Tracks', [['text' => 'English']], FileReportTagTone::Kept));
        $card = self::card(EditTracks::class, [
            'status'      => 'failed',
            'file_path'   => '/tv/Show/Show S01E04.mkv',
            'report_json' => $report->toJson(),
        ], 'failed');

        self::assertSame('The task failed on this file.', $card->said);
        self::assertSame('mkvmerge could not write the file.', $card->reason);
        self::assertSame([FileReportDetail::TAGS], array_map(static fn(FileReportDetail $detail): string => $detail->kind, $card->details));
    }

    public function testARunThatIsStillGoingHasNoEnd(): void
    {
        $card = TaskFileCard::of(self::job('running', null), new TaskRegistry()->forClass(EditTracks::class), ['status' => 'processing'], 'running');

        self::assertSame('running', $card->runState);
        self::assertNull($card->endedAt);
        self::assertSame('The task is working on this file now.', $card->said);
    }

    public function testARunWithNoResultForTheFileSaysSo(): void
    {
        $card = self::card(EditTracks::class, [], 'not-a-state');

        self::assertSame('This run has no result for this file.', $card->said);
        self::assertSame('', $card->laneState);
    }
}
