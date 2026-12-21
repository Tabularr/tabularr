<?php

declare(strict_types=1);

namespace App\Config\Writing;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Connections\Registry\StoredLibrariesAndConnections;
use App\Core\Files\FolderListing;
use App\Core\Files\PrivateDataFile;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;

/**
 * The copy of the libraries and the connections, `libraries-and-connections.json` beside
 * config.json in the data root.
 *
 * The database is the one store of the libraries and the connections. Tabularr writes this copy
 * after every change to them, and reads it only when it builds a new database, which imports it,
 * see {@see \App\Library\Services\LibrariesAndConnectionsStart}. The Windows installer's scripts
 * read the library paths from it while Tabularr is stopped. A hand edit of it changes nothing,
 * because nothing reads it at a start whose database holds the libraries already.
 *
 * It holds the connections' API keys, so it is written to a temporary file that is readable by its
 * owner alone from its first byte, then given config.json's own file mode, or kept readable by its
 * owner alone where config.json is missing, and renamed into place. A temporary file that a write
 * which stopped before the rename left is taken away by the next write.
 *
 * A write that fails is logged with the reason and changes nothing else, because the database
 * holds the change. The next change writes the whole copy again.
 */
final class LibrariesAndConnectionsCopy
{
    public const string FILE_NAME = AppDataRoot::LIBRARIES_AND_CONNECTIONS_FILE;

    /** The copy's own format, which a later version that changes the shape raises. */
    public const int FORMAT = 1;

    /** Whether this process is inside {@see import()}, so a write waits for its end. */
    private bool $importing = false;

    public function __construct(
        private readonly Config $config,
        private readonly StoredLibrariesAndConnections $stored,
        private readonly LoggerInterface $logger,
    ) {}

    /** Where the copy is: beside config.json, in the data root. */
    public function path(): string
    {
        return self::pathBeside($this->config->getConfigJsonPath());
    }

    /** The copy that belongs beside the config.json at `$configPath`. */
    public static function pathBeside(string $configPath): string
    {
        return dirname($configPath) . '/' . self::FILE_NAME;
    }

