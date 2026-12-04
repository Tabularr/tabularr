<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

use App\Config\InstallationId;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/**
 * Reads which library database this is, for a watch history save, and whether it is still the one a
 * save was made from.
 *
 * A save names titles and files by the numbers the library database gave them. A new database gives
 * the same numbers to other titles and files, and so does an older backup put back by hand, once the
 * library grows past where the backup ended. A restore through Tabularr raises every number past
 * those the replaced database gave out, so no number names another title, but the save's newest
 * items are not there. In each case the save no longer matches, and a restore of it finds a file by
 * its path and its episode alone.
 */
class WatchDatabaseIdentityRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $runnerFactory,
        LoggerInterface $logger,
        private readonly InstallationId $installationId,
    ) {
        $this->runner = $runnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * The identity of the library database as it is now.
     *
     * @return Result<WatchDatabaseIdentity>
     */
    public function current(): Result
    {
        $installation = $this->installationId->value();
        if ($installation->isFailure()) {
            return $installation;
        }
        $rows = $this->runner->fetchAll(
            'SELECT id, created_at FROM media_items ORDER BY id DESC LIMIT ' . WatchDatabaseIdentity::ANCHORS,
            [],
            'watch history database identity',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $items = [];
        foreach ($rows->getValue() as $row) {
            $items[RowCast::int($row['id'] ?? null)] = RowCast::string($row['created_at'] ?? null);
        }

        return Result::successWithObject(new WatchDatabaseIdentity($installation->getValue(), $items), '', LogLevel::Debug);
    }

    /**
     * Whether the library database is still the one a save was made from. It is when the installation
     * is the same, no item the save remembers is numbered again with another time, no number the save
     * remembers is past where the database has numbered so far, and one of the items is still there.
     * A save that names no database does not match, because nothing says its numbers are this one's.
     *
     * @return Result<bool>
     */
    public function holds(?WatchDatabaseIdentity $saved): Result
    {
        if ($saved === null) {
            return Result::successWithBool(false, '', LogLevel::Debug);
        }
        $installation = $this->installationId->value();
        if ($installation->isFailure()) {
            return $installation;
        }
        if ($installation->getValue() !== $saved->installation) {
            return Result::successWithBool(false, '', LogLevel::Debug);
        }
        if ($saved->items === []) {
            return Result::successWithBool(true, '', LogLevel::Debug);
        }
        $sequence = $this->runner->fetchOne("SELECT seq FROM sqlite_sequence WHERE name = 'media_items'", [], 'watch history item sequence', LogCategory::forClass(self::class));
        if ($sequence->isFailure()) {
            return $sequence;
        }
        $numbered = RowCast::int($sequence->getValue()['seq'] ?? null);
        $found = false;
        foreach ($saved->items as $id => $made) {
            if ($id > $numbered) {
                return Result::successWithBool(false, '', LogLevel::Debug);
            }
            $row = $this->runner->fetchOne('SELECT created_at FROM media_items WHERE id = :id', [':id' => [$id, SQLITE3_INTEGER]], 'watch history anchor item', LogCategory::forClass(self::class));
            if ($row->isFailure()) {
                return $row;
            }
            if ($row->getValue() === null) {
                continue;
            }
            if (RowCast::string($row->getValue()['created_at'] ?? null) !== $made) {
                return Result::successWithBool(false, '', LogLevel::Debug);
            }
            $found = true;
        }

        return Result::successWithBool($found, '', LogLevel::Debug);
    }
}
