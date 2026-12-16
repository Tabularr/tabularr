<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Config\SettingsRegistry;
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

/**
 * Keeps in `runtime.mediaserver_same_show_checks` what a sync found when it checked whether the new
 * GUID a media server gave an item names the same show, see {@see SameShowCheck}: that it names
 * another show, {@see ANOTHER}, or that the check failed, {@see FAILED}, with the GUID and the other IDs
 * the answer rests on. Everything here can be lost, because a sync then checks once more.
 */
class SameShowAnswerRepository
{
    /** Plex's list of the order the item follows holds none of the series' episodes, so the GUID names another show. */
    public const string ANOTHER = 'another';

    /** Plex's metadata service gave no list, so the check could not tell. */
    public const string FAILED = 'failed';

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * What the last check of an item found where it checked this GUID with these IDs, {@see ANOTHER}
     * or {@see FAILED}, and '' where no check of them is kept or the one kept is older than
     * {@see SettingsRegistry::SAME_SHOW_ANSWER_DAYS}.
     *
     * @param string $ids All the answer rests on beside the GUID, see {@see SameShowCheck}.
     * @return Result<string>
     */
    public function answer(int $connectionId, string $remoteId, string $guid, string $ids): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT answer FROM "runtime"."mediaserver_same_show_checks"
              WHERE connection_id = :connection_id AND remote_id = :remote_id AND guid = :guid AND ids = :ids AND checked_at >= :since',
            [
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':remote_id'     => [$remoteId, SQLITE3_TEXT],
                ':guid'          => [$guid, SQLITE3_TEXT],
                ':ids'           => [$ids, SQLITE3_TEXT],
                ':since'         => [DbClock::fromTimestamp((int) DbClock::parse(DbClock::now()) - SettingsRegistry::SAME_SHOW_ANSWER_DAYS * 86400), SQLITE3_TEXT],
            ],
            'the kept same show check of an item',
            LogCategory::forClass(self::class),
        );

        return $row->isFailure() ? $row : Result::successWithString(RowCast::string(($row->getValue() ?? [])['answer'] ?? null), '', LogLevel::Debug);
    }

    /**
     * Whether the last check of an item found that this GUID names another show, whatever else the
     * answer rests on, for a page or a run that says what was found and asks the server nothing more.
     *
     * @param string $connection The connection's key in config.json, such as `plex-1`.
     * @return Result<bool>
     */
    public function namesAnother(string $connection, string $remoteId, string $guid): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT k.answer
               FROM "runtime"."mediaserver_same_show_checks" k
               JOIN connections c ON c.id = k.connection_id AND c.deleted_at IS NULL
              WHERE c.config_key = :config_key AND k.remote_id = :remote_id AND k.guid = :guid',
            [':config_key' => [$connection, SQLITE3_TEXT], ':remote_id' => [$remoteId, SQLITE3_TEXT], ':guid' => [$guid, SQLITE3_TEXT]],
            'what the last same show check of an item found',
            LogCategory::forClass(self::class),
        );

        return $row->isFailure() ? $row : Result::successWithBool(RowCast::string(($row->getValue() ?? [])['answer'] ?? null) === self::ANOTHER, '', LogLevel::Debug);
    }

    /**
     * Keeps what a check of an item found, in place of what an earlier check kept.
     *
     * @return Result<int>
     */
    public function keep(int $connectionId, string $remoteId, string $guid, string $ids, string $answer): Result
    {
        return $this->runner->execute(
            'INSERT OR REPLACE INTO "runtime"."mediaserver_same_show_checks" (connection_id, remote_id, guid, ids, answer, checked_at)
             VALUES (:connection_id, :remote_id, :guid, :ids, :answer, :checked_at)',
            [
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':remote_id'     => [$remoteId, SQLITE3_TEXT],
                ':guid'          => [$guid, SQLITE3_TEXT],
                ':ids'           => [$ids, SQLITE3_TEXT],
                ':answer'        => [$answer, SQLITE3_TEXT],
                ':checked_at'    => [DbClock::now(), SQLITE3_TEXT],
            ],
            'keep a same show check of an item',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Forgets what was kept of an item, once its row took the new GUID.
     *
     * @return Result<int>
     */
    public function forget(int $connectionId, string $remoteId): Result
    {
        return $this->runner->execute(
            'DELETE FROM "runtime"."mediaserver_same_show_checks" WHERE connection_id = :connection_id AND remote_id = :remote_id',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':remote_id' => [$remoteId, SQLITE3_TEXT]],
            'forget the same show check of an item',
            LogCategory::forClass(self::class),
        );
    }
}
