<?php

declare(strict_types=1);

namespace Tests\Support\Files;

/**
 * Makes a file that opens and whose read fails, as a locked range or a bad sector does: a range
 * lock on Windows, and a folder elsewhere, which opens and answers a read with an error. Both
 * raise PHP's notice. {@see letReadsThrough()} ends it and the test's tearDown calls it.
 */
trait FailsReads
{
    /** @var list<resource> The handles that hold a lock. */
    private array $readLocks = [];

    /** @var list<string> The folders that stand for a file. */
    private array $readFolders = [];

    private function failReads(string $path, string $contents = 'locked'): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            if (is_file($path)) {
                unlink($path);
            }
            mkdir($path);
            $this->readFolders[] = $path;

            return;
        }
        file_put_contents($path, $contents);
        $lock = fopen($path, 'r+b');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_EX));
        $this->readLocks[] = $lock;
    }

    private function letReadsThrough(): void
    {
        foreach ($this->readLocks as $lock) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        foreach ($this->readFolders as $folder) {
            @rmdir($folder);
        }
        $this->readLocks = $this->readFolders = [];
    }
}
