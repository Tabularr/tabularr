<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryAffinityRefresh;
use App\Library\Libraries\LibraryConnectionServing;
use App\Library\Libraries\LibraryRepository;
use App\Library\Libraries\ServedConnection;
use App\Library\ValueObjects\ScanGates;
use App\MetadataProvider\ProvidersTurnedOn;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\RebuildFileAddedDatesLauncher;
use App\Web\Services\ConnectionFirstFill;
use App\Web\Services\LibraryScanService;
use App\Web\Services\MetadataProviderBackfill;
use App\Web\Services\RebuildTitleMetadataTaskLauncher;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * A connection that starts serving its first library queues its own Update over the libraries
 * it serves: a media server its Update from that server, a media manager Update from Media
 * Managers. A metadata provider the save added or turned on owes its unanswered titles and queues
 * Get Latest from it.
 */
final class ConnectionFirstFillTest extends TestCase
{
    public function testEachConnectionThatStartedServingQueuesItsOwnUpdate(): void
    {
        $serving = self::createStub(LibraryConnectionServing::class);
        $serving->method('startServing')->willReturn([
            ['connection_id' => 1, 'type' => 'plex', 'library_ids' => [7]],
            ['connection_id' => 2, 'type' => 'plex', 'library_ids' => [8]],
            ['connection_id' => 3, 'type' => 'sonarr', 'library_ids' => [8]],
            ['connection_id' => 4, 'type' => 'radarr', 'library_ids' => [9]],
            ['connection_id' => 5, 'type' => 'themoviedb', 'library_ids' => [7]],
        ]);
        $scopes = [];
        $repository = self::createStub(LibraryRepository::class);
        $repository->method('listActivePaths')->willReturnCallback(static function (?array $libraryIds) use (&$scopes): Result {
            $scopes[] = $libraryIds;

            return Result::successWithArray(array_map(static fn(mixed $id): string => '/lib' . Cast::toInt($id), $libraryIds ?? []));
        });
        $launches = [];
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::exactly(2))->method('launch')->willReturnCallback(static function (array $payload) use (&$launches): Result {
            $launches[] = [$payload['task_key'], $payload['scan_gates'] ?? null, $payload['target_paths'], $payload['trigger_source']];

            return Result::successWithArray(['job_id' => count($launches)]);
        });

        $queued = $this->firstFill($serving, $repository, $handler)->afterSave([]);

        self::assertSame(['Get Latest from Plex', 'Get Latest from Media Managers'], $queued);

