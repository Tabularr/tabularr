<?php

declare(strict_types=1);

namespace App\Config;

use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;

/**
 * @phpstan-type AppSettingRow = array{
 *     setting_key: string,
 *     setting_value: string,
 *     updated_at: string
 * }
 */
class AppSettingsRepository
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly VersionedCache $versionedCache,
        private readonly ResultHandler $resultHandler,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /** @return Result<array<mixed>> */
    public function getAll(): Result
    {
        $this->logger->debug('Loading settings from app_settings.', LogCategory::forClass(self::class));

        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT setting_key, setting_value FROM app_settings WHERE deleted_at IS NULL',
            [],
            'getAll',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $settings = [];
        foreach ($fetchResult->getValue() as $row) {
            /** @var AppSettingRow $row */
            $key = (string) ($row['setting_key'] ?? '');
            if ($key === '') {
                continue;
            }

            $settings[$key] = $this->castValue(
                (string) ($row['setting_value'] ?? ''),
                SettingsRegistry::typeFor($key),
                $key,
            );
        }

        return Result::successWithArray($settings, 'Loaded ' . count($settings) . ' setting(s).', LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<array<mixed>> */
    public function getByKey(string $key): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT setting_key, setting_value FROM app_settings WHERE setting_key = :setting_key AND deleted_at IS NULL',
            [':setting_key' => [$key, SQLITE3_TEXT]],
            'getByKey',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $row = $fetchResult->getValue();
        if ($row === null) {
            return Result::successWithArray([], 'Setting not found for key=' . $key, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        /** @var AppSettingRow $row */
        return Result::successWithArray([
            'key'        => (string) ($row['setting_key'] ?? $key),
            'value'      => $this->castValue((string) ($row['setting_value'] ?? ''), SettingsRegistry::typeFor($key), $key),
            'value_type' => SettingsRegistry::typeFor($key),
        ], 'Setting loaded for key=' . $key, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The stored settings among `$keys`, each by its key and cast to its type, without the ones no
     * row holds. One statement reads them, so settings that {@see upsertTogether()} writes are all of
     * the same write.
     *
     * @param list<string> $keys
     * @return Result<array<string, mixed>>
     */
    public function getByKeys(array $keys): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT setting_key, setting_value FROM app_settings
              WHERE deleted_at IS NULL AND setting_key IN (SELECT value FROM json_each(:keys))',
            [':keys' => [Json::encodeValue($keys) ?? '[]', SQLITE3_TEXT]],
            'getByKeys',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $settings = [];
        foreach ($fetchResult->getValue() as $row) {
            $key = RowCast::string($row['setting_key'] ?? null);
            $settings[$key] = $this->castValue(RowCast::string($row['setting_value'] ?? null), SettingsRegistry::typeFor($key), $key);
        }

        return Result::successWithArray($settings, 'Loaded ' . count($settings) . ' setting(s).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Takes a time-boxed claim on $key atomically, for work exactly one process may do.
     *
     * One statement decides it. The row is written only when nobody holds the key or the
     * holder's deadline has passed, so of several processes arriving together exactly one sees
     * `changes() > 0` and owns the work. It is the arbitration
     * {@see \App\Core\Process\ProcessLeaseRepository::claim()} uses, an atomic conditional
     * UPDATE against a deadline, expressed over `app_settings` for work that belongs to a moment
     * rather than to a long-lived process, so it needs no heartbeat.
     *
     * A read followed by a write cannot substitute. Two FrankenPHP workers boot in the same
     * millisecond, both read that the key is unclaimed, and both proceed, which is the failure
     * this exists to prevent.
     *
     * $ttlSeconds is a crash guard rather than a duration estimate. Nothing releases the claim
     * when the process dies holding it, so the deadline is what lets the work be retried at all.
     * A caller calls {@see releaseClaim()} when it finishes, on success or on failure, so a retry
     * does not have to wait the deadline out.
     *
     * @param int $ttlSeconds How long this claim blocks others. Must exceed the work.
     * @return Result<bool> True when this caller now owns the claim.
     */
    public function claimUntil(string $key, int $ttlSeconds): Result
    {
        $now = time();
        $until = $now + max(1, $ttlSeconds);

        // The ON CONFLICT clause's WHERE is what makes this atomic, because SQLite evaluates
        // the predicate against the row already there inside the same statement, so no reader
        // can observe a gap between the test and the write.
        $stmt = $this->db->prepare(
            "INSERT INTO app_settings (setting_key, setting_value, created_at, updated_at)
             VALUES (:setting_key, :until, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
             ON CONFLICT(setting_key) DO UPDATE SET
                 setting_value = :until,
                 deleted_at = NULL,
                 updated_at = CURRENT_TIMESTAMP
               WHERE CAST(app_settings.setting_value AS INTEGER) <= :now
                  OR app_settings.deleted_at IS NOT NULL",
        );
        if ($stmt === false) {
            return Result::databaseFailure('Failed preparing claim statement: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $stmt->bindValue(':setting_key', $key, SQLITE3_TEXT);
        $stmt->bindValue(':until', (string) $until, SQLITE3_TEXT);
        $stmt->bindValue(':now', $now, SQLITE3_INTEGER);

        if ($this->sqliteStatementRunner->executeWrite($stmt, 'AppSettingsRepository claimUntil') === false) {
            return Result::databaseFailure('Failed claiming key=' . $key . ': ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $won = $this->db->changes() > 0;
        if ($won) {
            $this->versionedCache->bump(CacheNamespace::APP_SETTINGS)->log($this->resultHandler, __METHOD__);
        }

        return Result::successWithBool(
            $won,
            'Claim ' . ($won ? 'won' : 'declined') . ' for key=' . $key,
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Drops a {@see claimUntil()} claim, so the next caller takes it immediately rather than
     * waiting the deadline out.
     *
     * It is unconditional by design, because the claim is a mutex over a moment rather than an
     * ownership record. There is no token to check, and the only caller is the process that just
     * finished the work. Expiring the deadline rather than deleting the row keeps one statement
     * doing the job and leaves the key visible to anyone reading the table.
     *
     * @return Result<bool>
     */
    public function releaseClaim(string $key): Result
    {
        $result = $this->upsertRaw($key, '0');

        // upsertRaw() already invalidated APP_SETTINGS, and bumping again keeps every public
        // write path visibly paired with an invalidation, which is the
        // ConfigWriteMustBumpCacheRule contract and the reasoning upsertJson() above follows. It
        // is gated on the write having happened, so releasing an already-released claim stays
        // free.
        if ($result->isSuccess() && $result->getValue()) {
            $this->versionedCache->bump(CacheNamespace::APP_SETTINGS)->log($this->resultHandler, __METHOD__);
        }

        return $result;
    }

    /**
     * Replaces one exact string value atomically.
     *
     * It is the compare-and-set counterpart to {@see upsertRaw()}. Concurrent callers may both
     * have read `$expected`, and SQLite evaluates the conflict predicate and performs the write
     * as one statement, so only one wins. A missing or soft-deleted row is claimable when
     * `$expected` is empty, which is the first-boot state for an operational marker such as
     * `app.last_seen_version`.
     *
     * @return Result<bool> True when this caller stored the new value.
     */
    public function compareAndSetString(
        string $key,
        string $expected,
        string $value,
    ): Result {
        $stmt = $this->db->prepare(
            "INSERT INTO app_settings (setting_key, setting_value, created_at, updated_at)
             VALUES (:setting_key, :setting_value, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
             ON CONFLICT(setting_key) DO UPDATE SET
                 setting_value = excluded.setting_value,
                 deleted_at = NULL,
                 updated_at = CURRENT_TIMESTAMP
               WHERE app_settings.setting_value <> :setting_value
                 AND ((app_settings.deleted_at IS NOT NULL AND :expected = '')
                   OR (app_settings.deleted_at IS NULL AND app_settings.setting_value = :expected))",
        );
        if ($stmt === false) {
            return Result::databaseFailure(
                'Failed preparing compare-and-set statement: ' . $this->db->lastErrorMsg(),
            )->withCategory(LogCategory::forClass(self::class));
        }

        $stmt->bindValue(':setting_key', $key, SQLITE3_TEXT);
        $stmt->bindValue(':expected', $expected, SQLITE3_TEXT);
        $stmt->bindValue(':setting_value', $value, SQLITE3_TEXT);

        if ($this->sqliteStatementRunner->executeWrite($stmt, 'AppSettingsRepository compareAndSetString') === false) {
            return Result::databaseFailure(
                'Failed comparing and setting key=' . $key . ': ' . $this->db->lastErrorMsg(),
            )->withCategory(LogCategory::forClass(self::class));
        }

        $won = $this->db->changes() > 0;
        if ($won) {
            $this->versionedCache->bump(CacheNamespace::APP_SETTINGS)->log($this->resultHandler, __METHOD__);
        }

        return Result::successWithBool(
            $won,
            'Compare-and-set ' . ($won ? 'won' : 'declined') . ' for key=' . $key,
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param array<int|string, mixed> $value
     * @return Result<bool> True when a row was written, false when it was already current.
     */
    public function upsertJson(string $key, array $value): Result
    {
        $valueJson = Json::encodeStored($value);
        if ($valueJson === null) {
            return Result::invalidJsonFailure('Could not encode app_settings.setting_value as JSON: ' . json_last_error_msg());
        }

        $result = $this->upsertRaw($key, $valueJson);

        // upsertRaw() already invalidates APP_SETTINGS, and bumping again here keeps every
        // public write path visibly paired with a cache invalidation, which is the
        // ConfigWriteMustBumpCacheRule contract. A version bump is monotonic and cheap, so the
        // extra increment on the shared success path costs nothing.
        //
        // It is gated on the write having happened, or it would undo upsertRaw()'s no-op guard
        // for every JSON setting. The bump rather than the INSERT is the expensive half, because
        // it invalidates app_settings for every worker.
        if ($result->isSuccess() && $result->getValue() === true) {
            $this->versionedCache->bump(CacheNamespace::APP_SETTINGS)->log($this->resultHandler, __METHOD__);
        }

        return $result;
    }

    /**
     * Writes a setting and returns whether the store changed. False means the value was already
     * exactly this and nothing was written.
     *
     * Re-writing an identical value is neither free nor rare. Every bump increments a shared
     * counter that invalidates the APP_SETTINGS namespace for every FrankenPHP worker, so each
     * one re-reads all of the roughly 99 settings on its next request.
     * `MediaTableController::rememberedState()` re-saves its six persistent controls on every
     * page load whether or not the user changed anything, which cost six writes, six bumps and
     * two full settings reloads per page to store what was already there. The guard belongs here
     * rather than at that call site, because every caller has the same property: they save state
     * and do not diff it.
     *
     * @return Result<bool> True when a row was written, false when it was already current.
     */
    public function upsertRaw(string $key, string $value): Result
    {
        if ($this->isAlreadyStored($key, $value)) {
            return Result::successWithBool(
                false,
                'Setting already current, no write for key=' . $key,
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $stmt = $this->db->prepare(
            "INSERT INTO app_settings (setting_key, setting_value, created_at, updated_at)
             VALUES (:setting_key, :setting_value, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
             ON CONFLICT(setting_key) DO UPDATE SET
                 setting_value = excluded.setting_value,
                 deleted_at = NULL,
                 updated_at = CURRENT_TIMESTAMP",
        );
        if ($stmt === false) {
            return Result::databaseFailure('Failed preparing upsert statement: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $stmt->bindValue(':setting_key', $key, SQLITE3_TEXT);
        $stmt->bindValue(':setting_value', $value, SQLITE3_TEXT);

        $exec = $this->sqliteStatementRunner->executeWrite($stmt, 'AppSettingsRepository upsertRaw');
        if ($exec === false) {
            return Result::databaseFailure('Failed saving setting key=' . $key . ': ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        // Invalidate the APP_SETTINGS namespace so every FrankenPHP worker re-hydrates Config
        // from the database on its next request rather than serving a boot-time snapshot.
        $this->versionedCache->bump(CacheNamespace::APP_SETTINGS)->log($this->resultHandler, __METHOD__);

        return Result::successWithBool(true, 'Saved setting key=' . $key, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes settings that only mean something together. One statement writes them, so a process
     * that stops and a write that fails leave all the values that were stored or all the new ones.
     *
     * @param array<string, string> $values the values by their keys
     * @return Result<null>
     */
    public function upsertTogether(array $values): Result
    {
        $encoded = Json::encodeValue((object) $values);
        if ($encoded === null) {
            return Result::invalidArgumentFailure('The settings ' . implode(', ', array_keys($values)) . ' hold a value that is not UTF-8 text.')->withCategory(LogCategory::forClass(self::class));
        }
        // SQLite needs the WHERE to tell ON CONFLICT from a join condition.
        $stmt = $this->db->prepare(
            'INSERT INTO app_settings (setting_key, setting_value, created_at, updated_at)
             SELECT key, value, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP FROM json_each(:values) WHERE true
             ON CONFLICT(setting_key) DO UPDATE SET
                 setting_value = excluded.setting_value,
                 deleted_at = NULL,
                 updated_at = CURRENT_TIMESTAMP',
        );
        if ($stmt === false) {
            return Result::databaseFailure('Failed preparing upsert statement: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':values', $encoded, SQLITE3_TEXT);

        if ($this->sqliteStatementRunner->executeWrite($stmt, 'AppSettingsRepository upsertTogether') === false) {
            return Result::databaseFailure('Failed saving settings ' . implode(', ', array_keys($values)) . ': ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $this->versionedCache->bump(CacheNamespace::APP_SETTINGS)->log($this->resultHandler, __METHOD__);

        return Result::success('Saved ' . count($values) . ' setting(s).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Retires settings whose ownership moved out of app_settings.
     *
     * @param list<string> $keys
     * @return Result<int> Number of live rows soft-deleted.
     */
    public function softDeleteKeys(array $keys): Result
    {
        $keys = array_values(array_unique(array_filter(
            array_map(static fn(string $key): string => trim($key), $keys),
            static fn(string $key): bool => $key !== '',
        )));
        if ($keys === []) {
            return Result::successWithInt(0, 'No setting keys to retire.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $placeholders = [];
        foreach (array_keys($keys) as $index) {
            $placeholders[] = ':setting_key_' . $index;
        }

        /* sql-identifier: a run of named placeholders, one per bound setting key */
        $stmt = $this->db->prepare(
            'UPDATE app_settings SET deleted_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP'
            . ' WHERE deleted_at IS NULL AND setting_key IN (' . implode(', ', $placeholders) . ')',
        );
        if ($stmt === false) {
            return Result::databaseFailure('Failed preparing settings retirement: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        foreach ($keys as $index => $key) {
            $stmt->bindValue(':setting_key_' . $index, $key, SQLITE3_TEXT);
        }

        $exec = $this->sqliteStatementRunner->executeWrite($stmt, 'AppSettingsRepository softDeleteKeys');
        if ($exec === false) {
            return Result::databaseFailure('Failed retiring settings: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $deleted = $this->db->changes();
        if ($deleted > 0) {
            $this->versionedCache->bump(CacheNamespace::APP_SETTINGS)->log($this->resultHandler, __METHOD__);
        }

        return Result::successWithInt($deleted, 'Retired ' . $deleted . ' setting(s).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether the row already holds exactly what the caller is about to write.
     *
     * A soft-deleted row never matches, because the upsert's job there is to bring it back.
     *
     * Racing another worker is harmless. Two readers that both conclude nothing changed both skip
     * a write that would have done nothing, and a reader racing a writer at worst performs one
     * redundant write.
     */
    private function isAlreadyStored(string $key, string $value): bool
    {
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT setting_value FROM app_settings WHERE setting_key = :setting_key AND deleted_at IS NULL',
            [':setting_key' => [$key, SQLITE3_TEXT]],
            'isAlreadyStored',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            // The answer is unknown, so it falls through to the write, which is the safe
            // direction.
            $fetchResult->log($this->resultHandler, __METHOD__);
            return false;
        }

        $row = $fetchResult->getValue();
        if ($row === null) {
            return false;
        }

        return RowCast::string($row['setting_value'] ?? null) === $value;
    }

    /** @return Result<array<mixed>> */
    public function listRaw(): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT setting_key, setting_value, updated_at FROM app_settings WHERE deleted_at IS NULL ORDER BY setting_key',
            [],
            'listRaw',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $rows = [];
        foreach ($fetchResult->getValue() as $row) {
            /** @var AppSettingRow $row */
            $key = (string) ($row['setting_key'] ?? '');
            $rows[] = [
                'key'         => $key,
                'value'       => (string) ($row['setting_value'] ?? ''),
                'value_type'  => SettingsRegistry::typeFor($key),
                'category'    => SettingsRegistry::categoryFor($key),
                'description' => '',
                'updated_at'  => (string) ($row['updated_at'] ?? ''),
            ];
        }

        return Result::successWithArray($rows, 'Raw settings listed.', LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
    }

    private function castValue(string $value, string $type, string $key): mixed
    {
        $normalizedType = strtolower(trim($type));

        if ($normalizedType === 'int' || $normalizedType === 'integer') {
            return $value === '' ? null : (int) $value;
        }
        if ($normalizedType === 'float') {
            return $value === '' ? null : (float) $value;
        }
        if ($normalizedType === 'bool' || $normalizedType === 'boolean') {
            if ($value === '') {
                return null;
            }
            $normalizedValue = strtolower(trim($value));
            return in_array($normalizedValue, ['1', 'true', 'yes', 'on'], true);
        }
        if ($normalizedType === 'json') {
            $decoded = trim($value) === '' ? [] : Json::decodeStored($value, $jsonError);
            if (!is_array($decoded)) {
                $this->logger->warning(StoredJsonProblem::row('app_settings', 'setting_value', $key, $jsonError ?? 'Expected an array or object.', 'the stored text'), LogCategory::forClass(self::class));
                $decoded = [];
            }
            return $decoded === [] && trim($value) !== '[]' && trim($value) !== '{}' ? $value : $decoded;
        }

        return $value;
    }
}
