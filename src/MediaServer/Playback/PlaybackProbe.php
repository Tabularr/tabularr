<?php

declare(strict_types=1);

namespace App\MediaServer\Playback;

use App\Config\Config;
use App\Config\Model\PathMapper;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\RemotePathRefresh;
use App\Connections\Registry\RemotePathSnapshot;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Library\FileUse\FileUseCause;
use App\Library\FileUse\FileUseProbe;
use App\Library\FileUse\FileUseVerdict;

/**
 * Asks each enabled media server connection of a module's types what is playing, and defers a
 * file one of them plays or holds paused.
 *
 * Each connection keeps its own {@see RemotePathSnapshot}, refreshed every
 * {@see SettingsRegistry::FILE_USE_PLAYBACK_TTL_SECONDS}, so a run asks each server once per
 * window rather than once per file. A server that does not answer counts as playing nothing,
 * because a file playing during a change costs at most an interrupted stream. Its outage logs
 * once at verbose level. See docs/FILE_USE.md "Media server playback".
 */
abstract class PlaybackProbe implements FileUseProbe
{
    private const string SETTING = 'tasks.file_use.playback_enabled';

    /** @var array<string, RemotePathSnapshot> One snapshot per connection id. */
    private array $snapshots = [];

    public function __construct(
        private readonly ConnectionRegistry $connectionRegistry,
        private readonly MonotonicClock     $monotonicClock,
        private readonly LoggerInterface    $logger,
        private readonly ?Config            $config = null,
    ) {}

    /**
     * The connection types this module's servers answer for.
     *
     * @return list<string>
     */
    abstract protected function connectionTypes(): array;

    /**
     * The server path of every file the connection plays or holds paused, or null when it did
     * not answer.
     *
     * @return list<string>|null
     */
    abstract protected function fetchPlayingFiles(Connection $connection, string $baseUrl): ?array;

    #[\Override]
    public function probe(string $path): FileUseVerdict
    {
        $enabled = $this->config?->settingBool(self::SETTING) ?? SettingsRegistry::defaultBool(self::SETTING);
        if (!$enabled) {
            return FileUseVerdict::free(static::class);
        }

        $now = $this->monotonicClock->now();
        foreach ($this->connectionTypes() as $type) {
            foreach ($this->connectionRegistry->getEnabledConnections($type) as $connection) {
                if (!$connection->isUsable()) {
                    continue;
                }
                $snapshot = $this->snapshots[$connection->id] ??= new RemotePathSnapshot();
                $baseUrl = $this->connectionRegistry->buildConnectionBaseUrl($connection);
                $refresh = $snapshot->refreshIfDue(
                    $now,
                    SettingsRegistry::FILE_USE_PLAYBACK_TTL_SECONDS,
                    fn(): ?array => $this->fetchPlayingFiles($connection, $baseUrl),
                    fn(): PathMapper => (new PathMapper($connection->pathMappings))->withRefusalLog(new ResultHandler($this->logger), self::class),
                );
                if ($refresh === RemotePathRefresh::OutageStarted) {
                    $this->logger->verbose(
                        $connection->name . ' did not say what is playing, so the file-use check treats it as playing nothing until it answers.',
                    );
                }

                // A stale set is ignored rather than trusted, because a server that cannot
                // answer is not streaming a file either.
                if (!$snapshot->lastRefreshFailed() && $snapshot->contains($path)) {
                    return FileUseVerdict::inUse(
                        $connection->name,
                        $connection->name . ' is playing it',
                        FileUseCause::Playback,
                        connectionType: $connection->type,
                    );
                }
            }
        }

        return FileUseVerdict::free(static::class);
    }
}
