<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Config\AppDataRoot;

/**
 * Lets one request at a time count a folder view that has no kept count, so the other web
 * worker waits for that count rather than counting the same files again.
 *
 * The browser asks for a view's first two pages at once, and each web worker takes one. With no
 * kept count both used to count the whole view: on the live server on 2026-12-03, three times
 * after a library change, both workers spent 0.8 to 2.2 s each counting the same 1,076,066 files.
 * The request that waits reads the count the other one stored as soon as it gets the lock.
 *
 * It is an advisory `flock()` on one of {@see self::STRIPES} files in the runtime directory, which
 * the view's count key picks, so the files stay few however many views are counted. Two views
 * that share a file wait for each other once, and the later one then counts its own view. The OS
 * releases a lock whose holder died. A lock file that cannot be opened runs the count unlocked,
 * because counting twice is the only cost.
 *
 * The lock is never taken again while held: the count it guards runs SQL alone.
 */
class FolderCountLock
{
    /** How many lock files the count keys share. */
    public const int STRIPES = 16;

    public function __construct(private readonly string $directory) {}

    public static function atDefaultPath(): self
    {
        return new self(AppDataRoot::runtimeDir());
    }

    /**
     * Runs `$work` while holding the lock of `$countKey`, after waiting for any other holder,
     * and returns what it returns.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public function run(string $countKey, \Closure $work): mixed
    {
        if (!is_dir($this->directory)) {
            @mkdir($this->directory, 0o775, true);
        }
        $stripe = hexdec(substr(hash('sha256', $countKey), 0, 4)) % self::STRIPES;
        $handle = @fopen($this->directory . '/folder-count-' . $stripe . '.lock', 'c');
        if ($handle === false) {
            return $work();
        }

        try {
            flock($handle, LOCK_EX);
            return $work();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
