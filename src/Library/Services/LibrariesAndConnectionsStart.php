<?php

declare(strict_types=1);

namespace App\Library\Services;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\ConfigSchema;
use App\Config\Writing\ConfigJsonStore;
use App\Config\Writing\LibrariesAndConnectionsCopy;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\KeptConnections;
use App\Connections\Registry\StoredLibrariesAndConnections;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Database\Migration\OtherRootsCopy;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\BulkDeletionAssessment;
use App\Library\Libraries\Location\MediaLocationMover;

/**
 * What a start does about the libraries and the connections, once the schema steps have run.
 *
 * The database is their one store. A start reads nothing else about them, except at the two
 * times a document has to be imported, each of which happens once. A restore that left the
 * settings of its backup waiting in the restored database is the third, which
 * {@see \App\Backup\RestoredSettings} applies just before this runs.
 *
 * 1. config.json was written by a version that kept the libraries and the connections in it too,
 *    which is config schema 4 and below. Its blocks are imported a last time, moved to the copy, and
 *    config.json is written at schema 5 without them, see {@see moveOutOfConfigJson()}.
 * 2. The database is new and holds no library and no connection, while the copy beside config.json
 *    holds some, as after Start New Database or a database that was damaged or lost. One process
 *    imports the copy, see {@see importCopyIntoNewDatabase()}.
 *
 * Every start first makes config.json agree with the database after a media location move that
 * stopped before it finished, see {@see MediaLocationMover::settleInterrupted()}. After the imports it
 * brings back turned off every connection an earlier version stopped using without showing it, see
 * {@see bringBackHiddenConnections()}, and then points
 * the files under a path a save left owed at their libraries, for a process that stopped in
 * between, see {@see LibrariesAndConnectionsSave::settleOwedAffinity()}.
 */
final class LibrariesAndConnectionsStart
{
    /** The file beside config.json that keeps config.json as it was when its libraries could not be imported. */
    public const string KEPT_ASIDE_FILE = AppDataRoot::CONFIG_BEFORE_ONE_STORE_FILE;

