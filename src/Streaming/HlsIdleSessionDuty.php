<?php

declare(strict_types=1);

namespace App\Streaming;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Background\BackgroundDuty;
use App\Core\Files\FilesystemLink;
use App\Core\Files\FolderListing;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DirectoryTools;
use App\Core\Utils\MonotonicClock;

/**
 * Ends a player's conversion once no player has asked for it for five minutes, and deletes its
 * folder.
 *
 * Closing a player, loading the page again, and leaving the page each send the session's stop.
 * A browser that crashes, loses its network, or sleeps sends nothing, and its ffmpeg then
 * converts to the end of the file, which for a long film is gigabytes nobody watches. An open
 * player sends a "still here" request every minute, paused or not, and every playlist and
 * segment request counts too, so each touches the session's {@see HlsSessionManager::ALIVE_FILE}.
 * A session whose marker is older than {@see SettingsRegistry::HLS_IDLE_SECONDS} lost its
 * player. A session without the marker goes by its newest file.
 *
 * The whole folder goes, the cancellation marker with it, so a player that wakes from sleep
 * asks for a segment and starts a new conversion rather than being told playback was canceled.
 */
final class HlsIdleSessionDuty implements BackgroundDuty
{
    private ?float $lastTick = null;

    public function __construct(
        private readonly Config $config,
        private readonly HlsProcessSupervisor $processSupervisor,
        private readonly DirectoryTools $directoryTools,
        private readonly MonotonicClock $clock,
        private readonly LoggerInterface $logger,
    ) {}

    #[\Override]
    public function name(): string
    {
        return 'hls-idle';
    }

    #[\Override]
    public function secondsUntilNextTick(): int
    {
        return $this->lastTick === null
            ? 0
            : max(0, (int) ceil(SettingsRegistry::HLS_IDLE_CHECK_SECONDS - ($this->clock->now() - $this->lastTick)));
    }

    /** @return Result<null> */
    #[\Override]
    public function tick(): Result
    {
        if ($this->secondsUntilNextTick() > 0) {
            return Result::noOp();
        }
        $this->lastTick = $this->clock->now();
        $root = HlsRoot::path($this->config);
        if ($root === '' || !is_dir($root)) {
            return Result::success('', LogLevel::Debug);
        }
        $cutoff = time() - SettingsRegistry::HLS_IDLE_SECONDS;
        foreach (@FolderListing::scan($root) ?: [] as $entry) {
            $directory = $root . DIRECTORY_SEPARATOR . $entry;
            // The folder can be one people use too, so only a name Tabularr gives a session is one.
            if (!HlsSessionManager::isSessionName($entry) || !is_dir($directory) || FilesystemLink::isLink($directory)) {
                continue;
            }
            $lastAsked = $this->lastAsked($directory);
            if ($lastAsked === null || $lastAsked >= $cutoff) {
                continue;
            }
            $this->processSupervisor->cancelSession($directory);
            $this->directoryTools->deleteTree($directory);
            $this->logger->info(
                'Ended a video preview no player asked for since ' . date('c', $lastAsked) . ': ' . LogText::path($directory),
                LogCategory::forClass(self::class),
            );
        }

        return Result::success('', LogLevel::Debug);
    }

    #[\Override]
    public function shutdown(): void {}

    /** When a player last asked for the session, or null for an empty folder. */
    private function lastAsked(string $directory): ?int
    {
        $marker = $directory . DIRECTORY_SEPARATOR . HlsSessionManager::ALIVE_FILE;
        clearstatcache(true, $marker);
        $time = @filemtime($marker);

        return $time !== false ? $time : $this->directoryTools->newestMtime($directory);
    }
}
