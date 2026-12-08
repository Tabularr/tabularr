<?php

declare(strict_types=1);

namespace App\Library\FileUse;

use App\Config\Config;
use App\Config\Model\PathMapper;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\RemotePathRefresh;
use App\Connections\Registry\RemotePathSnapshot;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\MonotonicClock;

/**
 * Asks each enabled connection of one encoder type which files it has in progress and which
 * wait in its queue, as far as `tasks.file_use.processing_scope` reaches.
 *
 * Each connection keeps two {@see RemotePathSnapshot}s. Files in progress refresh every
 * {@see SettingsRegistry::FILE_USE_ENCODER_IN_PROGRESS_TTL_SECONDS} and queued files every
 * {@see SettingsRegistry::FILE_USE_ENCODER_QUEUED_TTL_SECONDS}, and the queue is read only
 * while the in-progress read answers. An encoder that does not answer makes a miss
 * `Unknown`, because a file it works on would be lost to a change. See
 * docs/FILE_USE.md "Encoder queues".
 */
abstract class EncoderQueueProbe implements FileUseProbe
{
    private const string SETTING = 'tasks.file_use.processing_scope';

    /** @var array<string, array{RemotePathSnapshot, RemotePathSnapshot}> The in-progress and queued snapshots per connection id. */
    private array $snapshots = [];

    public function __construct(
        private readonly ConnectionRegistry $connectionRegistry,
        private readonly MonotonicClock     $monotonicClock,
        private readonly LoggerInterface    $logger,
        private readonly ?Config            $config = null,
    ) {}

    /** The connection type this encoder's connections carry. */
    abstract protected function connectionType(): string;

    /**
     * The encoder's path of every file it has in progress, or null when it did not answer.
     *
     * @return list<string>|null
     */
    abstract protected function fetchInProgress(Connection $connection, string $baseUrl): ?array;

    /**
     * The encoder's path of every file waiting in its queue, or null when it did not answer
     * or the queue could not be read whole.
     *
     * @return list<string>|null
     */
    abstract protected function fetchQueued(Connection $connection, string $baseUrl): ?array;

    #[\Override]
    public function probe(string $path): FileUseVerdict
    {
        $scope = EncoderQueueScope::fromStored(
            $this->config?->settingString(self::SETTING) ?? SettingsRegistry::defaultFor(self::SETTING),
        );
        if (!$scope->checksInProgress()) {
            return FileUseVerdict::free(static::class);
        }

        $unknown = null;
        foreach ($this->connectionRegistry->getEnabledConnections($this->connectionType()) as $connection) {
            if (!$connection->isUsable()) {
                continue;
            }
            [$inProgress, $queued] = $this->snapshots[$connection->id] ??= [new RemotePathSnapshot(), new RemotePathSnapshot()];
            $baseUrl = $this->connectionRegistry->buildConnectionBaseUrl($connection);
            $mapper = fn(): PathMapper => (new PathMapper($connection->pathMappings))->withRefusalLog($this->logger, self::class);
            $now = $this->monotonicClock->now();

            $this->report($connection, $inProgress->refreshIfDue(
                $now,
                SettingsRegistry::FILE_USE_ENCODER_IN_PROGRESS_TTL_SECONDS,
                fn(): ?array => $this->fetchInProgress($connection, $baseUrl),
                $mapper,
            ));
            // Both sets refresh on every file the scope reaches, so a run reads the queue on
            // the same schedule whichever file comes first.
            if ($scope->checksQueued() && !$inProgress->lastRefreshFailed()) {
                $this->report($connection, $queued->refreshIfDue(
                    $now,
                    SettingsRegistry::FILE_USE_ENCODER_QUEUED_TTL_SECONDS,
                    fn(): ?array => $this->fetchQueued($connection, $baseUrl),
                    $mapper,
                ));
            }

            // A hit against a stale set is still a hit, because a file the encoder was
            // working on a minute ago is a file to leave alone.
            if ($inProgress->contains($path)) {
                return $this->inUse($connection, $connection->name . ' is processing it', 'is processing');
            }
            if ($scope->checksQueued() && $queued->contains($path)) {
                return $this->inUse($connection, $connection->name . ' has it queued', 'has queued');
            }
            if ($inProgress->lastRefreshFailed() || ($scope->checksQueued() && $queued->lastRefreshFailed())) {
                $unknown ??= FileUseVerdict::unknown($connection->name, $connection->name . ' did not answer, so its queue could not be checked');
            }
        }

        return $unknown ?? FileUseVerdict::free(static::class);
    }

    private function inUse(Connection $connection, string $reason, string $action): FileUseVerdict
    {
        return FileUseVerdict::inUse($connection->name, $reason, FileUseCause::ProcessingQueue, connectionType: $connection->type, action: $action);
    }

    /** Logs the first failure of an outage once, rather than once per file. */
    private function report(Connection $connection, RemotePathRefresh $refresh): void
    {
        if ($refresh === RemotePathRefresh::OutageStarted) {
            $this->logger->warning(
                LogText::name($connection->name) . ' is unreachable. File-in-use answers fall back to the remaining probes until it responds again.',
            );
        }
    }
}
