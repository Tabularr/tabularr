<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;
use App\Core\Utils\UnicodeLower;

/** Stores a user's decision to leave one app tag unlinked on one connection. */
final class TagSkipRepository
{
    private const string CATEGORY = self::class;

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $factory)
    {
        $this->runner = $factory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * When each skip of one connection was saved, keyed by its remote key in lowercase,
     * because a remote key matches without case.
     *
     * @return Result<array<string, string>>
     */
    public function datesFor(int $connectionId): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT remote_key, created_at FROM tag_remote_skips WHERE connection_id = :connection_id',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'tag skip dates',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $dates = [];
        foreach ($rows->getValue() as $row) {
            $dates[UnicodeLower::lower(RowCast::string($row['remote_key'] ?? null))] = RowCast::string($row['created_at'] ?? null);
        }

        return Result::successWithArray($dates, 'Tag skip dates loaded.', LogLevel::Debug);
    }

    /** @return Result<bool> */
    public function linkCanClearRemote(int $mappingId): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT direction FROM tag_mappings WHERE id = :id',
            [':id' => [$mappingId, SQLITE3_INTEGER]],
            'link direction',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($row->isFailure()) {
            return $row;
        }

        return Result::successWithBool(
            in_array($row->getValue()['direction'] ?? null, ['outbound', 'bidirectional'], true),
            'Link direction loaded.',
            LogLevel::Debug,
        );
    }

    /** @return Result<int> */
    public function markUnlinked(int $connectionId, string $remoteKey): Result
    {
        return $this->insert($connectionId, $remoteKey, 'unlinked');
    }

    /** @return Result<int> */
    public function markSkipped(int $connectionId, string $remoteKey): Result
    {
        return $this->insert($connectionId, $remoteKey, 'skipped');
    }

    /** @return Result<int> */
    public function remove(int $connectionId, string $remoteKey): Result
    {
        return $this->runner->execute(
            'DELETE FROM tag_remote_skips WHERE connection_id = :connection_id AND UNICODE_LOWER(remote_key) = UNICODE_LOWER(:remote_key)',
            self::bindings($connectionId, $remoteKey),
            'remove tag skip',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /**
     * Removes only a block created by deleting or unlinking an app tag.
     *
     * @return Result<int>
     */
    public function removeUnlinked(int $connectionId, string $remoteKey): Result
    {
        return $this->runner->execute(
            'DELETE FROM tag_remote_skips
              WHERE connection_id = :connection_id AND UNICODE_LOWER(remote_key) = UNICODE_LOWER(:remote_key) AND skip_kind = :kind',
            self::bindings($connectionId, $remoteKey) + [':kind' => ['unlinked', SQLITE3_TEXT]],
            'remove unlinked connection tag block',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /** @return Result<int> */
    public function removeLinked(int $connectionId): Result
    {
        return $this->runner->execute(
            'DELETE FROM tag_remote_skips
              WHERE connection_id = :connection_id
                AND EXISTS (SELECT 1 FROM tag_mappings m
                    WHERE m.connection_id = tag_remote_skips.connection_id
                      AND UNICODE_LOWER(m.remote_key) = UNICODE_LOWER(tag_remote_skips.remote_key))',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'remove linked tag skips',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /** @return Result<int> */
    private function insert(int $connectionId, string $remoteKey, string $kind): Result
    {
        return $this->runner->execute(
            'INSERT INTO tag_remote_skips (connection_id, remote_key, skip_kind, created_at)
             SELECT :connection_id, :remote_key, :skip_kind, :created_at
              WHERE NOT EXISTS (SELECT 1 FROM tag_remote_skips
                  WHERE connection_id = :connection_id
                    AND UNICODE_LOWER(remote_key) = UNICODE_LOWER(:remote_key))
             ON CONFLICT (connection_id, remote_key) DO NOTHING',
            self::bindings($connectionId, $remoteKey) + [
                ':skip_kind' => [$kind, SQLITE3_TEXT],
                ':created_at' => [DbClock::now(), SQLITE3_TEXT],
            ],
            'remember tag skip',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /** @return array<string, array{0: int|string, 1: int}> */
    private static function bindings(int $connectionId, string $remoteKey): array
    {
        return [
            ':connection_id' => [$connectionId, SQLITE3_INTEGER],
            ':remote_key' => [$remoteKey, SQLITE3_TEXT],
        ];
    }
}
