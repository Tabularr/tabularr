<?php

declare(strict_types=1);

namespace App\Library\References;

use App\Config\Model\LibraryKind;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\RowReference;
use App\Core\Utils\RowCast;

/**
 * Reads what a file can name: the libraries, the connections, and the rename presets here. A
 * removed one and a work folder are not among them.
 *
 * An import reads it after the groups that add to it.
 */
class ReferenceDirectory
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /** @return Result<ReferenceIndex> */
    public function index(): Result
    {
        $libraries = $this->rows(
            "SELECT id, config_key, name, '' AS type FROM libraries WHERE deleted_at IS NULL AND kind = :kind ORDER BY id",
            [':kind' => [LibraryKind::Library->value, SQLITE3_TEXT]],
        );
        if ($libraries->isFailure()) {
            return $libraries;
        }
        $connections = $this->rows('SELECT id, config_key, name, type FROM connections WHERE deleted_at IS NULL ORDER BY id', []);
        if ($connections->isFailure()) {
            return $connections;
        }
        $renamePresets = $this->rows("SELECT id, '' AS config_key, name, '' AS type FROM ui_presets WHERE kind = 'rename' ORDER BY id", []);
        if ($renamePresets->isFailure()) {
            return $renamePresets;
        }

        return Result::successWithObject(ReferenceIndex::of([
            RowReference::Library->value      => $libraries->getValue(),
            RowReference::Connection->value   => $connections->getValue(),
            RowReference::RenamePreset->value => $renamePresets->getValue(),
        ]), 'References indexed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<list<array{id: int, key: string, name: string, type: string}>>
     */
    private function rows(string $sql, array $bindings): Result
    {
        /* sql-identifier: every caller passes a literal */
        $read = $this->runner->fetchAll($sql, $bindings, 'reference directory', LogCategory::forClass(self::class));
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithArray(array_map(static fn(array $row): array => [
            'id'   => RowCast::int($row['id'] ?? null),
            'key'  => RowCast::string($row['config_key'] ?? ''),
            'name' => RowCast::string($row['name'] ?? ''),
            'type' => strtolower(RowCast::string($row['type'] ?? '')),
        ], array_values($read->getValue())), 'Reference rows read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
