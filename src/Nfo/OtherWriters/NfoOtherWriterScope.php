<?php

declare(strict_types=1);

namespace App\Nfo\OtherWriters;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Nfo\Scan\NfoRole;

/** Says whether another service's NFO files meet the ones Tabularr wrote, or the files of a run. */
class NfoOtherWriterScope
{
    /** The written files that lie there as they were written. */
    private const string WRITTEN = 'SELECT 1 FROM nfo_files INDEXED BY idx_nfo_files_written WHERE written_hash IS NOT NULL AND content_hash = written_hash AND deleted_at IS NULL';

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly ResultHandler $resultHandler,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /** Whether Tabularr wrote a file where the connection does, with a read that fails read as no. */
    public function tabularrWrote(NfoConnectionWriting $writing): bool
    {
        return $this->tabularrWroteIfRead($writing) ?? false;
    }

    /**
     * Whether Tabularr wrote a file where the connection does, or null when the files did not
     * read and none that did read was one, which the health check tells from no.
     */
    public function tabularrWroteIfRead(NfoConnectionWriting $writing): ?bool
    {
        $kind = ConnectionTypes::find($writing->connection->type)?->libraryKind;
        if ($kind !== null) {
            return $this->tabularrWroteOfKindIfRead($kind);
        }

        $unread = false;
        foreach ($writing->folders() as $folder) {
            $found = $this->existsIfRead(
                'SELECT 1 FROM nfo_files WHERE file_path >= :lo AND file_path < :hi AND written_hash IS NOT NULL AND content_hash = written_hash AND deleted_at IS NULL',
                self::range($folder),
            );
            if ($found === true) {
                return true;
            }
            $unread = $unread || $found === null;
        }

        return $unread ? null : false;
    }

    /** Whether Tabularr wrote a file of a kind, or any for a null one, with a read that fails read as no. */
    public function tabularrWroteOfKind(?MediaKind $kind): bool
    {
        return $this->tabularrWroteOfKindIfRead($kind) ?? false;
    }

    /** Whether Tabularr wrote a file of a kind, or any for a null one, or null when the files did not read. */
    private function tabularrWroteOfKindIfRead(?MediaKind $kind): ?bool
    {
        $role = match ($kind) {
            MediaKind::Movie => NfoRole::Movie,
            MediaKind::Music => NfoRole::Album,
            default          => NfoRole::Series,
        };

        return $kind === null
            ? $this->existsIfRead(self::WRITTEN, [])
            : $this->existsIfRead(self::WRITTEN . ' AND role_kind = :role', [':role' => [$role->value, SQLITE3_TEXT]]);
    }

    /**
     * Whether the connection writes for one of the chosen files: a media manager that holds its title, or
     * a library of a media server that holds it.
     *
     * @param list<int> $mediaFileIds
     * @param list<string> $folders
     */
    public function covers(NfoConnectionWriting $writing, array $mediaFileIds, array $folders): bool
    {
        if ($writing->folders() === []) {
            return $this->holds($writing->connection->id, $mediaFileIds, $folders);
        }
        foreach ($writing->folders() as $library) {
            $range = self::range($library);
            foreach ($folders as $folder) {
                if (self::isBeneath($folder, $library) || self::isBeneath($library, $folder)) {
                    return true;
                }
            }
            foreach (array_chunk($mediaFileIds, SettingsRegistry::NFO_ID_CHUNK) as $chunk) {
                $in = SqlFragment::inList('id', $chunk, new SqlPlaceholderAllocator());
                if ($this->exists('SELECT 1 FROM media_files WHERE file_path >= :lo AND file_path < :hi AND ' . $in->sql, [...$range, ...$in->bindings])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<int> $mediaFileIds
     * @param list<string> $folders
     */
    private function holds(string $configKey, array $mediaFileIds, array $folders): bool
    {
        $held = 'SELECT 1 FROM mediamanager_titles m JOIN connections c ON c.id = m.connection_id AND c.config_key = :key';
        $key = [':key' => [$configKey, SQLITE3_TEXT]];
        foreach ($folders as $folder) {
            if ($this->exists(
                $held . " JOIN media_titles t ON t.id = m.media_title_id
                  WHERE t.title_path = :folder OR (t.title_path >= :lo AND t.title_path < :hi) OR substr(:folder, 1, length(t.title_path) + 1) = t.title_path || '/'",
                [...$key, ...self::range($folder), ':folder' => [rtrim($folder, '/'), SQLITE3_TEXT]],
            )) {
                return true;
            }
        }
        foreach (array_chunk($mediaFileIds, SettingsRegistry::NFO_ID_CHUNK) as $chunk) {
            $in = SqlFragment::inList('f.id', $chunk, new SqlPlaceholderAllocator());
            if ($this->exists($held . ' JOIN media_items i ON i.media_title_id = m.media_title_id JOIN media_files f ON f.media_item_id = i.id WHERE ' . $in->sql, [...$key, ...$in->bindings])) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, array{0: mixed, 1: int}> $bindings */
    private function exists(string $sql, array $bindings): bool
    {
        return $this->existsIfRead($sql, $bindings) ?? false;
    }

    /**
     * Whether a row is there, or null when the query fails.
     *
     * @param array<string, array{0: mixed, 1: int}> $bindings
     */
    private function existsIfRead(string $sql, array $bindings): ?bool
    {
        /* sql-identifier: literals of this class, the IN list a SqlFragment */
        $found = $this->runner->exists($sql, $bindings, 'nfoOtherWriterScope', LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);

        return $found->isSuccess() ? $found->getValue() : null;
    }

    /** @return array{':lo': array{0: string, 1: int}, ':hi': array{0: string, 1: int}} */
    private static function range(string $folder): array
    {
        return [':lo' => [rtrim($folder, '/') . '/', SQLITE3_TEXT], ':hi' => [rtrim($folder, '/') . '0', SQLITE3_TEXT]];
    }

    private static function isBeneath(string $path, string $folder): bool
    {
        return rtrim($path, '/') === rtrim($folder, '/') || str_starts_with($path, rtrim($folder, '/') . '/');
    }
}
