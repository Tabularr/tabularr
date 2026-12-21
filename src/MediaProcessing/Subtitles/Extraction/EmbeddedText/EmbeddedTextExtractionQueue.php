<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Models\Result;

/**
 * Serializes queue admission and reserves a bounded pool of detached extraction workers.
 *
 * A request is a file in the cache root named after its entry. A request a person waits on, from
 * Edit Subtitles or the New Subtitles page, is a `.queued-` file, and one Read New Subtitles made in
 * the background is a `.background-` file. A worker drains a person's requests first, oldest
 * first, and the background ones only when its caller says no library scan runs, so a scan reads
 * its drives alone, as it does while Read New Subtitles itself waits for it. A background request
 * stays queued through the scan, and the next run of Read New Subtitles asks for it again.
 */
final class EmbeddedTextExtractionQueue
{
    private const string QUEUED = '.queued-';
    private const string BACKGROUND = '.background-';

    public function __construct(private readonly EmbeddedTextStore $store) {}

    /**
     * A reserved worker number, or null when existing workers will drain the queue.
     *
     * A background request for a video a person already waits on changes nothing, and a person's
     * request for a video queued in the background takes its place, so the person never waits
     * for a scan.
     *
     * @return Result<?int>
     */
    public function enqueue(EmbeddedTextKey $key, bool $background = false): Result
    {
        $mutex = $this->mutex();
        if ($mutex === null) {
            return Result::fileSystemFailure('Cannot lock the subtitle extraction queue.');
        }
        try {
            $foreground = $this->requestPath(self::QUEUED, $key);
            if ($background && is_file($foreground)) {
                $written = true;
            } else {
                $written = @file_put_contents($background ? $this->requestPath(self::BACKGROUND, $key) : $foreground, '') !== false;
                if ($written && !$background) {
                    @unlink($this->requestPath(self::BACKGROUND, $key));
                }
            }
            if (!$written) {
                return Result::fileSystemFailure('Cannot queue subtitle extraction.');
            }
            for ($slot = 0; $slot < SettingsRegistry::EMBEDDED_TEXT_MAX_WORKERS; $slot++) {
                $handle = @fopen($this->slotPath($slot), 'c+');
                if ($handle === false) {
                    continue;
                }
                $free = flock($handle, LOCK_EX | LOCK_NB);
                if (!$free) {
                    fclose($handle);
                    continue;
                }
                $reserved = @filemtime($this->reservationPath($slot));
                if ($reserved !== false && time() - $reserved < SettingsRegistry::EMBEDDED_TEXT_START_GRACE_SECONDS) {
                    flock($handle, LOCK_UN);
                    fclose($handle);
                    continue;
                }
                $written = @file_put_contents($this->reservationPath($slot), $key->directoryName());
                flock($handle, LOCK_UN);
                fclose($handle);
                if ($written === false) {
                    return Result::fileSystemFailure('Cannot reserve a subtitle worker.');
                }
                return Result::successWithNullableInt($slot);
            }
            return Result::successWithNullableInt(null);
        } finally {
            flock($mutex, LOCK_UN);
            fclose($mutex);
        }
    }

    /** Whether a queued request is waiting for an existing worker. */
    public function isQueued(EmbeddedTextKey $key): bool
    {
        if (!is_file($this->requestPath(self::QUEUED, $key)) && !is_file($this->requestPath(self::BACKGROUND, $key))) {
            return false;
        }
        for ($slot = 0; $slot < SettingsRegistry::EMBEDDED_TEXT_MAX_WORKERS; $slot++) {
            $reserved = @filemtime($this->reservationPath($slot));
            if ($reserved !== false && time() - $reserved < SettingsRegistry::EMBEDDED_TEXT_START_GRACE_SECONDS) {
                return true;
            }
            $handle = @fopen($this->slotPath($slot), 'c+');
            if ($handle === false) {
                continue;
            }
            $free = flock($handle, LOCK_EX | LOCK_NB);
            if ($free) {
                flock($handle, LOCK_UN);
            }
            fclose($handle);
            if (!$free) {
                return true;
            }
        }
        return false;
    }

