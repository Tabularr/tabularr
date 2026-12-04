<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Tasks\Jobs\TaskJob;
use PHPUnit\Framework\TestCase;

/**
 * The files a watcher's events named ride on a scan's job as engine plumbing: read as a clean list,
 * and never reported or relaunched as a task option.
 */
final class TaskJobWatchedFilesTest extends TestCase
{
    public function testTheWatchedFilesAreReadAsACleanList(): void
    {
        self::assertSame(['/m/a.mkv', '/m/b.mkv'], TaskJob::watchedFilesOf([TaskJob::WATCHED_FILES_OPTION => ['/m/a.mkv', '', '/m/b.mkv', '/m/a.mkv']]));
        self::assertSame([], TaskJob::watchedFilesOf([TaskJob::WATCHED_FILES_OPTION => '/m/a.mkv']));
        self::assertSame([], TaskJob::watchedFilesOf([]));
    }

    public function testTheWatchedFilesAreNoTaskOption(): void
    {
        $job = TaskJob::fromRow(['options_json' => '{"scan_gates":"scan","watched_files":["/m/a.mkv"],"memory_limit_mb":512}'])->getValue();

        self::assertSame(['memory_limit_mb' => 512], $job->taskOptions());
    }

    /**
     * The ids each media server's change gave a queued folder are stored as triples and read back
     * by connection and title folder, each id once, and a triple of another shape is left out.
     */
    public function testTheFeedItemIdsAreReadBackFromTheirTriplesAndAreNoTaskOption(): void
    {
        $ids = ['jellyfin_main' => ['/m/Film' => ['a1', 'a2']], 'emby_main' => ['/m/Show' => ['77']]];
        $triples = TaskJob::feedItemIdsOption($ids);

        self::assertSame([['jellyfin_main', '/m/Film', ['a1', 'a2']], ['emby_main', '/m/Show', ['77']]], $triples);
        self::assertSame($ids, TaskJob::feedItemIdsOf([TaskJob::FEED_ITEM_IDS_OPTION => $triples]));
        self::assertSame(
            ['plex_main' => ['/m/Film' => ['9', '10']]],
            TaskJob::feedItemIdsOf([TaskJob::FEED_ITEM_IDS_OPTION => [['plex_main', '/m/Film', ['9']], ['plex_main', '/m/Film', ['9', '10']], ['', '/m/Other', ['1']], ['plex_main', '/m/Empty', []], 'not a triple']]),
        );
        self::assertSame([], TaskJob::feedItemIdsOf([TaskJob::FEED_ITEM_IDS_OPTION => 'jellyfin_main']));

        $job = TaskJob::fromRow(['options_json' => '{"scan_gates":"scan","feed_item_ids":[["jellyfin_main","/m/Film",["a1"]]],"memory_limit_mb":512}'])->getValue();

        self::assertSame(['memory_limit_mb' => 512], $job->taskOptions());
    }

    public function testTheLibrariesAScheduleLeftOutAreReadAsACleanListAndAreNoTaskOption(): void
    {
        self::assertSame(['Movies', 'Music'], TaskJob::leftOutLibrariesOf([TaskJob::LEFT_OUT_LIBRARIES_OPTION => ['Movies', '', 'Music', 'Movies']]));
        self::assertSame([], TaskJob::leftOutLibrariesOf([TaskJob::LEFT_OUT_LIBRARIES_OPTION => 'Movies']));
        self::assertSame([], TaskJob::leftOutLibrariesOf([]));

        $job = TaskJob::fromRow(['options_json' => '{"scan_gates":"scan","first_scan_left_out":["Movies"],"memory_limit_mb":512}'])->getValue();

        self::assertSame(['memory_limit_mb' => 512], $job->taskOptions());
    }
}
