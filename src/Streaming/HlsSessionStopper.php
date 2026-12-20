<?php

declare(strict_types=1);

namespace App\Streaming;

use App\Config\Config;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;

/**
 * Ends HLS sessions: one session when its player closes, every session at Stop All, and every
 * session of one file when that file is about to go away.
 *
 * Ending a session stops its ffmpeg and deletes its segments and playlists, but keeps the
 * cancellation marker and the lock, so a segment request that arrives after the end is
 * answered "canceled" rather than starting the conversion again. {@see HlsIdleSessionDuty}
 * removes the emptied folder five minutes after a player last asked for it.
 *
 * A staged output is the file that goes away: Accept moves it into the library and Reject
 * deletes it, so {@see stopSubjects()} ends its conversions first, and no session of an output
 * outlives it or holds it open while it moves. A library video that a task moves, renames, replaces,
 * or takes to the trash is the other one, and {@see freeForReplacement()} ends its conversions on
 * Windows alone.
 */
class HlsSessionStopper
{
    public function __construct(
        private readonly Config               $config,
        private readonly HlsProcessSupervisor $processSupervisor,
        private readonly ?HostPlatform        $host = null,
    ) {}

    /**
     * Ends the conversions that read a file which is about to move, or every file inside a folder
     * which is. Windows refuses to move a file while ffmpeg reads it, so a video that plays in
     * Tabularr's own player, as the one in step 2 of Edit Subtitles does, could not be renamed,
     * replaced, or taken to the trash. Every other system moves the file, and the player goes on
     * with the bytes it opened, so nothing is ended there.
     *
     * {@see \App\Core\Files\FileTransfer} asks for it through {@see TabularrFileReaders} right
     * before the move itself, so a run that is refused, that skips the file, or that only shows what
     * it would do ends nothing.
     */
    public function freeForReplacement(string $path): void
    {
        if (!($this->host ?? HostPlatform::current())->isWindows()) {
            return;
        }
        foreach ($this->sessionDirs() as $sessionDir) {
            $read = (string) @file_get_contents($sessionDir . DIRECTORY_SEPARATOR . HlsSessionManager::SOURCE_PATH_FILE);
            if ($read !== '' && PathNormalizer::isAncestorOrEqualOnDisk($path, $read)) {
                $this->stop($sessionDir);
            }
        }
    }

    /** Ends one session and deletes its files, and says whether a running ffmpeg was stopped. */
    public function stop(string $sessionDir): bool
    {
        $stopped = $this->end($sessionDir);
        $this->deleteSessionFiles($sessionDir);

        return $stopped;
    }

    /**
     * Ends one session and leaves its files, for a caller that deletes them with
     * {@see deleteSessionFiles()} once it has answered, because the segments of a film of 60 Mbit/s
     * fill 2 GB, which took 80 to 110 ms to delete on a lab guest. Says whether a running ffmpeg
     * was stopped.
     */
    public function end(string $sessionDir): bool
    {
        return $this->processSupervisor->cancelSession($sessionDir);
    }

    /** Ends every session, and says how many running ffmpeg processes were stopped. */
    public function stopAll(): int
    {
        $killed = 0;
        foreach ($this->sessionDirs() as $sessionDir) {
            if ($this->stop($sessionDir)) {
                $killed++;
            }
        }

        return $killed;
    }

    /**
     * Ends every session of these files, named by their {@see HlsSubject} keys, and says how
     * many sessions it ended.
     *
     * @param list<string> $subjectKeys
     */
    public function stopSubjects(array $subjectKeys): int
    {
        if ($subjectKeys === []) {
            return 0;
        }
        $ended = 0;
        foreach ($this->sessionDirs() as $sessionDir) {
            $name = basename($sessionDir);
            foreach ($subjectKeys as $key) {
                if (str_starts_with($name, $key . '_')) {
                    $this->stop($sessionDir);
                    $ended++;
                    break;
                }
            }
        }

        return $ended;
    }

    /**
     * The session folders under the HLS root. A folder of another name is one a person may use,
     * so it is never listed.
     *
     * @return list<string>
     */
    private function sessionDirs(): array
    {
        $dirs = [];
        foreach ((array) glob(HlsRoot::path($this->config) . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) as $dir) {
            $dir = Cast::toString($dir);
            if ($dir !== '' && HlsSessionManager::isSessionName(basename($dir))) {
                $dirs[] = $dir;
            }
        }

        return $dirs;
    }

    /** Deletes a session's segments and playlists, keeping its cancellation marker and its lock. */
    public function deleteSessionFiles(string $sessionDir): void
    {
        foreach ((array) glob($sessionDir . DIRECTORY_SEPARATOR . '*') as $path) {
            $path = Cast::toString($path);
            if (!is_file($path)
                || basename($path) === HlsProcessSupervisor::CANCELLATION_FILE
                || basename($path) === '.hls.lock') {
                continue;
            }
            @unlink($path);
        }
        foreach ([HlsSessionManager::LAYOUT_FILE, HlsSessionManager::DURATION_FILE, HlsOutputDuty::LIMIT_FILE, HlsSessionManager::RUN_LIST_FILE, HlsSessionManager::RESTART_FILE, HlsSessionManager::SERVED_PLAYLIST_FILE, HlsSessionManager::SOURCE_FILE, HlsSessionManager::SOURCE_PATH_FILE, HlsSessionManager::SOURCE_STAMP_FILE] as $dotFile) {
            @unlink($sessionDir . DIRECTORY_SEPARATOR . $dotFile);
        }
    }
}
