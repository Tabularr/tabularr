<?php

declare(strict_types=1);

namespace App\Backup;

use App\Core\Database\LandedRestoreFile;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteFileSwap;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Library\Libraries\ServedConnection;

/**
 * Finishes a restore that had to be split across a restart: the database landed at boot,
 * and the settings that belong with it are still waiting beside it.
 *
 * This is a boot step rather than part of the restore. On Windows a restore cannot replace
 * the database while the app is running, because any open SQLite handle refuses the rename,
 * and that includes the scheduler and task worker, separate processes the web tier cannot
 * close a handle for. So the incoming database is parked and
 * {@see SqliteFileSwap::applyPending()} swaps it in from {@see MainDatabase}'s
 * constructor, before anything opens anything.
 *
 * The config half cannot go there. Applying it writes config.json and syncs the `libraries`
 * and `connections` tables and media-file affinity, which is a container's worth of
 * collaborators at the one moment in the process's life when there is no container. It runs
 * here instead, with the other one-time boot repairs, on the first boot after the swap.
 *
 * The file is the handshake. `applyPending()` renames the parked snapshot into
 * {@see SqliteFileSwap::applicableConfigPath()} only when the database swap succeeded, so
 * the existence of that file carries the fact this class has no other way to learn: the
 * restored database is the live one. When the swap is refused again, because another
 * process is still up, the snapshot stays parked under its other name and this does
 * nothing, which keeps config.json from being repointed at libraries the live database has
 * never held.
 *
 * Every thread and process of that boot waits here until one of them has applied it, because
 * each goes on to sync the restored tables to config.json. {@see LandedRestoreFile} says how.
 *
 * A restore whose backup brought no settings parks no snapshot, so this does nothing and
 * compares no connection with what it served before. config.json is unchanged, and so is
 * what each connection serves. A snapshot that cannot be applied compares none either.
 *
 * On POSIX none of this runs: the swap happens in place and the restore applies its own
 * config synchronously, in the request that asked for it.
 */
class PendingConfigRestore
{
    public function __construct(
        private readonly MainDatabase      $mainDatabase,
        private readonly ConfigRestoreSection $configRestoreSection,
        private readonly LoggerInterface      $logger,
        private readonly ConnectionServingSave $connectionServing,
    ) {}

    /**
     * Apply a waiting snapshot, if there is one.
     *
     * @return Result<bool> whether anything was applied. A failure here is logged and is
     *                      never fatal, because the database restore already succeeded and
     *                      a boot must not be refused over settings that can be
     *                      re-entered.
     */
    public function applyIfPending(): Result
    {
        $dbPath = $this->mainDatabase->getDatabasePath();

        $applied = LandedRestoreFile::apply($dbPath, SqliteFileSwap::applicableConfigPath($dbPath), $this->applySnapshot(...));
        if ($applied === null) {
            // The overwhelming majority of boots. One is_file() on the hot path.
            return Result::successWithBool(false, 'Nothing waiting.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        @unlink(SqliteFileSwap::applicableServingPath($dbPath));

        return $applied;
    }

    /** @return Result<bool> */
    private function applySnapshot(string $snapshot): Result
    {
        if (trim($snapshot) === '') {
            return Result::successWithBool(false, 'Waiting snapshot was empty.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        $this->logger->verbose('Applying the settings that came with the restored database.', LogCategory::forClass(self::class));

        /** @var list<string> $notes */
        $notes = [];
        // What each connection served before the restore, parked with the database, as the
        // restore in place reads it before its swap. Without it this reads the restored
        // tables, where only a connection whose restored settings differ from its restored
        // row is seen to start.
        $servingBefore = null;
        $brings = ConfigRestoreSection::brings($snapshot);
        if ($brings) {
            $parkedServing = $this->parkedServing();
            $servingBefore = $parkedServing[0] ? $parkedServing[1] : $this->connectionServing->beforeSave();
        }
        $applied = $this->configRestoreSection->apply($snapshot, $notes);
        // The files of each connection the sync turned on or off are dated and its titles merged either way.
        if ($brings) {
            $this->connectionServing->afterSave($servingBefore);
        } else {
            $this->connectionServing->queueConnectionUseRuns();
        }
        foreach ($notes as $note) {
            $this->logger->warning($note, LogCategory::forClass(self::class));
        }
        $this->addToReport($notes);

        if ($applied->isFailure()) {
            return Result::successWithBool(
                false,
                'The restored settings could not be applied: ' . ReaderMessage::of($applied),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $summary = $applied->getValue();

        return Result::successWithBool(true, sprintf(
            'Restored %s and %s from the backup.',
            CountFormatter::withNoun($summary['libraries'], 'library', 'libraries'),
            CountFormatter::withNoun($summary['connections'], 'connection', 'connections'),
        ), LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Adds what the settings' half has to say to the report that waits beside it, which
     * {@see PendingRestoreReport} stores later in this start or in the next one. Both run under one lock. A start
     * that applies the settings again adds nothing twice. A report that cannot be written is put back.
     *
     * @param list<string> $notes
     */
    private function addToReport(array $notes): void
    {
        $path = SqliteFileSwap::applicableReportPath($this->mainDatabase->getDatabasePath());
        $raw = is_file($path) ? @file_get_contents($path) : false;
        $report = $raw === false ? null : Json::decodeValue($raw, $error);
        if ($notes === [] || $raw === false || !is_array($report)) {
            return;
        }
        $report['notes'] = array_values(array_unique([...Cast::toTrimmedNonEmptyStringList($report['notes'] ?? null), ...$notes]));
        $text = Json::encodeValue($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($text !== null && @file_put_contents($path, $text) !== strlen($text)) {
            @file_put_contents($path, $raw);
            $this->logger->warning('The report of the restore does not say what its settings left out.', LogCategory::forClass(self::class));
        }
    }

    /**
     * What each connection served before the restore, read from the file parked beside the
     * database. It goes once the snapshot is applied, so a start that died meanwhile compares
     * with the same one. The first element says whether a usable file was there, and the second
     * is the list, null where the restore could not read it.
     *
     * @return array{bool, list<ServedConnection>|null}
     */
    private function parkedServing(): array
    {
        $path = SqliteFileSwap::applicableServingPath($this->mainDatabase->getDatabasePath());
        if (!is_file($path)) {
            return [false, null];
        }
        $json = @file_get_contents($path);
        $error = null;
        $decoded = is_string($json) ? Json::decodeValue($json, $error) : false;
        if ($decoded === null && $error === null) {
            return [true, null];
        }
        if (!is_array($decoded)) {
            return [false, null];
        }
        $served = [];
        foreach ($decoded as $row) {
            $connection = ServedConnection::fromArray($row);
            if ($connection === null) {
                return [false, null];
            }
            $served[] = $connection;
        }

        return [true, $served];
    }
}
