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
use App\Library\TitleTags\State\TitleTagSends;
use App\Library\TitleTags\Sync\TagSyncScheduleStore;

/**
 * Deletes a connection's tag links, skips, former links and sync settings before its type changes.
 *
 * A link's remote key names a tag in the old app: a Sonarr tag id read by Radarr is another
 * tag, and a Plex label name read by Sonarr is none. So the links go with what they confirmed
 * and owe, and the items the connection answered, and the connection starts over as Off with
 * no own schedule. The titles keep their tags. It runs inside the caller's transaction and opens
 * none of its own.
 */
final class TitleTagConnectionPurge implements ConnectionTypeChangePurge
{
    private const string CATEGORY = self::class;

    /** Each statement in order, after the link records go. */
    private const array STATEMENTS = [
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
        private readonly TitleTagSends $sends,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    public function purgeConnection(int $connectionId): Result
    {
        $records = $this->sends->forgetConnection($connectionId);
        if ($records->isFailure()) {
            return $records;
        }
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
