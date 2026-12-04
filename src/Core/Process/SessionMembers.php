<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\Files\FolderListing;
use App\Core\Platform\HostPlatform;

/**
 * The processes of one POSIX session, so stopping a task worker reaches the children that
 * left its process group.
 *
 * A task worker leads its own session. GNU `timeout` and a Mac's {@see PosixTimeout} watchdog
 * leave the worker's process group, so a signal to that group misses them, while every process
 * the worker started keeps the worker's session, even once the worker is gone and they are
 * reparented. Linux reads the session from `/proc`. macOS has no `/proc`, and its `ps` prints 0
 * for the session, measured on macOS 27, so there the process list comes from `ps` and each
 * session from `getsid()`, which answers for a process in another session.
 * Any other host without `/proc` answers with no members.
 */
final class SessionMembers
{
    private readonly HostPlatform $platform;

    /** @var \Closure(): ?list<int> */
    private readonly \Closure $processIds;

    /** @var \Closure(int): ?int */
    private readonly \Closure $sessionOfPid;

    /**
     * @param ?\Closure(): ?list<int> $processIds Every pid on a Mac, or null when `ps` failed.
     * @param ?\Closure(int): ?int $sessionOfPid A pid's session on a Mac, or null when it is gone.
     */
    public function __construct(
        private readonly string $procRoot = '/proc',
        ?HostPlatform $platform = null,
        ?\Closure $processIds = null,
        ?\Closure $sessionOfPid = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
        $this->processIds = $processIds ?? self::psProcessIds(...);
        $this->sessionOfPid = $sessionOfPid ?? self::getsid(...);
    }

    /**
     * Every process whose session id is `$sessionId`, the calling process excepted.
     *
     * @return list<int>
     */
    public function of(int $sessionId): array
    {
        if ($sessionId < 2) {
            return [];
        }
        if ($this->platform === HostPlatform::MacOs) {
            return $this->ofOnMacOs($sessionId);
        }
        $entries = @FolderListing::scan($this->procRoot);
        if ($entries === false) {
            return [];
        }

        $members = [];
        foreach ($entries as $entry) {
            if (!ctype_digit($entry) || (int) $entry === getmypid()) {
                continue;
            }
            if ($this->sessionOf($this->procRoot . '/' . $entry . '/stat') === $sessionId) {
                $members[] = (int) $entry;
            }
        }

        return $members;
    }

    /** @return list<int> */
    private function ofOnMacOs(int $sessionId): array
    {
        $members = [];
        foreach (($this->processIds)() ?? [] as $pid) {
            if ($pid !== getmypid() && ($this->sessionOfPid)($pid) === $sessionId) {
                $members[] = $pid;
            }
        }

        return $members;
    }

    /**
     * The session id in one `/proc/<pid>/stat`, or null when the process is gone. The command
     * name sits in parentheses and may hold spaces, so the fields are read after the last one.
     */
    private function sessionOf(string $statPath): ?int
    {
        $stat = @file_get_contents($statPath);
        if ($stat === false) {
            return null;
        }
        $close = strrpos($stat, ')');
        if ($close === false) {
            return null;
        }
        // state, ppid, pgrp, session
        $fields = explode(' ', trim(substr($stat, $close + 1)));

        return isset($fields[3]) && ctype_digit($fields[3]) ? (int) $fields[3] : null;
    }

    /** @return ?list<int> */
    private static function psProcessIds(): ?array
    {
        $lines = [];
        $exitCode = 1;
        @exec('ps -ax -o pid=', $lines, $exitCode);
        if ($exitCode !== 0) {
            return null;
        }

        $pids = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if (ctype_digit($line)) {
                $pids[] = (int) $line;
            }
        }

        return $pids;
    }

    private static function getsid(int $pid): ?int
    {
        if (!function_exists('posix_getsid')) {
            return null;
        }
        $session = @posix_getsid($pid);

        return is_int($session) ? $session : null;
    }
}
