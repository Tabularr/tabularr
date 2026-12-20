<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory\PutBack;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;

/** Makes the {@see WatchPutBackLedger} of a run, and finds the ones nobody works with. */
class WatchPutBackLedgers
{
    private const string EXTENSION = '.ledger';

    /**
     * How long a ledger must be untouched before it counts as free, because a file system without
     * locks gives none.
     */
    private const int SETTLED_SECONDS = 5;

    /**
     * @param (\Closure(): list<string>)|null $unfinished The paths of the files that a stopped run left in the middle of a trade of names.
     */
    public function __construct(
        private readonly string $directory,
        private readonly LoggerInterface $logger,
        private readonly ?\Closure $unfinished = null,
    ) {}

    /** A new ledger, or null when none can be kept. */
    public function start(): ?WatchPutBackLedger
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o775, true) && !is_dir($this->directory)) {
            return $this->refused('the folder cannot be made');
        }
        $path = $this->directory . '/' . (int) getmypid() . '-' . bin2hex(random_bytes(8)) . self::EXTENSION;
        $lock = self::lock($path);
        if ($lock === null) {
            return $this->refused('the file cannot be locked');
        }
        $handle = @fopen($path, 'x+e');
        if ($handle === false) {
            fclose($lock);
            @unlink($path . WatchPutBackLedger::LOCK);

            return $this->refused('the file cannot be made');
        }

        return new WatchPutBackLedger($handle, $lock, $path);
    }

    /** Whether any ledger is there that nobody has touched for a moment. It opens none. */
    public function anyWaiting(): bool
    {
        return array_any($this->paths(), static function (string $path): bool {
            clearstatcache(true, $path);
            $touched = @filemtime($path);

            return $touched !== false && time() - $touched >= self::SETTLED_SECONDS;
        });
    }

    /**
     * The ledgers no process holds, locked by this one. A title whose files a stopped run left in the
     * middle of a trade of names waits until each has its name, because a media server lists them only
     * then, and a put back that waits for a server gives up after a few tries.
     *
     * @return list<WatchPutBackLedger>
     */
    public function waiting(): array
    {
        $ledgers = [];
        $unfinished = null;
        foreach ($this->paths() as $path) {
            clearstatcache(true, $path);
            $touched = @filemtime($path);
            $ledger = $touched === false || time() - $touched < self::SETTLED_SECONDS ? null : $this->open($path);
            if ($ledger === null) {
                continue;
            }
            $unfinished ??= $this->unfinished === null ? [] : ($this->unfinished)();
            if (array_any($ledger->contents()->titlePaths, static fn(string $titlePath): bool => array_any($unfinished, static fn(string $file): bool => PathNormalizer::isDescendantOrSelf($file, $titlePath)))) {
                $ledger->release();
                continue;
            }
            $ledgers[] = $ledger;
        }

        return $ledgers;
    }

    /**
     * The ledgers that owe one of these title folders, locked by this process, and the folders another
     * process works with.
     *
     * @param list<string> $titlePaths
     * @return array{free: list<WatchPutBackLedger>, busy: list<string>}
     */
    public function touching(array $titlePaths): array
    {
        $free = [];
        $busy = [];
        foreach ($this->paths() as $path) {
            $ledger = $this->open($path);
            if ($ledger === null) {
                $busy = [...$busy, ...self::named($path, $titlePaths)];
                continue;
            }
            if (array_intersect($ledger->contents()->titlePaths, $titlePaths) === []) {
                $ledger->release();
                continue;
            }
            $free[] = $ledger;
        }

        return ['free' => $free, 'busy' => array_values(array_unique($busy))];
    }

    /**
     * The title folders a ledger another process holds names. One that cannot be read may name them
     * all, and one that has gone names none.
     *
     * @param list<string> $titlePaths
     * @return list<string>
     */
    private static function named(string $path, array $titlePaths): array
    {
        $contents = @file_get_contents($path);
        if ($contents === false) {
            clearstatcache(true, $path);

            return is_file($path) ? $titlePaths : [];
        }

        return array_values(array_filter($titlePaths, static fn(string $titlePath): bool => str_contains($contents, (string) Json::encodeStored($titlePath))));
    }

    private function open(string $path): ?WatchPutBackLedger
    {
        $lock = self::lock($path);
        if ($lock === null) {
            return null;
        }
        $handle = @fopen($path, 'r+e');
        if ($handle === false) {
            // It was finished a moment ago.
            fclose($lock);
            @unlink($path . WatchPutBackLedger::LOCK);

            return null;
        }

        return new WatchPutBackLedger($handle, $lock, $path);
    }

    /**
     * The ledger's lock held by this process, or null where another has it. A program the run starts
     * must not hold it on after it, so the handle closes there.
     *
     * @return resource|null
     */
    private static function lock(string $path)
    {
        $lock = @fopen($path . WatchPutBackLedger::LOCK, 'c+e');
        if ($lock === false) {
            return null;
        }
        if (!@flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);

            return null;
        }

        return $lock;
    }

    /** @return list<string> */
    private function paths(): array
    {
        return glob($this->directory . '/*' . self::EXTENSION) ?: [];
    }

    private function refused(string $reason): null
    {
        $this->logger->warning('No note of a saved watch history can be kept, because ' . $reason . ': ' . LogText::path($this->directory), LogCategory::forClass(self::class));

        return null;
    }
}
