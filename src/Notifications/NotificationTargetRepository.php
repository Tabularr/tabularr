<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;

/**
 * SQL owner for `notification_targets` and `notification_subscriptions`.
 *
 * Every write bumps {@see CacheNamespace::NOTIFICATION_SUBSCRIPTIONS}, because the event kinds
 * an enabled target subscribes to are what a raise reads before it holds an event.
 */
class NotificationTargetRepository
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly VersionedCache $cache,
        private readonly ResultHandler $resultHandler,
        LoggerInterface $logger,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($this->db, $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($this->db, $logger);
    }

    /**
     * Stores a new target and returns its id.
     *
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $secrets
     * @param list<array{remote: string, local: string}> $pathMappings
     * @return Result<int>
     */
    public function create(
        string $name,
        string $kind,
        bool $isEnabled,
        array $settings,
        #[\SensitiveParameter]
        array $secrets,
        array $pathMappings = [],
        ?string $scriptName = null,
        ?string $scriptSha256 = null,
    ): Result {
        $settingsJson = Json::encodeValue((object) $settings);
        $secretsJson = Json::encodeValue((object) $secrets);
        $pathMappingsJson = Json::encodeValue($pathMappings);
        if ($settingsJson === null || $secretsJson === null || $pathMappingsJson === null) {
            return Result::invalidArgumentFailure('The notification target "' . LogText::name($name) . '" has settings that cannot be stored as JSON.', LogLevel::Error)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $inserted = $this->runner->execute(
            'INSERT INTO notification_targets
                (name, kind, is_enabled, settings_json, secrets_json, path_mappings_json, script_name, script_sha256, created_at, updated_at)
             VALUES (:name, :kind, :is_enabled, :settings_json, :secrets_json, :path_mappings_json, :script_name, :script_sha256, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)',
            [
                ':name'               => [trim($name), SQLITE3_TEXT],
                ':kind'               => [$kind, SQLITE3_TEXT],
                ':is_enabled'         => [$isEnabled ? 1 : 0, SQLITE3_INTEGER],
                ':settings_json'      => [$settingsJson, SQLITE3_TEXT],
                ':secrets_json'       => [$secretsJson, SQLITE3_TEXT],
                ':path_mappings_json' => [$pathMappingsJson, SQLITE3_TEXT],
                ':script_name'        => $scriptName === null ? [null, SQLITE3_NULL] : [$scriptName, SQLITE3_TEXT],
                ':script_sha256'      => $scriptSha256 === null ? [null, SQLITE3_NULL] : [$scriptSha256, SQLITE3_TEXT],
            ],
            'create',
            LogCategory::forClass(self::class),
        );
        if ($inserted->isFailure()) {
            return $inserted;
        }
        $id = $this->db->lastInsertRowID();
        $this->bump();

        return Result::successWithInt($id, 'Created notification target "' . LogText::name(trim($name)) . '".', LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Replaces a target's name, settings, secrets and path rules, keeping whether it is
     * enabled. A target that no longer exists is a not-found failure.
     *
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $secrets
     * @param list<array{remote: string, local: string}> $pathMappings
     * @return Result<null>
     */
    public function update(
        int $id,
        string $name,
        array $settings,
        #[\SensitiveParameter]
        array $secrets,
        array $pathMappings,
    ): Result {
        $settingsJson = Json::encodeValue((object) $settings);
        $secretsJson = Json::encodeValue((object) $secrets);
        $pathMappingsJson = Json::encodeValue($pathMappings);
        if ($settingsJson === null || $secretsJson === null || $pathMappingsJson === null) {
            return Result::invalidArgumentFailure('The notification target "' . LogText::name($name) . '" has settings that cannot be stored as JSON.', LogLevel::Error)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $written = $this->runner->execute(
            'UPDATE notification_targets
                SET name = :name, settings_json = :settings_json, secrets_json = :secrets_json,
                    path_mappings_json = :path_mappings_json, updated_at = CURRENT_TIMESTAMP
              WHERE id = :id',
            [
                ':id'                 => [$id, SQLITE3_INTEGER],
                ':name'               => [trim($name), SQLITE3_TEXT],
                ':settings_json'      => [$settingsJson, SQLITE3_TEXT],
                ':secrets_json'       => [$secretsJson, SQLITE3_TEXT],
                ':path_mappings_json' => [$pathMappingsJson, SQLITE3_TEXT],
            ],
            'update',
            LogCategory::forClass(self::class),
        );
        if ($written->isFailure()) {
            return $written;
        }
        if ($written->getValue() === 0) {
            return $this->notFound($id);
        }
        $this->bump();

        return Result::success('Updated notification target "' . LogText::name(trim($name)) . '".', LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Replaces a target's stored secrets alone, as a regenerated signing secret does.
     *
     * @param array<string, mixed> $secrets
     * @return Result<null>
     */
    public function replaceSecrets(int $id, #[\SensitiveParameter] array $secrets): Result
    {
        $written = $this->runner->execute(
            'UPDATE notification_targets SET secrets_json = :secrets_json, updated_at = CURRENT_TIMESTAMP WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER], ':secrets_json' => [Json::encodeValue((object) $secrets) ?? '{}', SQLITE3_TEXT]],
            'replaceSecrets',
            LogCategory::forClass(self::class),
        );
        if ($written->isFailure()) {
            return $written;
        }
        if ($written->getValue() === 0) {
            return $this->notFound($id);
        }

        return Result::success('Replaced the secrets of notification target ' . $id . '.', LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<null> */
    public function setEnabled(int $id, bool $isEnabled): Result
    {
        $written = $this->runner->execute(
            'UPDATE notification_targets SET is_enabled = :is_enabled, updated_at = CURRENT_TIMESTAMP WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER], ':is_enabled' => [$isEnabled ? 1 : 0, SQLITE3_INTEGER]],
            'setEnabled',
            LogCategory::forClass(self::class),
        );
        if ($written->isFailure()) {
            return $written;
        }
        if ($written->getValue() === 0) {
            return $this->notFound($id);
        }
        $this->bump();

        return Result::success($isEnabled ? 'Notification target switched on.' : 'Notification target switched off.', LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Switches a Script target on with the fingerprint the user approves, or off with none,
     * in one write. A stored fingerprint on a target that is off therefore means the sender
     * switched it off because its file changed.
     *
     * @return Result<null>
     */
    public function setScriptEnabled(int $id, bool $isEnabled, ?string $scriptSha256): Result
    {
        $written = $this->runner->execute(
            'UPDATE notification_targets SET is_enabled = :is_enabled, script_sha256 = :script_sha256, updated_at = CURRENT_TIMESTAMP WHERE id = :id',
            [
                ':id'            => [$id, SQLITE3_INTEGER],
                ':is_enabled'    => [$isEnabled ? 1 : 0, SQLITE3_INTEGER],
                ':script_sha256' => $scriptSha256 === null ? [null, SQLITE3_NULL] : [$scriptSha256, SQLITE3_TEXT],
            ],
            'setScriptEnabled',
            LogCategory::forClass(self::class),
        );
        if ($written->isFailure()) {
            return $written;
        }
        if ($written->getValue() === 0) {
            return $this->notFound($id);
        }
        $this->bump();

        return Result::success($isEnabled ? 'Script target switched on.' : 'Script target switched off.', LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Replaces the file a Script target runs and the fingerprint approved for it.
     *
     * @return Result<null>
     */
    public function replaceScript(int $id, ?string $scriptName, ?string $scriptSha256): Result
    {
        $written = $this->runner->execute(
            'UPDATE notification_targets SET script_name = :script_name, script_sha256 = :script_sha256, updated_at = CURRENT_TIMESTAMP WHERE id = :id',
            [
                ':id'            => [$id, SQLITE3_INTEGER],
                ':script_name'   => $scriptName === null ? [null, SQLITE3_NULL] : [$scriptName, SQLITE3_TEXT],
                ':script_sha256' => $scriptSha256 === null ? [null, SQLITE3_NULL] : [$scriptSha256, SQLITE3_TEXT],
            ],
            'replaceScript',
            LogCategory::forClass(self::class),
        );
        if ($written->isFailure()) {
            return $written;
        }
        if ($written->getValue() === 0) {
            return $this->notFound($id);
        }

        return Result::success('Replaced the script of notification target ' . $id . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Switches a Script target off because its file no longer matches `$approvedSha256`,
     * keeping that fingerprint so the health check can say why. It answers whether it
     * switched the target off, which it does only while the target is on with that
     * fingerprint.
     *
     * @return Result<bool>
     */
    public function switchOffChangedScript(int $id, string $approvedSha256): Result
    {
        $written = $this->runner->execute(
            'UPDATE notification_targets SET is_enabled = 0, updated_at = CURRENT_TIMESTAMP
              WHERE id = :id AND is_enabled = 1 AND script_sha256 = :script_sha256',
            [':id' => [$id, SQLITE3_INTEGER], ':script_sha256' => [$approvedSha256, SQLITE3_TEXT]],
            'switchOffChangedScript',
            LogCategory::forClass(self::class),
        );
        if ($written->isFailure()) {
            return $written;
        }
        if ($written->getValue() > 0) {
            $this->bump();
        }

        return Result::successWithBool($written->getValue() > 0, 'Checked the script of notification target ' . $id . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes a target and its subscriptions. Its deliveries live in runtime.db, where no
     * foreign key reaches the row, so the caller deletes them.
     *
     * @return Result<null>
     */
    public function delete(int $id): Result
    {
        $deleted = $this->runner->execute(
            'DELETE FROM notification_targets WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'delete',
            LogCategory::forClass(self::class),
        );
        if ($deleted->isFailure()) {
            return $deleted;
        }
        if ($deleted->getValue() === 0) {
            return $this->notFound($id);
        }
        $this->bump();

        return Result::success('Notification target deleted.', LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The id of the target with this name, ignoring case, or 0 when none has it.
     *
     * @return Result<int>
     */
    public function findIdByName(string $name): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT id FROM notification_targets WHERE name = :name COLLATE NOCASE',
            [':name' => [trim($name), SQLITE3_TEXT]],
            'findIdByName',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();

        return Result::successWithInt($found === null ? 0 : RowCast::int($found['id'] ?? null), 'Notification target name looked up.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Replaces the event types a target receives, each with its conditions.
     *
     * @param array<string, array<string, mixed>> $conditionsByKind event kind => conditions
     * @return Result<null>
     */
    public function replaceSubscriptions(int $targetId, array $conditionsByKind): Result
    {
        $error = '';
        $replaced = $this->transactions->runImmediate(function () use ($targetId, $conditionsByKind, &$error): bool {
            $deleted = $this->runner->execute(
                'DELETE FROM notification_subscriptions WHERE target_id = :target_id',
                [':target_id' => [$targetId, SQLITE3_INTEGER]],
                'replaceSubscriptions delete',
                LogCategory::forClass(self::class),
            );
            if ($deleted->isFailure()) {
                $error = $deleted->getMessage();
                return false;
            }
            foreach ($conditionsByKind as $kind => $conditions) {
                $inserted = $this->runner->execute(
                    'INSERT INTO notification_subscriptions (target_id, event_kind, conditions_json)
                     VALUES (:target_id, :event_kind, :conditions_json)',
                    [
                        ':target_id'       => [$targetId, SQLITE3_INTEGER],
                        ':event_kind'      => [$kind, SQLITE3_TEXT],
                        ':conditions_json' => [Json::encodeValue((object) $conditions) ?? '{}', SQLITE3_TEXT],
                    ],
                    'replaceSubscriptions insert',
                    LogCategory::forClass(self::class),
                );
                if ($inserted->isFailure()) {
                    $error = $inserted->getMessage();
                    return false;
                }
            }

            return true;
        }, 'NotificationTargetRepository replaceSubscriptions');
        if ($replaced !== true) {
            return Result::databaseFailure('Could not save the events of notification target ' . $targetId . ': ' . $error)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $this->bump();

        return Result::success('Saved the events of notification target ' . $targetId . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<NotificationTarget|null> */
    public function find(int $id): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT * FROM notification_targets WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'find target',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();

        return Result::successWithNullableObject(
            $found === null ? null : NotificationTarget::fromRow($found),
            NotificationTarget::class,
            'Notification target read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every target, by name.
     *
     * @return Result<list<NotificationTarget>>
     */
    public function all(): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT * FROM notification_targets ORDER BY name COLLATE NOCASE, id',
            [],
            'all',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        /** @var Result<list<NotificationTarget>> $result */
        $result = Result::successWithArray(
            array_map(NotificationTarget::fromRow(...), $rows->getValue()),
            'Notification targets read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Every subscription of an enabled target.
     *
     * @return Result<list<NotificationSubscription>>
     */
    public function enabledSubscriptions(): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT s.target_id, s.event_kind, s.conditions_json
               FROM notification_subscriptions s
               JOIN notification_targets t ON t.id = s.target_id
              WHERE t.is_enabled = 1
              ORDER BY s.target_id, s.event_kind',
            [],
            'enabledSubscriptions',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        /** @var Result<list<NotificationSubscription>> $result */
        $result = Result::successWithArray(
            array_map(NotificationSubscription::fromRow(...), $rows->getValue()),
            'Notification subscriptions read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Every target's subscriptions, switched off or not, by target id and then event kind.
     *
     * @return Result<array<int, array<string, array<string, mixed>>>>
     */
    public function subscriptionsByTarget(): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT target_id, event_kind, conditions_json FROM notification_subscriptions ORDER BY target_id, event_kind',
            [],
            'subscriptionsByTarget',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $byTarget = [];
        foreach ($rows->getValue() as $row) {
            $subscription = NotificationSubscription::fromRow($row);
            $byTarget[$subscription->targetId][$subscription->eventKind] = $subscription->conditions;
        }

        /** @var Result<array<int, array<string, array<string, mixed>>>> $result */
        $result = Result::successWithArray($byTarget, 'Notification subscriptions read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Whether an enabled target subscribes to this type.
     *
     * The answer is cached until a write bumps the namespace. A read that fails answers true
     * and is not cached, so the event is held and the flush decides with a fresh read.
     */
    public function isWanted(NotificationEventType $type): bool
    {
        /** @var list<string>|null $kinds */
        $kinds = $this->cache->get(
            CacheNamespace::NOTIFICATION_SUBSCRIPTIONS,
            'wanted_kinds',
            fn(): ?array => $this->loadWantedKinds(),
            static fn(mixed $loaded): bool => $loaded !== null,
        );

        return $kinds === null || in_array($type->value, $kinds, true);
    }

    /** @return list<string>|null */
    private function loadWantedKinds(): ?array
    {
        $rows = $this->runner->fetchAll(
            'SELECT DISTINCT s.event_kind
               FROM notification_subscriptions s
               JOIN notification_targets t ON t.id = s.target_id
              WHERE t.is_enabled = 1',
            [],
            'loadWantedKinds',
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure()) {
            return null;
        }

        return array_values(array_map(static fn(array $row): string => RowCast::string($row['event_kind'] ?? null), $rows->getValue()));
    }

    /** @return Result<never> */
    private function notFound(int $id): Result
    {
        return Result::fileNotFoundFailure('Notification target not found: ' . $id, LogLevel::Notice)
            ->withCategory(LogCategory::forClass(self::class));
    }

    private function bump(): void
    {
        $this->cache->bump(CacheNamespace::NOTIFICATION_SUBSCRIPTIONS)->log($this->resultHandler, __METHOD__);
    }
}
