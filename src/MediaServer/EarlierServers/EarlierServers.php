<?php

declare(strict_types=1);

namespace App\MediaServer\EarlierServers;

use App\Connections\Registry\ConnectionRepository;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\WatchHistory\WatchHistorySave;
use App\MediaServer\WatchHistory\WatchHistoryStore;

/**
 * What the app keeps about the servers a media server connection reached before the one it
 * answers as now, and the forgetting of one of them. Forgetting changes nothing on any server: it
 * deletes the app's records of the locks and episode orders it set there, the watch history saves
 * of it, the write log, and a Get Recent Changes from Managers and Servers cursor read from it. docs/MEDIA_SERVERS.md
 * "What belongs to a server" lists the records.
 */
// Not final: the controller tests double it.
class EarlierServers
{
    public function __construct(
        private readonly EarlierServerRepository $repository,
        private readonly WatchHistoryStore $store,
        private readonly ConnectionRepository $connections,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The earlier servers of a connection that the app keeps something about. A connection whose
     * own server is not known yet has none, because nothing tells which server is the earlier one.
     *
     * @return Result<list<EarlierServer>>
     */
    public function of(string $connectionKey): Result
    {
        $connectionId = $this->connections->getIdByConfigKey($connectionKey)->log($this->resultHandler, __METHOD__);
        if ($connectionId->isFailure()) {
            return $connectionId;
        }
        if ($connectionId->getValue() < 1) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        $current = $this->repository->currentServer($connectionId->getValue())->log($this->resultHandler, __METHOD__);
        if ($current->isFailure()) {
            return $current;
        }
        if ($current->getValue() === '') {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        $counts = $this->repository->counts($connectionId->getValue(), $current->getValue())->log($this->resultHandler, __METHOD__);
        $cursor = $this->repository->cursorServer($connectionKey)->log($this->resultHandler, __METHOD__);
        if ($counts->isFailure()) {
            return $counts;
        }
        if ($cursor->isFailure()) {
            return $cursor;
        }

        $saves = [];
        foreach ($this->savesOf($connectionKey, $current->getValue()) as $save) {
            $saves[$save->serverId] = ($saves[$save->serverId] ?? 0) + 1;
        }
        $ids = array_keys($counts->getValue() + $saves);
        $cursorServer = $cursor->getValue();
        if ($cursorServer !== '' && $cursorServer !== $current->getValue()) {
            $ids[] = $cursorServer;
        }
        $servers = [];
        foreach (array_values(array_unique(array_map(strval(...), $ids))) as $id) {
            $servers[] = new EarlierServer(
                $id,
                $counts->getValue()[$id]['locks'] ?? 0,
                $counts->getValue()[$id]['order_changes'] ?? 0,
                $saves[$id] ?? 0,
                $cursorServer === $id,
                $this->store->hasWriteLog($connectionKey, $id),
            );
        }

        return Result::successWithArray($servers, '', LogLevel::Debug);
    }

    /**
     * Forgets what the app keeps about one earlier server of the connection. The server the
     * connection answers as now, and one the app keeps nothing about, are refused.
     *
     * @return Result<EarlierServer> what was forgotten
     */
    public function forget(string $connectionKey, string $connectionName, string $serverId): Result
    {
        $earlier = $this->of($connectionKey);
        if ($earlier->isFailure()) {
            return $earlier;
        }
        $server = array_find($earlier->getValue(), static fn(EarlierServer $one): bool => $one->serverId === $serverId);
        if ($server === null) {
            return Result::invalidArgumentFailure(sprintf('%s keeps nothing about another server of that ID.', LogText::name($connectionName)), LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $connectionId = $this->connections->getIdByConfigKey($connectionKey)->log($this->resultHandler, __METHOD__);
        if ($connectionId->isFailure()) {
            return $connectionId;
        }
        $rows = $this->repository->forget($connectionId->getValue(), $connectionKey, $serverId)->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure()) {
            return $rows;
        }
        $kept = [];
        foreach ($this->savesOf($connectionKey, '') as $save) {
            if ($save->serverId === $serverId && $this->store->delete($save)->log($this->resultHandler, __METHOD__)->isFailure()) {
                $kept[] = $save->name;
            }
        }
        if (!$this->store->dropWriteLog($connectionKey, $serverId)) {
            $kept[] = 'the write log';
        }
        if ($kept !== []) {
            return Result::fileSystemFailure(sprintf('The records were forgotten, but these files could not be deleted: %s.', implode(', ', $kept)))
                ->withCategory(LogCategory::forClass(self::class));
        }
        $this->logger->info(sprintf('Forgot what %s kept about the earlier server %s.', LogText::name($connectionName), $serverId), LogCategory::forClass(self::class));

        return Result::successWithObject($server, sprintf('Forgot what %s kept about the earlier server.', LogText::name($connectionName)));
    }

    /**
     * The connection's watch history saves of servers other than `$current`, of any server when it is ''.
     *
     * @return list<WatchHistorySave>
     */
    private function savesOf(string $connectionKey, string $current): array
    {
        return array_values(array_filter(
            $this->store->saves(),
            static fn(WatchHistorySave $save): bool => $save->connectionKey === $connectionKey && $save->serverId !== '' && $save->serverId !== $current,
        ));
    }
}
