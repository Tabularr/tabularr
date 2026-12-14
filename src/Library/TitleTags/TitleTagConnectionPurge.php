<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\TitleTags\Sync\TagSyncScheduleStore;

/**
 * Deletes a connection's tag links, skips, former links and sync settings before its type changes.
 *
 * A link's remote key names a tag in the old app: a Sonarr tag id read by Radarr is another
 * tag, and a Plex label name read by Sonarr is none. So the links go with the assignments
 * they pulled and the pushes they queued, and the connection starts over as Off with no own
 * schedule. Local tags stay. It runs inside the caller's transaction and opens none of its own.
 */
final class TitleTagConnectionPurge implements ConnectionTypeChangePurge
{
    private const string CATEGORY = self::class;

    /** Each statement in order: pulled assignments, queued pushes, and remembered artists go before their links. */
    private const array STATEMENTS = [
        'pulled assignments' => "DELETE FROM media_title_tags
             WHERE source_kind = 'integration'
               AND source_key IN (SELECT 'mapping:' || id FROM tag_mappings WHERE connection_id = :connection_id)",
        'queued pushes' => 'DELETE FROM tag_owed_pushes
             WHERE mapping_id IN (SELECT id FROM tag_mappings WHERE connection_id = :connection_id)',
        'remembered artists' => 'DELETE FROM tag_mapping_split_artists
             WHERE mapping_id IN (SELECT id FROM tag_mappings WHERE connection_id = :connection_id)',
        'links' => 'DELETE FROM tag_mappings WHERE connection_id = :connection_id',
        'skips' => 'DELETE FROM tag_remote_skips WHERE connection_id = :connection_id',
        'former links' => 'DELETE FROM tag_former_links WHERE connection_id = :connection_id',
        'sync settings' => 'DELETE FROM tag_sync_connections WHERE connection_id = :connection_id',
    ];

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly TagSyncScheduleStore $schedules,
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
        $unscheduled = $this->schedules->remove($connectionId);
        if ($unscheduled->isFailure()) {
            return $unscheduled;
        }

        return Result::success(
            sprintf('Purged the tag sync rows of connection %d: %s.', $connectionId, implode(', ', $deleted)),
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
