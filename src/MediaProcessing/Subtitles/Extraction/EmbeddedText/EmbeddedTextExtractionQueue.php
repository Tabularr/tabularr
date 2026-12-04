<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use App\Config\SettingsRegistry;
use App\Core\Models\Result;

/** Serializes queue admission and reserves a bounded pool of detached extraction workers. */
final class EmbeddedTextExtractionQueue
{
    public function __construct(private readonly EmbeddedTextStore $store) {}

    /** A reserved worker number, or null when existing workers will drain the queue.
     * @return Result<?int>
     */
    public function enqueue(EmbeddedTextKey $key): Result
    {
        $mutex = $this->mutex();
        if ($mutex === null) {
            return Result::fileSystemFailure('Cannot lock the subtitle extraction queue.');
        }
        try {
            if (@file_put_contents($this->store->root() . '/.queued-' . $key->directoryName(), '') === false) {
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
        if (!is_file($this->store->root() . '/.queued-' . $key->directoryName())) {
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
            @unlink($this->store->root() . '/.queued-' . $key->directoryName());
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

    /** Releases an empty worker under the admission mutex to avoid stranding a racing enqueue.
     * @param resource $handle
     */
    public function next(int $slot, $handle): ?string
    {
        $mutex = $this->mutex();
        if ($mutex === null) {
            $this->release($slot, $handle);
            return null;
        }
        try {
            $queued = glob($this->store->root() . '/.queued-*') ?: [];
            usort($queued, static fn(string $a, string $b): int => (@filemtime($a) ?: 0) <=> (@filemtime($b) ?: 0) ?: $a <=> $b);
            foreach ($queued as $path) {
                $name = substr(basename($path), strlen('.queued-'));
                if (EmbeddedTextKey::fromDirectoryName($name) !== null && @unlink($path)) {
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
        $handle = @fopen($root . '/.queue-lock', 'c+');
        if ($handle === false) {
            return null;
        }
        if (!flock($handle, LOCK_EX)) {
            fclose($handle);
            return null;
        }
        return $handle;
    }

    private function slotPath(int $slot): string
    {
        return $this->store->root() . '/.worker-' . $slot . '.lock';
    }
    private function reservationPath(int $slot): string
    {
        return $this->store->root() . '/.worker-' . $slot . '.reserved';
    }
}