    /** Drops a failed launch reservation without touching another worker's queued request. */
    public function cancelStart(EmbeddedTextKey $key, int $slot): void
    {
        $mutex = $this->mutex();
        if ($mutex === null) {
            return;
        }
        try {
            if (@file_get_contents($this->reservationPath($slot)) === $key->directoryName()) {
                @unlink($this->reservationPath($slot));
            }
            @unlink($this->requestPath(self::QUEUED, $key));
            @unlink($this->requestPath(self::BACKGROUND, $key));
        } finally {
            flock($mutex, LOCK_UN);
            fclose($mutex);
        }
    }

    /** @return resource|null */
    public function claim(int $slot)
    {
        if ($slot < 0 || $slot >= SettingsRegistry::EMBEDDED_TEXT_MAX_WORKERS) {
            return null;
        }
        $handle = @fopen($this->slotPath($slot), 'c+');
        if ($handle === false) {
            return null;
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return null;
        }
        return $handle;
    }

    /**
     * The next entry this worker extracts: a person's oldest request, else the oldest background
     * request when `$background` says none waits for a library scan. A worker with nothing left
     * to take is released under the admission mutex to avoid stranding a racing enqueue.
     *
     * @param resource $handle
     */
    public function next(int $slot, $handle, bool $background = true): ?string
    {
        $mutex = $this->mutex();
        if ($mutex === null) {
            $this->release($slot, $handle);
            return null;
        }
        try {
            foreach ($background ? [self::QUEUED, self::BACKGROUND] : [self::QUEUED] as $prefix) {
                $name = $this->takeOldest($prefix);
                if ($name !== null) {
                    return $name;
                }
            }
            @unlink($this->reservationPath($slot));
            flock($handle, LOCK_UN);
            fclose($handle);
            return null;
        } finally {
            flock($mutex, LOCK_UN);
            fclose($mutex);
        }
    }

    /** @param resource $handle */
    public function release(int $slot, $handle): void
    {
        $mutex = $this->mutex();
        @unlink($this->reservationPath($slot));
        if (is_resource($handle)) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
        if ($mutex !== null) {
            flock($mutex, LOCK_UN);
            fclose($mutex);
        }
    }

    /** Returns the admission lock after ensuring the queue directory exists.
     * @return resource|null
     */
    private function mutex()
    {
        $root = $this->store->root();
        if (!is_dir($root) && !@mkdir($root, 0o775, true) && !is_dir($root)) {
            return null;
        }
        $handle = @fopen($root . '/' . AppDataRoot::EMBEDDED_TEXT_QUEUE_LOCK, 'c+');
        if ($handle === false) {
            return null;
        }
        if (!flock($handle, LOCK_EX)) {
            fclose($handle);
            return null;
        }
        return $handle;
    }

    /** Takes the oldest valid request of this kind off the queue and answers its entry name. */
    private function takeOldest(string $prefix): ?string
    {
        $queued = glob($this->store->root() . '/' . $prefix . '*') ?: [];
        usort($queued, static fn(string $a, string $b): int => (@filemtime($a) ?: 0) <=> (@filemtime($b) ?: 0) ?: $a <=> $b);
        foreach ($queued as $path) {
            $name = substr(basename($path), strlen($prefix));
            if (EmbeddedTextKey::fromDirectoryName($name) !== null && @unlink($path)) {
                if ($prefix === self::QUEUED) {
                    @unlink($this->store->root() . '/' . self::BACKGROUND . $name);
                }

                return $name;
            }
        }

        return null;
    }

    private function requestPath(string $prefix, EmbeddedTextKey $key): string
    {
        return $this->store->root() . '/' . $prefix . $key->directoryName();
    }

    private function slotPath(int $slot): string
    {
        return $this->store->root() . '/' . AppDataRoot::name(AppDataRoot::EMBEDDED_TEXT_WORKER_LOCK, $slot);
    }
    private function reservationPath(int $slot): string
    {
        return $this->store->root() . '/' . AppDataRoot::name(AppDataRoot::EMBEDDED_TEXT_WORKER_RESERVED, $slot);
    }
}
