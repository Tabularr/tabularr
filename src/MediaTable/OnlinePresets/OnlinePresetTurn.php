<?php

declare(strict_types=1);

namespace App\MediaTable\OnlinePresets;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use Closure;

/**
 * Lets one request at a time ask the preset website, because each holds one of the server's few workers for
 * as long as the website takes.
 *
 * It is an advisory `flock()` on a file in the runtime directory, and the OS releases it when the holder
 * dies. A lock file that cannot be opened lets every request ask.
 */
final readonly class OnlinePresetTurn
{
    /** The file name inside the runtime directory. */
    public const string FILE_NAME = AppDataRoot::ONLINE_PRESETS_LOCK;

    public function __construct(private string $path) {}

    public static function atDefaultPath(): self
    {
        return new self(AppDataRoot::runtimeDir() . '/' . self::FILE_NAME);
    }

    /**
     * What the closure answers, or null when another request has the turn and keeps it for longer than a
     * website that answers takes.
     *
     * @template T
     * @param Closure(): T $ask
     * @return T|null
     */
    public function hold(Closure $ask): mixed
    {
        $handle = $this->path === '' ? false : @fopen($this->path, 'c');
        if ($handle === false) {
            return $ask();
        }
        $deadline = hrtime(true) + SettingsRegistry::ONLINE_PRESETS_TURN_WAIT_MILLISECONDS * 1_000_000;
        while (!flock($handle, LOCK_EX | LOCK_NB)) {
            if (hrtime(true) >= $deadline) {
                fclose($handle);

                return null;
            }
            usleep(SettingsRegistry::ONLINE_PRESETS_TURN_POLL_MILLISECONDS * 1_000);
        }
        try {
            return $ask();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
