<?php

declare(strict_types=1);

namespace App\ImageCache;

use App\Config\AppDataRoot;

/**
 * Lets one request at a time fetch a poster for a page of cards, across every worker.
 *
 * A page of cards asks for dozens of posters, and one a slow source has to be asked for holds its
 * PHP worker for seconds. With two workers, the shipped number, two of them leave none for the
 * pages. It is an advisory `flock()` nobody waits for, and the OS releases it when its holder
 * dies. A lock file that cannot be opened lets every request through, because a slow page is
 * better than one with no posters.
 */
class PosterFetchLane
{
    /** The file name inside the runtime directory. */
    public const string FILE_NAME = AppDataRoot::POSTER_FETCH_LOCK;

    public function __construct(private readonly string $path) {}

    public static function atDefaultPath(): self
    {
        return new self(AppDataRoot::runtimeDir() . '/' . self::FILE_NAME);
    }

    /**
     * Takes the lane, or answers null while another request has it. The caller gives it back with
     * {@see leave()}.
     *
     * @return resource|false|null false when there is no lock file to hold
     */
    public function take(): mixed
    {
        $directory = dirname($this->path);
        if (!is_dir($directory)) {
            @mkdir($directory, 0o775, true);
        }
        $handle = @fopen($this->path, 'c');
        if ($handle === false) {
            return false;
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    /** @param resource|false $handle */
    public function leave(mixed $handle): void
    {
        if ($handle !== false) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
