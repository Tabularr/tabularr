<?php

declare(strict_types=1);

namespace App\Backup;

use App\Config\AppSettingsRepository;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Writing\LibrariesAndConnectionsCopy;
use App\Core\Database\LandedRestoreTurn;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteFileSwap;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\ServedConnection;

/**
 * The settings of a restored backup, which wait in the restored database until it is the live one
 * and its schema is current, and are applied then.
 *
 * The restore writes them into the database it is about to put in place, before the swap, see
 * {@see leaveWaiting()}: the backup's config.json snapshot, the connections as they are before the
 * restore, and what each connection serves before it. They travel with that file, so a restore in
 * place, one that waits on Windows for the next start, one whose database a start after a power cut
 * lands, and one whose older database the migration runner updates all apply them the same way, and
 * a restore that is refused or replaced by another never applies another's.
 *
 * They are applied once the schema is current, because a backup from an older version holds
 * tables without the columns a save writes: by the restore in place right after its swap, and
 * otherwise by the start, see {@see applyIfWaiting()}. Each connection keeps what it may change in
 * its service as it was before the restore, because a permission is today's say. The copy of the
 * libraries and the connections is written again from the restored database then.
 */
class RestoredSettings
{
    /** The `app_settings` key of the restored database that holds the waiting settings. */
    public const string KEY = 'restore.waiting_settings';

    public function __construct(
        private readonly AppSettingsRepository $settings,
        private readonly ConfigRestoreSection $configRestoreSection,
        private readonly ConnectionServingSave $connectionServing,
        private readonly ConfigNormalizer $normalizer,
        private readonly MainDatabase $mainDatabase,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly LibrariesAndConnectionsCopy $copy,
    ) {}

    /**
     * Writes the settings into the database a restore is about to put in place, which may be at an
     * older schema: `app_settings` has had the same three columns since the oldest schema a restore
     * takes.
     *
     * @param array<string, array<string, mixed>> $connectionsBefore every connection as it is before the restore, by id
     * @param list<ServedConnection>|null $servingBefore what each connection serves before the restore
     */
    public static function leaveWaiting(SqliteConnection $restored, string $snapshot, array $connectionsBefore, ?array $servingBefore): bool
    {
        $record = Json::encodeValue([
            'snapshot'           => $snapshot,
            'connections_before' => (object) $connectionsBefore,
            'serving_before'     => $servingBefore === null ? null : array_map(static fn(ServedConnection $served): array => $served->toArray(), $servingBefore),
        ]);
        if ($record === null) {
            return false;
        }
        $delete = $restored->prepare('DELETE FROM app_settings WHERE setting_key = :key');
        $insert = $restored->prepare('INSERT INTO app_settings (setting_key, setting_value) VALUES (:key, :value)');
        if ($delete === false || $insert === false) {
            return false;
        }
        $delete->bindValue(':key', self::KEY, SQLITE3_TEXT);
        $insert->bindValue(':key', self::KEY, SQLITE3_TEXT);
        $insert->bindValue(':value', $record, SQLITE3_TEXT);

        return $delete->execute() !== false && $insert->execute() !== false;
    }

    /**
     * Applies the settings a restore left waiting in the live database, if there are any.
     *
     * A start with nothing waiting reads one setting. Every other thread and process of the start
     * waits until they are applied, as {@see LandedRestoreTurn} says, because each goes on to read
     * the settings and to close the restore's report. The notes go into the report that waits beside
     * the database, when there is one, so Restore Complete names what the settings left out.
     *
     * @return Result<array{notes: list<string>, summary: array{libraries: int, connections: int, global: int, keys: int}}|array{}>
     */
    public function applyIfWaiting(): Result
    {
        $read = null;
        $turn = LandedRestoreTurn::take(
            $this->mainDatabase->getDatabasePath(),
            self::KEY,
            function () use (&$read): ?string {
                $read = $this->settings->getByKey(self::KEY)->log($this->resultHandler, __METHOD__);
                $raw = $read->isSuccess() ? Cast::toString($read->getValue()['value'] ?? '') : '';

                return $raw === '' ? null : $raw;
            },
            fn(): bool => $this->settings->softDeleteKeys([self::KEY])->log($this->resultHandler, __METHOD__)->isSuccess(),
            $this->apply(...),
        );
        if ($read instanceof Result && $read->isFailure()) {
            $this->addToReport(['Tabularr could not read the settings of the backup, so they are not applied yet. Restart Tabularr to apply them.']);

            return $read;
        }
        if ($turn === null) {
            return Result::successWithArray([], 'No restored settings wait.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        if ($turn['applied'] === null) {
            $this->addToReport(['The settings of the backup were not applied, because Tabularr stopped each time it began to apply them.']);

            return Result::successWithArray([], 'The restored settings were given up, because ' . $turn['stops'] . ' starts stopped while applying them.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return $turn['applied'];
    }

    /** @return Result<array{notes: list<string>, summary: array{libraries: int, connections: int, global: int, keys: int}}> */
    private function apply(string $raw): Result
    {
        $record = Json::decodeValue($raw, $problem);
        $record = is_array($record) ? $record : [];
        $before = $this->normalizer->normalizeConnections(is_array($record['connections_before'] ?? null) ? $record['connections_before'] : [])
            ->log($this->resultHandler, __METHOD__);

        /** @var list<string> $notes */
        $notes = [];
        $applied = $this->configRestoreSection->apply(
            Cast::toString($record['snapshot'] ?? ''),
            $before->isSuccess() ? $before->getValue() : [],
            $notes,
        )->log($this->resultHandler, __METHOD__);
        // Each connection the restore made serve a library starts it unfilled, and one that
        // serves its first library queues its Update, as a save of the settings does.
        $this->connectionServing->afterSave(self::served($record['serving_before'] ?? null));
        // The restored database holds other libraries and connections than the copy beside
        // config.json, which the Windows installer and a new database read, and a restore whose
        // config.json holds none of them saves nothing that writes it.
        $this->copy->write()->log($this->resultHandler, __METHOD__);
        $this->addToReport($notes);

        $summary = $applied->isSuccess() ? $applied->getValue() : ['libraries' => 0, 'connections' => 0, 'global' => 0, 'keys' => 0];

        return Result::successWithArray(['notes' => $notes, 'summary' => $summary], 'The restored settings were applied.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return list<ServedConnection>|null */
    private static function served(mixed $stored): ?array
    {
        if (!is_array($stored)) {
            return null;
        }
        $served = [];
        foreach ($stored as $row) {
            $connection = ServedConnection::fromArray($row);
            if ($connection === null) {
                return null;
            }
            $served[] = $connection;
        }

        return $served;
    }

    /**
     * Adds the notes to the report that waits beside the database, which {@see PendingRestoreReport}
     * stores later in this start. A report that cannot be written is put back.
     *
     * @param list<string> $notes
     */
    private function addToReport(array $notes): void
    {
        $path = SqliteFileSwap::applicableReportPath($this->mainDatabase->getDatabasePath());
        $raw = $notes === [] || !is_file($path) ? false : @file_get_contents($path);
        $report = $raw === false ? null : Json::decodeValue($raw, $error);
        if ($raw === false || !is_array($report)) {
            return;
        }
        $report['notes'] = array_values(array_unique([...Cast::toTrimmedNonEmptyStringList($report['notes'] ?? null), ...$notes]));
        $text = Json::encodeValue($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($text !== null && @file_put_contents($path, $text) !== strlen($text)) {
            @file_put_contents($path, $raw);
            $this->logger->warning('The report of the restore does not say what its settings left out.', LogCategory::forClass(self::class));
        }
    }
}
