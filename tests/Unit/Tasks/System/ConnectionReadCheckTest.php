<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Connections\Registry\Connection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\ConnectionReadCheck;
use App\Tasks\System\DatabaseOptimizeSystemTask;
use App\Tasks\System\PruneHistoryAndLogsSystemTask;
use App\Tasks\System\RecentChangesSyncSystemTask;
use App\Tasks\System\UpdateLibraryStatisticsSystemTask;
use App\Tasks\User\Metadata\LockMetadataInPlex;
use App\Tasks\User\Metadata\UnlockMetadataInPlex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/** Which running tasks read a connection, so Clear Data waits for them and for no other. */
final class ConnectionReadCheckTest extends TestCase
{
    /**
     * Sonarr serves /media/tv, Plex serves /media/tv and /media/movies, and Radarr serves nothing.
     *
     * @return iterable<string, array{string, string, list<string>, list<int>, bool}>
     */
    public static function scans(): iterable
    {
        yield 'a scan of every library, of a bound manager' => ['sonarr', 'running', [], [], true];
        yield 'a scan of a title of the manager\'s path' => ['sonarr', 'running', ['/media/tv/Show'], [], true];
        yield 'a scan of a folder above the manager\'s path' => ['sonarr', 'running', ['/media'], [], true];
        yield 'a scan of another path' => ['sonarr', 'running', ['/media/movies/Film'], [], false];
        yield 'a scan of a path whose name only begins the same' => ['sonarr', 'running', ['/media/tv2/Show'], [], false];
        yield 'a scan of the path\'s library' => ['sonarr', 'running', [], [1], true];
        yield 'a scan of another library' => ['sonarr', 'running', [], [2], false];
        yield 'a media server, through its binding' => ['plex', 'running', ['/media/movies/Film'], [], true];
        yield 'a connection no path names' => ['radarr', 'running', [], [], false];
        yield 'a provider, which every scan reads' => ['themoviedb', 'running', ['/media/movies/Film'], [], true];
        yield 'a scan that starts' => ['sonarr', 'starting', [], [], true];
        yield 'a scan that waits in the queue' => ['sonarr', 'queued', [], [], false];
    }

    /**
     * @param list<string> $targets
     * @param list<int> $libraryIds
     */
    #[DataProvider('scans')]
    public function testAScanReadsTheConnectionsItsFoldersName(string $type, string $status, array $targets, array $libraryIds, bool $reads): void
    {
        $job = $this->job(TaskKeys::scan('scan'), $status, $targets, $libraryIds);

        self::assertSame($reads ? 'Library Scan' : null, $this->check([$job])->runningTask($this->connection($type)));
    }

    /** A task that only writes stored rows keeps the clear waiting in the queue, and refuses nothing. */
    public function testATaskThatAsksNoConnectionIsNoReader(): void
    {
        foreach ([UpdateLibraryStatisticsSystemTask::class, DatabaseOptimizeSystemTask::class, PruneHistoryAndLogsSystemTask::class] as $class) {
            self::assertNull($this->check([$this->job(TaskKeys::of($class), 'running')])->runningTask($this->connection('sonarr')), $class);
        }
    }

    public function testASyncIsAReader(): void
    {
        foreach ([TaskKeys::sync('plex'), TaskKeys::of(RecentChangesSyncSystemTask::class)] as $key) {
            self::assertNotNull($this->check([$this->job($key, 'running')])->runningTask($this->connection('plex')), $key);
        }
    }

    /**
     * A task that changes media servers asks each server that holds the chosen files, so Clear Data
     * waits for it, as it does for a task of one server type.
     */
    public function testATaskThatChangesMediaServersReadsEveryOneThatServesItsFolders(): void
    {
        foreach ([LockMetadataInPlex::class, UnlockMetadataInPlex::class] as $class) {
            foreach (['plex', 'jellyfin'] as $type) {
                self::assertNotNull($this->check([$this->job(TaskKeys::of($class), 'running', ['/media/movies/Film'])])->runningTask($this->connection($type)), $class . ' ' . $type);
            }
            self::assertNull($this->check([$this->job(TaskKeys::of($class), 'running', ['/media/movies/Film'])])->runningTask($this->connection('sonarr')), $class . ' reads no media manager.');
        }
    }

    /** A disabled connection is read by nothing, so its data can always be cleared. */
    public function testADisabledConnectionIsReadByNothing(): void
    {
        $job = $this->job(TaskKeys::scan('scan'), 'running');

        self::assertNull($this->check([$job])->runningTask($this->connection('sonarr', enabled: false)));
    }

    /** What cannot be read counts as a scan that reads it. */
    public function testAFailedReadCountsAsAReader(): void
    {
        self::assertSame('A scan', $this->check(null)->runningTask($this->connection('sonarr')));
        $job = $this->job(TaskKeys::scan('scan'), 'running', ['/media/movies/Film']);
        self::assertSame('Library Scan', $this->check([$job], librariesReadable: false)->runningTask($this->connection('sonarr')));
        $library = $this->job(TaskKeys::scan('scan'), 'running', [], [2]);
        self::assertSame('Library Scan', $this->check([$library], librariesReadable: true, pathsReadable: false)->runningTask($this->connection('sonarr')));
    }

    /** @param list<TaskJob>|null $jobs */
    private function check(?array $jobs, bool $librariesReadable = true, bool $pathsReadable = true): ConnectionReadCheck
    {
        $repository = self::createStub(TaskJobRepository::class);
        $repository->method('listActiveJobs')->willReturn($jobs === null ? Result::databaseFailure('unreadable') : Result::successWithArray($jobs));
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listLibrariesWithPaths')->willReturn(!$librariesReadable ? Result::databaseFailure('unreadable') : Result::successWithArray([
            ['id' => 1, 'paths' => [['path' => '/media/tv', 'connection_config_key' => 'sonarr', 'media_servers' => ['plex']]]],
            ['id' => 2, 'paths' => [['path' => '/media/movies', 'connection_config_key' => null, 'media_servers' => ['plex', 'jellyfin']]]],
        ]));
        $libraries->method('listActivePaths')->willReturnCallback(static fn(array $ids): Result => !$pathsReadable
            ? Result::databaseFailure('unreadable')
            : Result::successWithArray($ids === [1] ? ['/media/tv'] : ['/media/movies']));

        return new ConnectionReadCheck($repository, new TaskRegistry(), $libraries, new ResultHandler(self::createStub(LoggerInterface::class)));
    }

    /**
     * @param list<string> $targets
     * @param list<int> $libraryIds
     */
    private function job(string $taskKey, string $status, array $targets = [], array $libraryIds = []): TaskJob
    {
        return new TaskJob(1, $taskKey, $status, 0, $targets, 'manual', null, null, 0, 0, 0, 0, 0, $libraryIds === [] ? [] : ['library_ids' => $libraryIds], [], null, null, null, '', null, null, '', '');
    }

    private function connection(string $type, bool $enabled = true): Connection
    {
        return new Connection($type, 'Main', $type, $enabled, 'fixture.invalid', 1234, false, '', 'key', '');
    }
}