        self::assertSame([[7, 8], [8, 9]], $scopes);
        self::assertSame([
            [TaskKeys::scan(ScanGates::mediaServerPreset('plex')), ScanGates::mediaServerPreset('plex'), ['/lib7', '/lib8'], 'auto'],
            [TaskKeys::scan('force-populate-servarr'), 'force-populate-servarr', ['/lib8', '/lib9'], 'auto'],
        ], $launches);
    }

    /** A save that started no connection serving queues nothing. */
    public function testNothingStartedQueuesNothing(): void
    {
        $serving = self::createStub(LibraryConnectionServing::class);
        $serving->method('startServing')->willReturn([]);
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');

        $this->firstFill($serving, self::createStub(LibraryRepository::class), $handler)->afterSave(null);
    }

    /**
     * A save that turned a connection on or off, by Setup, a settings file import, a restore, or the
     * Connections page, queues Rebuild File Added Dates for the files it left waiting and then the
     * merge of the titles it left waiting, each in a run of its own, when it closes.
     */
    public function testASaveThatLeftFilesAndTitlesWaitingQueuesTheDatingAndThenTheMerge(): void
    {
        $serving = self::createStub(LibraryConnectionServing::class);
        $serving->method('startServing')->willReturn([]);
        $order = [];
        $rebuild = $this->createMock(RebuildTitleMetadataTaskLauncher::class);
        $rebuild->expects(self::exactly(2))->method('launchForTitlesWaiting')->willReturnCallback(static function () use (&$order): Result {
            $order[] = 'merge';

            return Result::successWithArray(['job_id' => 9]);
        });
        $dates = $this->createMock(RebuildFileAddedDatesLauncher::class);
        $dates->expects(self::exactly(2))->method('launchWhenOwed')->willReturnCallback(static function () use (&$order): Result {
            $order[] = 'date files';

            return Result::successWithArray(['job_id' => 8]);
        });

        $this->firstFill($serving, self::createStub(LibraryRepository::class), self::createStub(TaskHandler::class), $rebuild, dates: $dates)->afterSave([]);
        $this->firstFill($serving, self::createStub(LibraryRepository::class), self::createStub(TaskHandler::class), $rebuild, dates: $dates)->queueConnectionUseRuns();

        self::assertSame(['date files', 'merge', 'date files', 'merge'], $order);
    }

    /**
     * A metadata provider the save turned on queues Get Latest from it over every library, and the
     * usable providers ride in the snapshot taken before the save. A snapshot that could not be read
     * compares nothing, so nothing is owed.
     */
    public function testAProviderTheSaveTurnedOnQueuesGetLatestFromIt(): void
    {
        $serving = self::createStub(LibraryConnectionServing::class);
        $serving->method('snapshot')->willReturn([]);
        $serving->method('startServing')->willReturn([]);
        $tmdb = new ServedConnection('tmdb', 5, 'themoviedb', [], false);
        $providers = $this->createMock(ProvidersTurnedOn::class);
        $providers->method('usable')->willReturn([$tmdb]);
        $providers->expects(self::once())->method('oweTurnedOn')->with([])->willReturn(['themoviedb']);
        $repository = self::createStub(LibraryRepository::class);
        $repository->method('listActivePaths')->willReturn(Result::successWithArray(['/lib7']));
        $launches = [];
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')->willReturnCallback(static function (array $payload) use (&$launches): Result {
            $launches[] = [$payload['task_key'], $payload['scan_gates'] ?? null, $payload['trigger_source']];

            return Result::successWithArray(['job_id' => 1]);
        });
        $firstFill = $this->firstFill($serving, $repository, $handler, providers: $providers);

        self::assertEquals([$tmdb], $firstFill->beforeSave());
        $queued = $firstFill->afterSave([]);
        $firstFill->afterSave(null);

        $preset = ScanGates::forcePopulateMetadataProvider('themoviedb')->presetName();
        self::assertSame(['Get Latest from TMDB'], $queued);
        self::assertSame([[TaskKeys::scan($preset), $preset, 'auto']], $launches);
    }

    private function firstFill(LibraryConnectionServing $serving, LibraryRepository $repository, TaskHandler $handler, ?RebuildTitleMetadataTaskLauncher $rebuild = null, ?ProvidersTurnedOn $providers = null, ?RebuildFileAddedDatesLauncher $dates = null): ConnectionFirstFill
    {
        $logger = self::createStub(LoggerInterface::class);
        $refresh = self::createStub(LibraryAffinityRefresh::class);
        $refresh->method('recomputeIfPathsMoved')->willReturn(Result::success());
        $scans = new LibraryScanService($repository, $refresh, $handler, new ResultHandler($logger), $logger, new TaskRegistry());
        if ($rebuild === null) {
            $rebuild = self::createStub(RebuildTitleMetadataTaskLauncher::class);
            $rebuild->method('launchForTitlesWaiting')->willReturn(Result::noOp());
        }

        if ($dates === null) {
            $dates = self::createStub(RebuildFileAddedDatesLauncher::class);
            $dates->method('launchWhenOwed')->willReturn(Result::noOp());
        }

        if ($providers === null) {
            $providers = self::createStub(ProvidersTurnedOn::class);
            $providers->method('usable')->willReturn([]);
            $providers->method('oweTurnedOn')->willReturn([]);
        }

        return new ConnectionFirstFill($serving, $scans, new ResultHandler($logger), $logger, $rebuild, $providers, new MetadataProviderBackfill($scans, new ResultHandler($logger)), $dates);
    }
}
