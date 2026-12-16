<?php

declare(strict_types=1);

namespace App\MediaServer\NfoReads;

use App\Core\Files\FolderListing;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Logging\LoggerInterface;

/** Makes the {@see NfoReadLedger} of a run, and finds the ones whose runs are over. */
class NfoReadLedgers
{
    private const string EXTENSION = '.ledger';

    /**
     * How long a file must be untouched before it counts as over. A run locks its file a moment after it
     * makes it, and a file system without locks gives none.
     */
    private const int SETTLED_SECONDS = 5;

    public function __construct(
        private readonly string $directory,
        private readonly LoggerInterface $logger,
    ) {}

    /** A new ledger, or null when none can be kept. The run then asks no server, and says so. */
    public function start(): ?NfoReadLedger
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o775, true) && !is_dir($this->directory)) {
            return $this->refused('the folder cannot be made');
        }
        $path = $this->directory . '/' . (int) getmypid() . '-' . bin2hex(random_bytes(8)) . self::EXTENSION;
        // A program the run starts must not hold the lock on after it, so the handle closes there.
        $handle = @fopen($path, 'x+e');
        if ($handle === false) {
            return $this->refused('the file cannot be made');
        }
        if (!@flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            @unlink($path);

            return $this->refused('the file cannot be locked');
        }

        return new NfoReadLedger($handle, $path);
    }

    /**
     * The ledgers no process holds, locked by this one, oldest first.
     *
     * @return list<NfoReadLedger>
     */
    public function over(): array
    {
        $found = [];
        // Listed by name, because a pattern would read a bracket in the data root's path.
        foreach (@FolderListing::scan($this->directory) ?: [] as $name) {
            if (!str_ends_with($name, self::EXTENSION)) {
                continue;
            }
            $path = $this->directory . '/' . $name;
            clearstatcache(true, $path);
            $touched = @filemtime($path);
            if ($touched !== false && time() - $touched >= self::SETTLED_SECONDS) {
                $found[$path] = $touched;
            }
        }
        asort($found);
        $ledgers = [];
        foreach (array_keys($found) as $path) {
            $handle = @fopen((string) $path, 'r+e');
            if ($handle === false) {
                continue;
            }
            if (!@flock($handle, LOCK_EX | LOCK_NB)) {
                fclose($handle);
                continue;
            }
            $ledgers[] = new NfoReadLedger($handle, (string) $path);
        }

        return $ledgers;
    }

    private function refused(string $reason): null
    {
        $this->logger->warning('No media server is asked to read the NFO files of this run, because ' . $reason . ': ' . LogText::path($this->directory), LogCategory::forClass(self::class));

        return null;
    }
}
