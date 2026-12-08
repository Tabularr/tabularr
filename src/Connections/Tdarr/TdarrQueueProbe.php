<?php

declare(strict_types=1);

namespace App\Connections\Tdarr;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Library\FileUse\EncoderQueueScope;
use App\Library\FileUse\FileUseCause;
use App\Library\FileUse\FileUseProbe;
use App\Library\FileUse\FileUseVerdict;

/**
 * Asks Tdarr whether the file is in progress or waits in its queue, as far as
 * `tasks.file_use.processing_scope` reaches. A verdict names the connection, as
 * {@see \App\Library\FileUse\EncoderQueueProbe} does for the other encoders.
 *
 * The probe returns without a request when the scope is off or no usable Tdarr connection
 * exists. A fallback URL alone does not activate it.
 *
 * It is the one probe that sees a writer before it starts writing, because a queued transcode
 * has not touched the file and so has no mtime to give away.
 *
 * {@see TdarrProcessor} amortizes the HTTP cost at one refresh per TTL for the whole run
 * rather than one request per file, which is what lets this probe sit on a per-file path. It
 * is consulted last, so a file already ruled busy by a local stat never pays for it.
 */
final class TdarrQueueProbe implements FileUseProbe
{
    private const string SOURCE = 'Tdarr';

    private const string SETTING = 'tasks.file_use.processing_scope';

    public function __construct(
        private readonly TdarrProcessor $tdarrProcessor,
        private readonly ?Config        $config = null,
    ) {}

    #[\Override]
    public function probe(string $path): FileUseVerdict
    {
        $scope = EncoderQueueScope::fromStored(
            $this->config?->settingString(self::SETTING) ?? SettingsRegistry::defaultFor(self::SETTING),
        );
        if (!$scope->checksInProgress()) {
            return FileUseVerdict::free(self::SOURCE);
        }

        if ($this->tdarrProcessor->connections() === []) {
            return FileUseVerdict::free(self::SOURCE);
        }

        // These calls refresh the snapshots, so the staleness question can only be asked
        // after them. A hit against a stale snapshot is still a real hit, because a file Tdarr
        // was working on a minute ago is a file to leave alone.
        // Both sets refresh on every file the scope reaches, so a run reads the queue on the
        // same schedule whichever file comes first.
        $inProgress = $this->tdarrProcessor->inProgressHolder($path);
        $queued = $scope->checksQueued() ? $this->tdarrProcessor->queuedHolder($path) : null;
        if ($inProgress !== null) {
            return $this->inUse($inProgress, $inProgress->name . ' is processing it', 'has staged to replace');
        }
        if ($queued !== null) {
            return $this->inUse($queued, $queued->name . ' has it queued', 'has queued');
        }

        $failed = $this->tdarrProcessor->failedConnection($scope);
        if ($failed !== null) {
            return FileUseVerdict::unknown($failed->name, $failed->name . ' did not answer, so its queue could not be checked');
        }

        return FileUseVerdict::free(self::SOURCE);
    }

    /**
     * A verdict that names the connection. A file in progress is in Tdarr's staging area, which
     * holds it until Tdarr replaces the original, so the action says it is staged to replace.
     */
    private function inUse(Connection $connection, string $reason, string $action): FileUseVerdict
    {
        return FileUseVerdict::inUse($connection->name, $reason, FileUseCause::ProcessingQueue, connectionType: $connection->type, action: $action);
    }
}
