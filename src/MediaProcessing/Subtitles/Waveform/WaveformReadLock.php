<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Waveform;

use App\Config\AppDataRoot;
use App\Core\Files\PrivateDataFile;

/**
 * Keeps two requests from reading the sound of the same audio track of a video at once.
 *
 * A read holds an exclusive `flock()` on a file of its media file and track in the runtime
 * directory, so a second page that asks for the same waveform while it is read joins that read,
 * as {@see WaveformReadRequests} records, rather than run FFmpeg over the whole video a second
 * time. The system releases the lock when its holder dies. A lock file that cannot be opened lets
 * the read run unheld, because a permissions problem in the runtime directory is no reason to draw
 * no waveform.
 */
final readonly class WaveformReadLock
{
    /** The folder of the lock files inside the runtime directory. */
    public const string FOLDER = AppDataRoot::WAVEFORM_LOCKS_FOLDER;

    /** @param string|null $runtimeDir the runtime directory, or null for the data root's own */
    public function __construct(private ?string $runtimeDir = null) {}

    /**
     * Runs `$work` when no other read of this audio track of the media file runs, and answers
     * null without running it when one does.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T|null
     */
    public function ifFree(int $mediaFileId, int $audioStream, \Closure $work): mixed
    {
        $handle = $this->open($mediaFileId . '-' . $audioStream);
        if ($handle === null) {
            return $work();
        }

        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                return null;
            }

            return $work();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @return resource|null */
    private function open(string $name)
    {
        $directory = rtrim($this->runtimeDir ?? AppDataRoot::runtimeDir(), '/\\') . '/' . self::FOLDER;
        if (!is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }
        $path = $directory . '/' . $name . '.lock';
        (new PrivateDataFile())->createEmpty($path);
        $handle = @fopen($path, 'ce');

        return $handle === false ? null : $handle;
    }
}