    public function __construct(
        private readonly Config $config,
        private readonly ConfigJsonStore $configJsonStore,
        private readonly LibrariesAndConnectionsImport $import,
        private readonly LibrariesAndConnectionsCopy $copy,
        private readonly StoredLibrariesAndConnections $stored,
        private readonly LibrariesAndConnectionsSave $saves,
        private readonly LibrariesKeptAside $keptAside,
        private readonly OtherRootsCopy $otherRootsCopy,
        private readonly MediaLocationMover $mediaLocationMover,
        private readonly ConnectionRepository $connections,
        private readonly VersionedCache $cache,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** @return Result<null> */
    public function run(): Result
    {
        $this->mediaLocationMover->settleInterrupted()->log($this->resultHandler, __METHOD__);
        // A data root that opens another root's shared copy imports nothing of its own into it,
        // because the copy's libraries and connections are the copy's own.
        if ($this->otherRootsCopy->applies()) {
            return Result::noOp('This data root opens another data root\'s shared database copy, so nothing of its own is imported into it.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $this->moveOutOfConfigJson()->log($this->resultHandler, __METHOD__);
        $this->importCopyIntoNewDatabase()->log($this->resultHandler, __METHOD__);
        $this->bringBackHiddenConnections()->log($this->resultHandler, __METHOD__);
        $this->saves->settleOwedAffinity()->log($this->resultHandler, __METHOD__);

        return Result::success('The libraries and the connections are ready.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Brings back, turned off and with its data, every connection a version before the database
     * was their one store stopped using without showing it, see
     * {@see ConnectionRepository::bringBackHidden()}, so Settings lists each and Delete Connection
     * removes it. It runs after the imports, so each name it gives is free of every connection they
     * added. The Events page names each one, and the copy is written again.
     *
     * @return Result<mixed>
     */
    public function bringBackHiddenConnections(): Result
    {
        $brought = $this->connections->bringBackHidden();
        if ($brought->isFailure() || $brought->getValue() === []) {
            return $brought->isFailure() ? $brought : Result::noOp('No connection was out of sight.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        foreach ([CacheNamespace::CONFIG_CONNECTIONS, CacheNamespace::CONFIG_LIBRARIES, CacheNamespace::LIBRARY_PATHS] as $namespace) {
            $this->cache->bump($namespace)->log($this->resultHandler, __METHOD__);
        }
        $this->logger->warning(KeptConnections::broughtBack($brought->getValue()), LogCategory::forClass(self::class));
        $this->copy->write()->log($this->resultHandler, __METHOD__);

        return Result::success('The connections an earlier version stopped using are back, turned off.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Imports the libraries and the connections of a config.json from a version with two stores,
     * and writes config.json at schema 5 without them.
     *
     * The whole move runs under the config.json lock, so of the workers and processes that start
     * together one moves them and the others find config.json moved. An import that fails leaves
     * config.json as it was, so the next start tries again. The import writes the copy once when it
     * ends, see {@see LibrariesAndConnectionsCopy::import()}, and leaves it as it is when the
     * database holds no library and no connection after it, as blocks that name none leave a new
     * database, so the copy is what {@see importCopyIntoNewDatabase()} imports next.
     *
     * When the import would soft-delete more files than the bulk deletion guard allows, the libraries
     * keep the structure the database holds, see {@see LibrariesAndConnectionsImport::replace()},
     * config.json as it was is kept in {@see KEPT_ASIDE_FILE}, and Settings, Status names it, because
     * a start cannot wait for a person.
     *
     * @return Result<mixed>
     */
    public function moveOutOfConfigJson(): Result
    {
        $path = $this->config->getConfigJsonPath();
        $read = $this->configJsonStore->read($path);
        if ($read->isFailure() || !ConfigSchema::holdsLibrariesAndConnections($read->getValue())) {
            return Result::noOp('config.json holds no libraries and no connections to move.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        /** @var Result<mixed>|null $failure */
        $failure = null;
        $removal = null;
        $moved = false;
        $written = $this->configJsonStore->mutate($path, function (array $document) use (&$failure, &$removal, &$moved): array {
            if (!ConfigSchema::holdsLibrariesAndConnections($document)) {
                return $document;
            }
            $imported = $this->copy->import(fn(): Result => $this->import->replace($document));
            if ($imported->isFailure()) {
                $failure = $imported;

                return $document;
            }
            $removal = $imported->getValue();
            if ($removal !== null) {
                $kept = $this->keepAside($document);
                if ($kept->isFailure()) {
                    $failure = $kept;

                    return $document;
                }
            }
            $moved = true;
            unset($document['libraries'], $document['connections']);

            return $document;
        });
        if ($failure !== null) {
            $this->logger->error('The libraries and the connections in config.json could not be moved into the database, so config.json was left as it was and the next start tries again: ' . $failure->getMessage(), LogCategory::forClass(self::class));

            return $failure;
        }
        if ($written->isFailure()) {
            return $written;
        }
        if (!$moved) {
            return Result::noOp('Another process moved the libraries and the connections.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        if ($removal instanceof BulkDeletionAssessment) {
            $this->keptAside->record($removal, $this->keptAsidePath());
            $this->logger->warning(sprintf(
                NameMark::fromStars('The libraries in config.json would have taken %s out of the *Media Table*, so Tabularr kept the libraries its database held. config.json as it was is in %s.'),
                $removal->describe(),
                LogText::path($this->keptAsidePath()),
            ), LogCategory::forClass(self::class));

            return Result::success('The connections and the settings of the libraries moved from config.json into the database, which kept its own libraries.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('The libraries and the connections moved from config.json into the database.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Imports the copy into a database that holds no library and no connection, not even a
     * removed one, which is a database Tabularr built new.
     *
     * Every start but the first on a new database reads one row and ends here. The first takes the
     * copy's lock and reads again under it, see {@see LibrariesAndConnectionsCopy::import()}, so of
     * the workers and processes that start together on a new database one imports the copy, and
     * every other one waits for it and then finds the libraries and the connections there.
     *
     * @return Result<mixed>
     */
    public function importCopyIntoNewDatabase(): Result
    {
        $any = $this->stored->holdsAnyRow();
        if ($any->isFailure() || $any->getValue()) {
            return $any->isFailure() ? $any : Result::noOp('The database holds libraries or connections.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->copy->import($this->importCopyUnderLock(...));
    }

    /** @return Result<mixed> */
    private function importCopyUnderLock(): Result
    {
        $any = $this->stored->holdsAnyRow();
        if ($any->isFailure() || $any->getValue()) {
            return $any->isFailure() ? $any : Result::noOp('Another process imported the copy into the new database.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $copy = $this->copy->read();
        if ($copy->isFailure()) {
            return $copy;
        }
        if ($copy->getValue() === []) {
            return Result::noOp('There is no copy of the libraries and the connections to import.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $imported = $this->import->replace($copy->getValue());
        if ($imported->isFailure()) {
            return $imported;
        }
        $this->logger->info('The new database took the libraries and the connections from ' . LogText::path($this->copy->path()) . '.', LogCategory::forClass(self::class));

        return Result::success('The copy was imported into the new database.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    private function keptAsidePath(): string
    {
        return dirname($this->config->getConfigJsonPath()) . '/' . self::KEPT_ASIDE_FILE;
    }

    /**
     * Writes config.json as it is to {@see KEPT_ASIDE_FILE}, readable by its owner alone, because
     * it holds the connections' API keys.
     *
     * @param array<array-key, mixed> $document
     * @return Result<null>
     */
    private function keepAside(array $document): Result
    {
        $encoded = Json::encodeValue($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $path = $this->keptAsidePath();
        if ($encoded === null || @file_put_contents($path, $encoded . "\n") === false) {
            return Result::fileSystemFailure('config.json could not be kept in ' . LogText::path($path) . '.')->withCategory(LogCategory::forClass(self::class));
        }
        @chmod($path, 0600);

        return Result::success('config.json was kept aside.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
