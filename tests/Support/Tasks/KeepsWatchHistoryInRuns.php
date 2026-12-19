<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\RenumberedItems;
use App\Library\Merge\MetadataMergeService;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\MediaServer\Plexmatch\PlexmatchNumbers;
use App\MediaServer\SeriesWriters\SeriesTwins;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackLedger;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackLedgers;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackService;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackStart;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\EpisodeRename\EpisodeRenamePlanner;
use App\MetadataProvider\EpisodeRename\EpisodeRenameRepository;
use App\Tasks\User\Rename\EpisodeRenameRunFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\SeriesWritersFactory;

/**
 * Gives a folder rename task real runs that keep watch history, with one server whose save lists
 * the files the test names, or a save that fails, and a real ledger in a folder the test names.
 */
trait KeepsWatchHistoryInRuns
{
    /** The runs that keep watch history, or null when Keep Watch History is off. */
    private ?EpisodeRenameRunFactory $runs = null;

    /** The ledger the run that keeps watch history writes to, once it began. */
    private ?WatchPutBackLedger $ledger = null;

    /** @var list<list<string>> The title folders of each save of watch history. */
    private array $saved = [];

    /**
     * @param list<string> $shown The files the server lists of the series.
     * @param ?Result<WatchPutBackStart> $failure
     */
    private function keepWatchHistory(string $directory, array $shown, ?Result $failure = null): void
    {
        $repository = self::createStub(EpisodeRenameRepository::class);
        $repository->method('titleIdsAt')->willReturn(Result::successWithArray([5]));
        $repository->method('seriesFoldersAmong')->willReturnCallback(static fn(array $titlePaths): Result => Result::successWithArray($titlePaths));
        $repository->method('seriesOnServers')->willReturn(Result::successWithArray(['plex-1' => ['77' => ['title' => 'Show', 'titleId' => 5]]]));
        $map = self::createStub(EpisodeMapRepository::class);
        $map->method('storedMatches')->willReturn(Result::successWithArray([]));
        $watchHistory = self::createStub(WatchPutBackService::class);
        $watchHistory->method('begin')->willReturnCallback(function (array $titlePaths) use ($directory, $shown, $failure): Result {
            $titlePaths = array_values(array_filter($titlePaths, is_string(...)));
            $this->saved[] = $titlePaths;
            if ($failure !== null) {
                return $failure;
            }
            $this->ledger = new WatchPutBackLedgers($directory . '/ledgers', new SpyLogger())->start();
            self::assertNotNull($this->ledger);
            foreach ($titlePaths as $titlePath) {
                $this->ledger->title($titlePath);
            }
            $this->ledger->saved('plex-1', 'save-1', $shown);

            return Result::successWithObject(new WatchPutBackStart(['Plex'], [], $this->ledger));
        });
        $this->runs = new EpisodeRenameRunFactory(
            $repository,
            self::createStub(RenumberedItems::class),
            $map,
            self::createStub(MetadataMergeService::class),
            $watchHistory,
            self::createStub(LibraryChangeBroadcaster::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(EpisodeRenamePlanner::class),
            SeriesWritersFactory::in($directory . '/series-writers', self::createStub(SeriesTwins::class), $watchHistory),
            self::createStub(PlexmatchNumbers::class),
        );
    }

    /** The ledgers the run left that name this title folder, for the task that puts watch history back. */
    private function ledgersLeftFor(string $directory, string $titlePath): int
    {
        return count(new WatchPutBackLedgers($directory . '/ledgers', new SpyLogger())->touching([$titlePath])['free']);
    }
}
