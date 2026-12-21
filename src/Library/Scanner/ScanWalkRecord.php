<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\AppDataRoot;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\Json;

/**
 * The library path a scan's walk is in, one small file per worker process, so the background
 * runner can name the share a walk waits for.
 *
 * A walk that meets a share whose server stopped waits in a kernel call for as long as the cut
 * lasts and writes nothing. The runner's stall duty names a quiet task's folders from its target
 * paths, and a plain scan has none, so the walk writes the library path it enters here, once a
 * path and not once a folder, and the duty asks that path. A record names the process's start,
 * so a record a dead worker left is never read for a new process that was given its pid.
 */
class ScanWalkRecord
{
    /** The folder under the data root's runtime directory that holds the records. */
    public const string DIRECTORY = AppDataRoot::SCAN_WALKS_FOLDER;

    /** The library path this process last wrote, so a walk of many folders under one writes once. */
    private string $written = '';

    /**
     * @param string $directory Where the records live, under the data root's runtime directory.
     * @param ?\Closure(): ProcessIdentity $self This process, {@see ProcessIdentity::current()} when null.
     */
    public function __construct(
        private readonly string    $directory,
        private readonly ?\Closure $self = null,
    ) {}

    /** Records that this process's walk is now in `$libraryPath`. */
    public function enter(string $libraryPath): void
    {
        if ($libraryPath === '' || $libraryPath === $this->written) {
            return;
        }
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            return;
        }
        $self = $this->self();
        $json = Json::encodeStored(['start' => $self->startMark, 'path' => $libraryPath], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === null || @file_put_contents($this->pathOf($self->pid), $json, LOCK_EX) === false) {
            return;
        }
        $this->written = $libraryPath;
    }

    /** Forgets this process's record, because its walk ended. */
    public function leave(): void
    {
        if ($this->written === '') {
            return;
        }
        $this->written = '';
        $path = $this->pathOf($this->self()->pid);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * The library path the walk of the worker `$pid`, which started at `$startMark`, is in, or
     * null when that worker is walking nothing. A record without a start, or a worker whose start
     * is unknown, is read by its pid alone, because some hosts cannot tell a start.
     */
    public function libraryPathOf(int $pid, string $startMark): ?string
    {
        if ($pid <= 0) {
            return null;
        }
        $contents = @file_get_contents($this->pathOf($pid));
        if (!is_string($contents) || $contents === '') {
            return null;
        }
        $record = Json::decodeStoredArrayOrEmpty($contents);
        $path = is_string($record['path'] ?? null) ? $record['path'] : '';
        $start = is_string($record['start'] ?? null) ? $record['start'] : '';
        if ($path === '' || ($start !== '' && $startMark !== '' && $start !== $startMark)) {
            return null;
        }

        return $path;
    }

    private function self(): ProcessIdentity
    {
        return $this->self === null ? ProcessIdentity::current() : ($this->self)();
    }

    private function pathOf(int $pid): string
    {
        return $this->directory . '/' . $pid . '.json';
    }
}