    /**
     * Writes the libraries and the connections the database holds now to the copy.
     *
     * A lock beside the copy is held from the read to the rename, so two saves that end at once
     * write in turn and the later one writes what the database holds after both. While this
     * process imports a document, see {@see import()}, it writes nothing here, because the import
     * writes the copy once when it ends.
     *
     * @return Result<null>
     */
    public function write(): Result
    {
        if ($this->importing) {
            return Result::noOp('The copy is written once the import ends.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $path = $this->path();
        $lock = self::lock($path);

        try {
            $written = $this->writeUnderLock($path);
        } finally {
            self::unlock($lock);
        }
        $this->reportFailure($written, $path);

        return $written;
    }

    /**
     * Runs `$import`, which imports a document of libraries and connections into the database, with
     * the copy's lock held, and writes the copy once when it ends.
     *
     * Of the processes that start together on a new database, one imports, and every other one
     * waits here and then finds the libraries in the database, as does a save in another process
     * that writes the copy. While `$import` runs, this process writes no copy, because the database
     * holds only part of the document until the import ends, and a copy written then is the one
     * the next start imports. When the database holds no library and no connection after it, not
     * even a removed one, the copy is left as it is, because a copy written from that database
     * would erase the libraries the next new database takes from it.
     *
     * @template T
     * @param callable(): Result<T> $import
     * @return Result<T> what `$import` answered
     */
    public function import(callable $import): Result
    {
        $path = $this->path();
        $lock = self::lock($path);

        try {
            $this->importing = true;
            try {
                $imported = $import();
            } finally {
                $this->importing = false;
            }
            $any = $this->stored->holdsAnyRow();
            if ($any->isSuccess() && $any->getValue()) {
                $written = $this->writeUnderLock($path);
                $this->reportFailure($written, $path);
            }

            return $imported;
        } finally {
            self::unlock($lock);
        }
    }

    /**
     * The libraries and the connections the copy holds, or an empty array when there is no copy.
     * A copy Tabularr cannot read is a failure, so a new database never imports half of one.
     *
     * @return Result<array{}|array{connections: array<array-key, mixed>, libraries: list<mixed>}>
     */
    public function read(): Result
    {
        $path = $this->path();
        if (!is_file($path)) {
            return Result::successWithArray([], 'There is no copy of the libraries and the connections.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $text = @file_get_contents($path);
        if ($text === false) {
            return Result::fileSystemFailure('The copy of the libraries and the connections could not be read: ' . LogText::path($path))->withCategory(LogCategory::forClass(self::class));
        }
        $document = Json::decodeValue(Json::withoutBom($text), $problem);
        if (!is_array($document) || !is_array($document['connections'] ?? null) || !is_array($document['libraries'] ?? null)) {
            return Result::invalidJsonFailure(sprintf(
                'Tabularr cannot read the copy of the libraries and the connections at %s%s.',
                LogText::path($path),
                $problem === null ? '' : ': ' . $problem,
            ))->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray(
            ['connections' => $document['connections'], 'libraries' => array_values($document['libraries'])],
            'The copy of the libraries and the connections was read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The lock beside the copy, held until {@see unlock()}, or false where the folder takes no lock
     * file, as a folder that refuses the copy's own write does too.
     *
     * @return resource|false
     */
    private static function lock(string $path)
    {
        $lock = @fopen($path . '.lock', 'c');
        if ($lock !== false) {
            @flock($lock, LOCK_EX);
        }

        return $lock;
    }

    /** @param resource|false $lock */
    private static function unlock($lock): void
    {
        if ($lock !== false) {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    /**
     * Logs a warning that names the reason when the write of the copy failed.
     *
     * @param Result<null> $written
     */
    private function reportFailure(Result $written, string $path): void
    {
        if ($written->isFailure()) {
            $this->logger->warning(sprintf(
                'Tabularr could not write the copy of the libraries and the connections to %s: %s. '
                . 'The database holds every change, and Tabularr writes the copy again at the next change of a library or a connection.',
                LogText::path($path),
                $written->getMessage(),
            ), LogCategory::forClass(self::class));
        }
    }

    /** @return Result<null> */
    private function writeUnderLock(string $path): Result
    {
        $document = $this->stored->document();
        if ($document->isFailure()) {
            return $document;
        }
        $encoded = Json::encodeValue([
            'format'      => self::FORMAT,
            'connections' => (object) $document->getValue()['connections'],
            'libraries'   => $document->getValue()['libraries'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === null) {
            return Result::invalidJsonFailure('The libraries and the connections could not be encoded.')->withCategory(LogCategory::forClass(self::class));
        }
        $contents = $encoded . "\n";

        $this->removeStoppedWrites($path);
        $temporary = $path . '.' . getmypid() . '.tmp';
        (new PrivateDataFile())->createEmpty($temporary);
        if (@file_put_contents($temporary, $contents, LOCK_EX) !== strlen($contents)) {
            @unlink($temporary);

            return Result::fileSystemFailure('the folder did not take the new file')->withCategory(LogCategory::forClass(self::class));
        }
        $mode = @fileperms($this->config->getConfigJsonPath());
        @chmod($temporary, $mode === false ? 0600 : $mode & 0777);
        if (@rename($temporary, $path)) {
            return Result::success('The copy of the libraries and the connections was written.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // A folder that refuses the rename, as some Windows folders refuse it even to the process
        // that made the file, takes a write in place, as ConfigJsonStore does.
        @chmod($temporary, 0600);
        @unlink($temporary);
        if (@file_put_contents($path, $contents) !== strlen($contents)) {
            return Result::fileSystemFailure('the file could not be replaced')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('The copy of the libraries and the connections was written in place.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes the temporary files of the copy that writes which stopped before their rename left,
     * `libraries-and-connections.json.<process id>.tmp`, because each holds the API keys. It runs
     * under the lock, so no write of another process is between its temporary file and its rename.
     */
    private function removeStoppedWrites(string $path): void
    {
        $folder = dirname($path);
        foreach (@FolderListing::scan($folder) ?: [] as $name) {
            if (preg_match('/^' . preg_quote(self::FILE_NAME, '/') . '\.\d+\.tmp$/D', $name) === 1) {
                @unlink($folder . '/' . $name);
            }
        }
    }
}
