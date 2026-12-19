<?php

declare(strict_types=1);

namespace App\MediaManager\Repositories;

use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Deletes a connection's media manager satellites, title names, tags, auto tagging rules and
 * custom formats before its type changes. A deletion and Clear Data go through
 * {@see MediaManagerDataPurge}.
 *
 * Each row carries a remote id from the old app and a `service` stamp, and the sync sweeps
 * are scoped to the connection, so a row the new type never rewrites would outlive it. Probe
 * rows stay, because they are keyed by title and record a verdict about every instance. It
 * runs inside the caller's transaction and opens none of its own.
 */
final class MediaManagerConnectionPurge implements ConnectionTypeChangePurge
{
    private const string CATEGORY = self::class;

    /**
     * Each statement in order. A file's custom format rows go first, because they are the one
     * child table and both of their parents belong to the connection.
     */
    private const array STATEMENTS = [
        'file custom formats' => 'DELETE FROM mediamanager_file_custom_formats
             WHERE mediamanager_file_id IN (SELECT id FROM mediamanager_files WHERE connection_id = :connection_id)
                OR mediamanager_custom_format_id IN (SELECT id FROM mediamanager_custom_formats WHERE connection_id = :connection_id)',
        'files' => 'DELETE FROM mediamanager_files WHERE connection_id = :connection_id',
        'entries' => 'DELETE FROM mediamanager_entries WHERE connection_id = :connection_id',
        'volumes' => 'DELETE FROM mediamanager_volumes WHERE connection_id = :connection_id',
        'owed folders' => "DELETE FROM scan_owed_work_items WHERE reason = 'media-manager-path' AND source = CAST(:connection_id AS TEXT)",
        'released titles' => 'DELETE FROM mediamanager_released_titles WHERE connection_id = :connection_id',
        'titles' => 'DELETE FROM mediamanager_titles WHERE connection_id = :connection_id',
        'title names' => 'DELETE FROM media_title_names WHERE connection_id = :connection_id',
        'tags' => 'DELETE FROM mediamanager_tags WHERE connection_id = :connection_id',
        'auto tagging rules' => 'DELETE FROM mediamanager_auto_tag_rules WHERE connection_id = :connection_id',
        'empty tag catalog answers' => 'DELETE FROM mediamanager_empty_tag_catalogs WHERE connection_id = :connection_id',
        'custom formats' => 'DELETE FROM mediamanager_custom_formats WHERE connection_id = :connection_id',
        'trash unmonitored items' => 'DELETE FROM media_file_unmonitored_items WHERE connection_id = :connection_id',
    ];

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    public function purgeConnection(int $connectionId): Result
    {
        $deleted = [];
        foreach (self::STATEMENTS as $what => $sql) {
            $result = $this->runner->execute(
                $sql,
                [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
                'purge ' . $what,
                LogCategory::forClass(self::CATEGORY),
            );
            if ($result->isFailure()) {
                return $result;
            }
            $deleted[] = $result->getValue() . ' ' . $what;
        }

        return Result::success(
            sprintf('Purged the media manager rows of connection %d: %s.', $connectionId, implode(', ', $deleted)),
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
