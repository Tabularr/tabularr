<?php

declare(strict_types=1);

namespace App\Backup;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;

/**
 * The post-restore report: proof, shown once, that the restore actually landed.
 *
 * "Restore complete." is not enough. A restore replaces a multi-gigabyte file and then
 * reloads the page, and every screen it reloads into looks like the screen before it. The
 * media table renders, the settings render and nothing errors. That is also what a restore
 * looks like when it landed an almost-empty database, or landed nothing and left the app
 * reading the file it replaced, which is a bug this codebase has shipped. See
 * docs/DATABASE_RESTORE.md "The report". The user cannot tell those apart from
 * the banner, and this is the operation where being wrong is least recoverable.
 *
 * So the report names numbers that can only be right if the swap landed: how many media
 * files, titles and items the live database holds, how many libraries and connections came
 * back with it, how big the file on disk is, and which backup it came from.
 *
 * The two halves are captured at different times. What the restore did, in
 * {@see RestoreOutcome}, is written by the restore and parked in the runtime directory,
 * because `HX-Refresh` throws away the response that would have carried it, and a process
 * restart does the same on the deferred path. What the database now contains is counted
 * when the report is rendered and never when it is stored. On the deferred path the outcome
 * is written before the swap, so a count taken then describes the database being discarded.
 * Counting at render time describes the database the user is looking at.
 *
 * Dismissal is explicit. Reading the report does not consume it, and {@see dismiss()} does,
 * from the dialog's own button. A report consumed by rendering is lost to a reload that
 * races the modal, or to a second tab, and the moment it is worth anything is the moment
 * after a restore.
 */
class RestoreReportService
{
    /**
     * What the report counts: a label, the table it must find first, and the whole literal
     * statement that counts it.
     *
     * The SQL is spelled out rather than assembled from the table name, so nothing in this
     * class splices an identifier into a statement, and the table sits beside its own query
     * rather than in a second list that can drift. The set is short, because every entry is
     * something a user recognizes and would notice the absence of.
     *
     * @var array<string, array{table: string, sql: string}>
     */
    private const array COUNTS = [
        'Media files'   => ['table' => 'media_files', 'sql' => 'SELECT COUNT(*) FROM media_files'],
        'Titles'        => ['table' => 'media_titles', 'sql' => 'SELECT COUNT(*) FROM media_titles'],
        'Media items'   => ['table' => 'media_items', 'sql' => 'SELECT COUNT(*) FROM media_items'],
        'Libraries'     => ['table' => 'libraries', 'sql' => 'SELECT COUNT(*) FROM libraries'],
        'Connections'   => ['table' => 'connections', 'sql' => 'SELECT COUNT(*) FROM connections'],
        'Settings'      => ['table' => 'app_settings', 'sql' => 'SELECT COUNT(*) FROM app_settings'],
        'Saved presets' => ['table' => 'ui_presets', 'sql' => 'SELECT COUNT(*) FROM ui_presets'],
        'Task presets'  => ['table' => 'task_presets', 'sql' => 'SELECT COUNT(*) FROM task_presets'],
        'Schedules'     => ['table' => 'schedules', 'sql' => 'SELECT COUNT(*) FROM schedules'],
        'Task history'  => ['table' => 'jobs', 'sql' => 'SELECT COUNT(*) FROM jobs'],
        'Title tags'    => ['table' => 'tags', 'sql' => 'SELECT COUNT(*) FROM tags'],
    ];

    public function __construct(
        private readonly string              $reportPath,
        private readonly MainDatabase     $mainDatabase,
        private readonly SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly ResultHandler       $resultHandler,
        private readonly LoggerInterface     $logger,
    ) {}

