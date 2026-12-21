<?php

declare(strict_types=1);

namespace App\Streaming;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Background\BackgroundDuty;
use App\Core\Files\FolderListing;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\MonotonicClock;

/**
 * Stops a video preview's ffmpeg once its stream directory holds more than it may, or the disk
 * under it is nearly full.
 *
 * ffmpeg outlives the request that started it, so nothing else watches it. A video stored
 * compressed can write a thousand times its own size, and it goes on after the player closed.
 */
final class HlsOutputDuty implements BackgroundDuty
{
    /** The session file holding how many bytes its directory may take. */
    public const string LIMIT_FILE = AppDataRoot::HLS_LIMIT_FILE;

    private ?float $lastTick = null;

    /** @param (\Closure(string): (float|false))|null $freeSpace Answers a folder's free bytes, which a test supplies. */
    public function __construct(
        private readonly Config $config,
        private readonly HlsProcessSupervisor $processSupervisor,
        private readonly MonotonicClock $clock,
        private readonly ByteFormatter $bytes,
        private readonly LoggerInterface $logger,
        private readonly ?\Closure $freeSpace = null,
    ) {}

    /** How many bytes a session that streams a video of `$sourceBytes` may take. */
    public static function limitFor(int $sourceBytes): int
    {
        return max(SettingsRegistry::HLS_OUTPUT_MIN_LIMIT_BYTES, SettingsRegistry::HLS_OUTPUT_MAX_TIMES_SOURCE * max(0, $sourceBytes));
    }

    #[\Override]
    public function name(): string
    {
        return 'hls-output';
    }

    #[\Override]
    public function secondsUntilNextTick(): int
    {
        return $this->lastTick === null
            ? 0
            : max(0, (int) ceil(SettingsRegistry::HLS_OUTPUT_CHECK_SECONDS - ($this->clock->now() - $this->lastTick)));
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
        foreach (@FolderListing::scan($root) ?: [] as $entry) {
            $directory = $root . DIRECTORY_SEPARATOR . $entry;
            $lock = $directory . DIRECTORY_SEPARATOR . '.hls.lock';
            if ($entry[0] === '.' || !is_file($lock)) {
                continue;
            }
            $pid = $this->processSupervisor->readPidFromLock($lock);
            if ($pid !== null && $this->processSupervisor->isPidRunning($pid)) {
                $this->stopWhenPastLimit($directory);
            }
        }

        return Result::success('', LogLevel::Debug);
    }

    #[\Override]
    public function shutdown(): void {}

    private function stopWhenPastLimit(string $directory): void
    {
        $limit = (int) @file_get_contents($directory . DIRECTORY_SEPARATOR . self::LIMIT_FILE);
        if ($limit <= 0) {
            $limit = SettingsRegistry::HLS_OUTPUT_MIN_LIMIT_BYTES;
        }
        $held = 0;
        $newest = 0;
        foreach (@FolderListing::scan($directory) ?: [] as $name) {
            $path = $directory . DIRECTORY_SEPARATOR . $name;
            clearstatcache(true, $path);
            if (is_file($path)) {
                $held += (int) @filesize($path);
                $newest = max($newest, (int) @filemtime($path));
            }
        }
        // A finished session keeps its pid until the sweep, and another process can have it since.
        if ($newest < time() - SettingsRegistry::HLS_OUTPUT_QUIET_SECONDS) {
            return;
        }
        $free = $this->freeSpace === null ? @disk_free_space($directory) : ($this->freeSpace)($directory);
        $reason = match (true) {
            $held > $limit => 'it wrote ' . $this->bytes->format($held) . ', more than its ' . $this->bytes->format($limit),
            $free !== false && $free < SettingsRegistry::HLS_MIN_FREE_BYTES => 'the disk it writes to has ' . $this->bytes->format((int) $free) . ' free',
            default => null,
        };
        if ($reason === null) {
            return;
        }
        $this->processSupervisor->cancelSession($directory);
        $this->logger->warning('Stopped a video preview, because ' . $reason . ': ' . LogText::path($directory), LogCategory::forClass(self::class));
    }
}
