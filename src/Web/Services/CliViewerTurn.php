<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\AppDataRoot;

/**
 * Lets one Show CLI Output read run at a time, because each holds one of the server's few workers
 * for as long as its tool may take.
 *
 * It is an advisory `flock()` on a file in the runtime directory, and the OS releases it when the
 * holder dies. A lock file that cannot be opened lets the read run.
 */
class CliViewerTurn
{
    /** The file name inside the runtime directory. */
    public const string FILE_NAME = AppDataRoot::CLI_VIEWER_LOCK;

    /** @var resource|null Held while this process has the turn. */
    private $handle = null;

    public function __construct(private readonly string $path) {}

    public static function atDefaultPath(): self
    {
        return new self(AppDataRoot::runtimeDir() . '/' . self::FILE_NAME);
    }

    /** Takes the turn without waiting, and returns whether this caller may read. */
    public function take(): bool
    {
        $handle = @fopen($this->path, 'c');
        if ($handle === false) {
            return true;
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return false;
        }
        $this->handle = $handle;

        return true;
    }

    public function release(): void
    {
        if ($this->handle === null) {
            return;
        }
        flock($this->handle, LOCK_UN);
        fclose($this->handle);
        $this->handle = null;
    }
}