    /**
     * Park a restore's outcome for the next page render.
     *
     * Best-effort: a report that cannot be written must never turn a completed restore into
     * a failed one. The caller is told so it can log, and nothing else depends on it.
     *
     * @return Result<null>
     */
    public function store(RestoreOutcome $outcome): Result
    {
        $directory = dirname($this->reportPath);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            return Result::fileSystemFailure(
                'Could not create ' . LogText::path($directory) . ' for the restore report.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $json = Json::encodeValue($outcome->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === null) {
            return Result::invalidJsonFailure('Could not encode the restore report for storage.');
        }
        if (@file_put_contents($this->reportPath, $json, LOCK_EX) === false) {
            return Result::fileSystemFailure(
                'Could not write the restore report to ' . LogText::path($this->reportPath) . '.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Restore report stored.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** The outcome waiting to be shown, or null when there is none. */
    public function pendingOutcome(): ?RestoreOutcome
    {
        if (!is_file($this->reportPath)) {
            // Every request that renders the Database page takes this branch. One is_file().
            return null;
        }

        $raw = @file_get_contents($this->reportPath);
        if ($raw === false || trim($raw) === '') {
            return null;
        }

        $payload = Json::decodeValue($raw, $jsonError);
        if (!is_array($payload)) {
            $this->logger->warning(
                LogText::path($this->reportPath) . ' is not readable as a restore report; discarding it.',
                LogCategory::forClass(self::class),
            );
            $this->dismiss();

            return null;
        }

        /** @var array<string, mixed> $payload */
        return RestoreOutcome::fromArray($payload);
    }

    /** Forget the waiting report. It is idempotent, and a report already gone is a success. */
    public function dismiss(): void
    {
        if (is_file($this->reportPath) && !@unlink($this->reportPath)) {
            $this->logger->warning('Could not remove ' . LogText::path($this->reportPath) . '.', LogCategory::forClass(self::class));
        }
    }

    /**
     * The full report to render, or null when no restore is waiting to be reported.
     *
     * @return array{outcome: RestoreOutcome, counts: list<array{label: string, count: int}>,
     *               databasePath: string, databaseBytes: int, schemaVersion: int}|null
     */
    public function pendingReport(): ?array
    {
        $outcome = $this->pendingOutcome();
        if ($outcome === null) {
            return null;
        }

        $databasePath = $this->mainDatabase->getDatabasePath();
        $bytes = is_file($databasePath) ? (int) @filesize($databasePath) : 0;

        return [
            'outcome'       => $outcome,
            'counts'        => $this->liveCounts(),
            'databasePath'  => $databasePath,
            'databaseBytes' => $bytes,
            'schemaVersion' => $this->schemaVersion(),
        ];
    }

    /**
     * Count the live database's user-visible contents.
     *
     * A table that does not exist is skipped rather than reported as zero: a backup written
     * by an older build can be a schema behind until the migration runner catches it up, and
     * "0 title tags" for a table that has not been created yet is a false alarm on the one
     * screen that exists to reassure.
     *
     * @return list<array{label: string, count: int}>
     */
    private function liveCounts(): array
    {
        $db = $this->mainDatabase->getDb();
        $runner = $this->sqliteRunnerFactory->createStatementRunner($db, $this->logger);

        // fetchAll, not fetchColumnList: that one is a *list of ints* helper and would
        // convert every table name to 0.
        $present = $runner->fetchAll(
            "SELECT name FROM sqlite_master WHERE type = 'table'",
            [],
            'table inventory',
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__);
        if ($present->isFailure()) {
            return [];
        }

        $tables = [];
        foreach ($present->getValue() as $row) {
            if (is_array($row)) {
                $tables[Cast::toString($row['name'] ?? '')] = true;
            }
        }

        $counts = [];
        foreach (self::COUNTS as $label => ['table' => $table, 'sql' => $sql]) {
            if (!isset($tables[$table])) {
                continue;
            }
            $count = $runner->fetchScalarInt($sql, [], $label, LogCategory::forClass(self::class))
                ->log($this->resultHandler, __METHOD__);
            if ($count->isFailure()) {
                continue;
            }
            $counts[] = ['label' => $label, 'count' => $count->getValue()];
        }

        return $counts;
    }

    /**
     * The live database's `PRAGMA user_version`. It is reported because a restore is the
     * one operation that can move it backwards, and naming it makes the "migrating to the
     * current schema" line verifiable rather than reassuring.
     */
    private function schemaVersion(): int
    {
        $version = $this->mainDatabase->getDb()->querySingle('PRAGMA user_version');

        return is_int($version) ? $version : 0;
    }
}
