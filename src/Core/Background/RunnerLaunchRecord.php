<?php

declare(strict_types=1);

namespace App\Core\Background;

use App\Config\AppDataRoot;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * The last launch of a background runner, kept in a file under the runtime directory.
 *
 * A launched runner takes the lease over only after it has booted, and until then the lease names
 * the process that launched it. This file names the runner itself, so every web worker can tell a
 * runner that is still starting from one that ended before it took the lease over. Only the
 * process that won the lease for a launch writes it, and a reader compares its token with the
 * lease's, so a file left by an earlier launch says nothing. Each launch takes the place of the last
 * one whole, so a full disk, or a process that ends while it writes, leaves no half of one. A file
 * that cannot be written or read is no launch, and {@see BackgroundSupervisor} then judges the lease
 * by its holder and its heartbeat alone.
 */
class RunnerLaunchRecord
{
    /** The file name under the runtime directory. */
    public const string FILE_NAME = AppDataRoot::RUNNER_LAUNCH;

    /** How much of the end of the runner's log is read for the reason a start failed. */
    private const int LOG_TAIL_BYTES = 16384;

    /** The longest reason that is quoted, in characters. */
    private const int REASON_LENGTH = 300;

    /**
     * @param ?string $path The file, {@see FILE_NAME} under the runtime directory by default.
     * @param ?string $logPath The runner's log, {@see BackgroundLauncher::logFile()} by default.
     */
    public function __construct(
        private readonly ?string $path = null,
        private readonly ?string $logPath = null,
    ) {}

    /** The last launch, or null when none is recorded. */
    public function read(): ?RunnerLaunch
    {
        $raw = @file_get_contents($this->path());
        if ($raw === false) {
            return null;
        }
        $fields = Json::decodeObjectOrEmpty($raw);
        $token = Cast::toString($fields['lease_token'] ?? '');
        $clock = $fields['started_clock'] ?? null;
        if ($token === '' || !is_int($clock) && !is_float($clock)) {
            return null;
        }

        return new RunnerLaunch(
            leaseToken  : $token,
            launcherPid : Cast::toInt($fields['launcher_pid'] ?? 0, 0),
            pid         : Cast::toInt($fields['pid'] ?? 0, 0),
            startMark   : Cast::toString($fields['start_mark'] ?? ''),
            startedClock: (float) $clock,
            startedAt   : Cast::toInt($fields['started_at'] ?? 0, 0),
            failedStarts: Cast::toInt($fields['failed_starts'] ?? 0, 0),
            spawnError  : Cast::toString($fields['spawn_error'] ?? ''),
            logOffset   : Cast::toInt($fields['log_offset'] ?? 0, 0),
        );
    }

    /** Records the launch in place of the one before. It is best effort, as the class docblock says. */
    public function write(RunnerLaunch $launch): void
    {
        $encoded = Json::encodeValue([
            'lease_token'   => $launch->leaseToken,
            'launcher_pid'  => $launch->launcherPid,
            'pid'           => $launch->pid,
            'start_mark'    => $launch->startMark,
            'started_clock' => $launch->startedClock,
            'started_at'    => $launch->startedAt,
            'failed_starts' => $launch->failedStarts,
            'spawn_error'   => $launch->spawnError,
            'log_offset'    => $launch->logOffset,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        if ($encoded === null) {
            return;
        }
        $path = $this->path();
        if (!is_dir(dirname($path))) {
            @mkdir(dirname($path), 0775, true);
        }
        $temporary = $path . '.' . getmypid() . '.tmp';
        if (@file_put_contents($temporary, $encoded) === strlen($encoded) && @rename($temporary, $path)) {
            return;
        }
        @unlink($temporary);
        // Some Windows folders refuse a rename, so the file is then written where it is. A reader
        // that meets half of it reads no launch and asks again a minute later.
        @file_put_contents($path, $encoded, LOCK_EX);
    }

    /** The size of the runner's log now, 0 when there is none. */
    public function logSize(): int
    {
        $path = $this->logPath();
        clearstatcache(true, $path);
        $size = @filesize($path);

        return $size === false ? 0 : $size;
    }

    /**
     * Why the launched runner ended, as it wrote it to its log, or '' when it wrote nothing. PHP
     * writes a fatal error there when the process ends before Tabularr's own log is open. The
     * first line that names an error is the reason, because a stack trace follows it.
     */
    public function reasonFor(RunnerLaunch $launch): string
    {
        if ($launch->spawnError !== '') {
            return self::shortened($launch->spawnError);
        }
        $size = $this->logSize();
        // A log that was capped or replaced since is shorter than it was, so all of it is new.
        $from = max($size < $launch->logOffset ? 0 : $launch->logOffset, $size - self::LOG_TAIL_BYTES);
        $written = $size > $from ? @file_get_contents($this->logPath(), false, null, $from) : '';
        $lines = array_values(array_filter(
            array_map(trim(...), explode("\n", $written === false ? '' : $written)),
            static fn(string $line): bool => $line !== '',
        ));
        if ($lines === []) {
            return '';
        }
        foreach ($lines as $line) {
            if (preg_match('/\b(fatal|parse) error\b|\buncaught\b/i', $line) === 1) {
                return self::shortened($line);
            }
        }

        return self::shortened($lines[count($lines) - 1]);
    }

    private static function shortened(string $reason): string
    {
        return mb_strlen($reason) > self::REASON_LENGTH ? mb_substr($reason, 0, self::REASON_LENGTH - 1) . '…' : $reason;
    }

    private function path(): string
    {
        return $this->path ?? AppDataRoot::runtimeDir() . '/' . self::FILE_NAME;
    }

    private function logPath(): string
    {
        return $this->logPath ?? BackgroundLauncher::logFile();
    }
}
