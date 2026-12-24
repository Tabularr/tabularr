<?php

declare(strict_types=1);

namespace App\Tasks\Triggers;

use App\Auth\ApiTokenRepository;
use App\Auth\ApiTokenService;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\MediaManager\MediaManagerWebhookReaders;
use App\Tasks\Execution\TaskLaunchOptions;
use App\Tasks\Execution\TaskOptionHistory;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Naming\GeneratedName;
use App\Tasks\User\Convert\EditTracks;

/**
 * The stored triggers in `triggers` and their ordered presets in `trigger_task_presets`.
 *
 * Every create and update is validated here, so no caller stores a trigger whose source,
 * task, presets or token cannot fire. A name is unique ignoring case. Edit Tracks takes
 * several ordered presets and every other task at most one. A token must hold
 * {@see ApiTokenService::SCOPE_TRIGGERS_FIRE}, and a null token is a trigger waiting for one.
 */
class TriggerRepository
{
    /** The start of the refusal {@see create()} returns for a uid another trigger holds. */
    public const string UID_TAKEN = 'Another trigger already has the uid ';

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(
        MainDatabase                                 $mainDatabase,
        SqliteRunnerFactory                          $sqliteRunnerFactory,
        LoggerInterface                              $logger,
        private readonly ResultHandler               $resultHandler,
        private readonly TaskRegistry                $taskRegistry,
        private readonly TaskPresetRepository        $taskPresetRepository,
        private readonly ApiTokenRepository          $apiTokenRepository,
        private readonly MediaManagerWebhookReaders  $webhookReaders,
        private readonly TriggerReceiptRepository    $receipts,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($this->db, $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The sources a trigger may name: each media manager webhook type in catalog order, then
     * Bazarr and a script.
     *
     * @return list<string>
     */
    public function sources(): array
    {
        return [...$this->webhookReaders->types(), Trigger::SOURCE_BAZARR, Trigger::SOURCE_SCRIPT];
    }

    /** @return Result<list<Trigger>> */
    public function listAll(): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT * FROM triggers ORDER BY name COLLATE NOCASE ASC',
            [],
            'listAll',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $links = $this->sqliteStatementRunner->fetchAll(
            'SELECT trigger_id, preset_id FROM trigger_task_presets ORDER BY trigger_id ASC, position ASC',
            [],
            'listAll presets',
            LogCategory::forClass(self::class),
        );
        if ($links->isFailure()) {
            return $links;
        }

        $presetIds = [];
        foreach ($links->getValue() as $link) {
            $presetIds[RowCast::int($link['trigger_id'] ?? null)][] = RowCast::int($link['preset_id'] ?? null);
        }
        $triggers = [];
        foreach ($rows->getValue() as $row) {
            $triggers[] = Trigger::fromRow($row, $presetIds[RowCast::int($row['id'] ?? null)] ?? []);
        }

        /** @var Result<list<Trigger>> $result */
        $result = Result::successWithArray($triggers, 'Triggers loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * The trigger with this id, or a file-not-found failure when there is none.
     *
     * @return Result<Trigger>
     */
    public function getById(int $id): Result
    {
        $fetched = $this->sqliteStatementRunner->fetchOne(
            'SELECT * FROM triggers WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'getById',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }
        $row = $fetched->getValue();
        if ($row === null) {
            return Result::fileNotFoundFailure('Trigger not found: ' . $id, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $presetIds = $this->loadPresetIds($id);
        if ($presetIds->isFailure()) {
            return $presetIds;
        }

        /** @var Result<Trigger> $result */
        $result = Result::successWithObject(Trigger::fromRow($row, $presetIds->getValue()), 'Trigger loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * The trigger with this uid, or a file-not-found failure when there is none.
     *
     * @return Result<Trigger>
     */
    public function getByUid(string $uid): Result
    {
        return $this->getByColumn('SELECT id FROM triggers WHERE uid = :value', $uid, 'getByUid');
    }

    /**
     * The trigger whose old hook path a person has not replaced yet, or a file-not-found failure.
     *
     * @return Result<Trigger>
     */
    public function getByRetiredHookPath(string $path): Result
    {
        return $this->getByColumn('SELECT id FROM triggers WHERE retired_hook_path = :value ORDER BY id', $path, 'getByRetiredHookPath');
    }

    /**
     * Whether an app that Setup connected may still call the earlier URL of its trigger.
     *
     * @return Result<bool>
     */
    public function hasRetiredConnectionUrl(): Result
    {
        $any = $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT EXISTS (SELECT 1 FROM triggers WHERE retired_hook_path IS NOT NULL AND connection_config_key IS NOT NULL)',
            [],
            'hasRetiredConnectionUrl',
            LogCategory::forClass(self::class),
        );

        return $any->isFailure() ? $any : Result::successWithBool($any->getValue() === 1);
    }

    /**
     * Records the path the calling app may still call, such as the URL a settings file held, so
     * Settings, Triggers asks for the new one to be copied.
     *
     * @return Result<null>
     */
    public function retireHookPath(int $id, string $path): Result
    {
        $written = $this->sqliteStatementRunner->execute(
            'UPDATE triggers SET retired_hook_path = :path WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER], ':path' => [$path, SQLITE3_TEXT]],
            'retireHookPath',
            LogCategory::forClass(self::class),
        );
        if ($written->isFailure()) {
            return $written;
        }

        return Result::success('Trigger URL marked as changed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Records that the calling app holds the trigger's current URL, so Settings, Triggers stops
     * asking for it to be copied.
     *
     * @return Result<null>
     */
    public function forgetRetiredHookPath(int $id): Result
    {
        $written = $this->sqliteStatementRunner->execute(
            'UPDATE triggers SET retired_hook_path = NULL WHERE id = :id AND retired_hook_path IS NOT NULL',
            [':id' => [$id, SQLITE3_INTEGER]],
            'forgetRetiredHookPath',
            LogCategory::forClass(self::class),
        );
        if ($written->isFailure()) {
            return $written;
        }

        return Result::success('Trigger URL marked as copied.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The trigger whose id one literal query answers for `$value`.
     *
     * @return Result<Trigger>
     */
    private function getByColumn(string $sql, string $value, string $label): Result
    {
        /* sql-identifier: every caller passes a literal */
        $fetched = $this->sqliteStatementRunner->fetchOne($sql, [':value' => [$value, SQLITE3_TEXT]], $label, LogCategory::forClass(self::class));
        if ($fetched->isFailure()) {
            return $fetched;
        }
        $row = $fetched->getValue();
        if ($row === null) {
            return Result::fileNotFoundFailure('Trigger not found: ' . $value, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->getById(RowCast::int($row['id'] ?? null));
    }

    /**
     * The id of the trigger with this name ignoring case, or 0 when there is none. A bundle
     * import upserts on it, because a row id means nothing on another installation.
     *
     * @return Result<int>
     */
    public function findIdByName(string $name): Result
    {
        $fetched = $this->sqliteStatementRunner->fetchOne(
            'SELECT id FROM triggers WHERE name = :name COLLATE NOCASE',
            [':name' => [trim($name), SQLITE3_TEXT]],
            'findIdByName',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }
        $row = $fetched->getValue();

        return Result::successWithInt($row === null ? 0 : RowCast::int($row['id'] ?? null), 'Trigger name looked up.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The trigger Setup made for this connection, or null when there is none.
     *
     * @return Result<Trigger|null>
     */
    public function findByConnectionKey(string $connectionKey): Result
    {
        $fetched = $this->sqliteStatementRunner->fetchOne(
            'SELECT id FROM triggers WHERE connection_config_key = :connection_config_key ORDER BY id ASC',
            [':connection_config_key' => [$connectionKey, SQLITE3_TEXT]],
            'findByConnectionKey',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }
        $row = $fetched->getValue();
        if ($row === null) {
            return Result::successWithNullableObject(null, Trigger::class, 'No trigger for the connection.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->getById(RowCast::int($row['id'] ?? null));
    }

    /**
     * Makes a trigger the one Setup keeps for a connection. Any other trigger that was loses
     * the mark and keeps everything else.
     *
     * @return Result<null>
     */
    public function setConnectionKey(int $id, string $connectionKey): Result
    {
        $written = $this->sqliteStatementRunner->execute(
            'UPDATE triggers SET connection_config_key = CASE WHEN id = :id THEN :connection_config_key END
              WHERE id = :id OR connection_config_key = :connection_config_key',
            [':id' => [$id, SQLITE3_INTEGER], ':connection_config_key' => [$connectionKey, SQLITE3_TEXT]],
            'setConnectionKey',
            LogCategory::forClass(self::class),
        );
        if ($written->isFailure()) {
            return $written;
        }

        return Result::success('Trigger connection stored.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Stores a new trigger after validating every field.
     *
     * A settings import passes `$uid` to keep the one another app's webhook URL holds. A taken
     * uid is an invalid-argument failure, and '' takes a new one.
     *
     * @param list<int> $presetIds in the order they apply
     * @param string|null $connectionKey the connection Setup makes the trigger for
     * @return Result<int> the new trigger's id
     */
    public function create(string $name, string $source, string $taskKey, array $presetIds, ?int $tokenId, bool $isEnabled, string $uid = '', ?string $connectionKey = null): Result
    {
        $name = trim($name);
        $valid = $this->validate($name, $source, $taskKey, $presetIds, $tokenId, 0, $isEnabled)->log($this->resultHandler, __METHOD__);
        if ($valid->isFailure()) {
            return $valid;
        }

        $error = '';
        $uid = TriggerUid::isValid($uid) ? $uid : TriggerUid::generate();
        $id = $this->transactions->runImmediate(function () use ($name, $source, $taskKey, $presetIds, $tokenId, $isEnabled, $uid, $connectionKey, &$error): int|false {
            $taken = $this->sqliteStatementRunner->exists(
                'SELECT 1 FROM triggers WHERE uid = :uid',
                [':uid' => [$uid, SQLITE3_TEXT]],
                'create uid taken',
                LogCategory::forClass(self::class),
            );
            if ($taken->isFailure()) {
                $error = $taken->getMessage();
                return false;
            }
            if ($taken->getValue()) {
                $error = self::UID_TAKEN . $uid;
                return false;
            }
            $inserted = $this->sqliteStatementRunner->execute(
                'INSERT INTO triggers (uid, name, source, task_key, token_id, is_enabled, connection_config_key, name_kind, name_prefix, name_suffix, options_version, created_at, updated_at)
                 VALUES (:uid, :name, :source, :task_key, :token_id, :is_enabled, :connection_config_key, :name_kind, :name_prefix, :name_suffix, :options_version, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)',
                [
                    ...$this->nameBindings($name, $source, $taskKey),
                    ':options_version' => [TaskOptionHistory::VERSION, SQLITE3_INTEGER],
                    ':uid'        => [$uid, SQLITE3_TEXT],
                    ':name'       => [$name, SQLITE3_TEXT],
                    ':source'     => [$source, SQLITE3_TEXT],
                    ':task_key'   => [$taskKey, SQLITE3_TEXT],
                    ':token_id'   => $tokenId === null ? [null, SQLITE3_NULL] : [$tokenId, SQLITE3_INTEGER],
                    ':is_enabled' => [$isEnabled ? 1 : 0, SQLITE3_INTEGER],
                    ':connection_config_key' => $connectionKey === null ? [null, SQLITE3_NULL] : [$connectionKey, SQLITE3_TEXT],
                ],
                'create',
                LogCategory::forClass(self::class),
            );
            if ($inserted->isFailure()) {
                $error = $inserted->getMessage();
                return false;
            }
            $id = $this->db->lastInsertRowID();
            $linked = $this->replacePresetLinks($id, $presetIds);
            if ($linked->isFailure()) {
                $error = $linked->getMessage();
                return false;
            }
            return $id;
        }, 'TriggerRepository create');
        if (!is_int($id)) {
            return $this->writeFailure($error, $name, 0);
        }

        return Result::successWithInt($id, 'Created trigger "' . LogText::name($name) . '".', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Replaces every stored field of a trigger except whether it is enabled. `$switchOff` turns
     * it off in the same write.
     *
     * @param list<int> $presetIds in the order they apply
     * @return Result<null>
     */
    public function update(int $id, string $name, string $source, string $taskKey, array $presetIds, ?int $tokenId, bool $switchOff = false): Result
    {
        $name = trim($name);
        $valid = $this->validate($name, $source, $taskKey, $presetIds, $tokenId, $id, false)->log($this->resultHandler, __METHOD__);
        if ($valid->isFailure()) {
            return $valid;
        }
        // A trigger kept on a task that a trigger can no longer start stays off. So does one that
        // leaves such a task, because it showed as off while its stored switch was still on, and
        // an edit that turned it on would start a trigger nobody saw as on.
        $stored = $this->getById($id)->log($this->resultHandler, __METHOD__);
        $switchOff = $switchOff
            || TriggerTaskRefusal::forTask($this->taskRegistry, $taskKey) !== ''
            || ($stored->isSuccess() && TriggerTaskRefusal::forTask($this->taskRegistry, $stored->getValue()->taskKey) !== '');

        $error = '';
        $updated = $this->transactions->runImmediate(function () use ($id, $name, $source, $taskKey, $presetIds, $tokenId, $switchOff, &$error): int|false {
            $caller = $this->sqliteStatementRunner->exists(
                'SELECT 1 FROM triggers WHERE id = :id AND (token_id IS NOT :token_id OR source <> :source)',
                [
                    ':id'       => [$id, SQLITE3_INTEGER],
                    ':token_id' => $tokenId === null ? [null, SQLITE3_NULL] : [$tokenId, SQLITE3_INTEGER],
                    ':source'   => [$source, SQLITE3_TEXT],
                ],
                'update caller',
                LogCategory::forClass(self::class),
            );
            if ($caller->isFailure()) {
                $error = $caller->getMessage();
                return false;
            }
            if ($caller->getValue() || $switchOff) {
                $this->endRefusals($id);
            }
            $written = $this->sqliteStatementRunner->execute(
                'UPDATE triggers
                    SET name = :name, name_kind = :name_kind, name_prefix = :name_prefix, name_suffix = :name_suffix,
                        source = :source, task_key = :task_key, token_id = :token_id,
                        -- A trigger holds no options, so it keeps the version it was saved in, which
                        -- a default it kept is read from, until it runs another task.
                        options_version = CASE WHEN task_key = :task_key THEN options_version ELSE :options_version END,
                        is_enabled = CASE WHEN :switch_off = 1 THEN 0 ELSE is_enabled END,
                        -- The sentence names the task Tabularr turned the trigger off for, so it
                        -- goes with that task. SQLite reads task_key here as the row held it
                        -- before this statement.
                        off_reason = CASE WHEN task_key <> :task_key THEN NULL ELSE off_reason END,
                        updated_at = CURRENT_TIMESTAMP
                  WHERE id = :id',
                [
                    ...$this->nameBindings($name, $source, $taskKey),
                    ':options_version' => [TaskOptionHistory::VERSION, SQLITE3_INTEGER],
                    ':id'       => [$id, SQLITE3_INTEGER],
                    ':switch_off' => [$switchOff ? 1 : 0, SQLITE3_INTEGER],
                    ':name'     => [$name, SQLITE3_TEXT],
                    ':source'   => [$source, SQLITE3_TEXT],
                    ':task_key' => [$taskKey, SQLITE3_TEXT],
                    ':token_id' => $tokenId === null ? [null, SQLITE3_NULL] : [$tokenId, SQLITE3_INTEGER],
                ],
                'update',
                LogCategory::forClass(self::class),
            );
            if ($written->isFailure()) {
                $error = $written->getMessage();
                return false;
            }
            if ($written->getValue() === 0) {
                $error = 'Trigger not found: ' . $id;
                return false;
            }
            $linked = $this->replacePresetLinks($id, $presetIds);
            if ($linked->isFailure()) {
                $error = $linked->getMessage();
                return false;
            }
            return 1;
        }, 'TriggerRepository update');
        if ($updated === false) {
            return $this->writeFailure($error, $name, $id);
        }

        return Result::success('Updated trigger "' . LogText::name($name) . '".', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Turns off every enabled trigger that uses one of these task presets, and answers with the ones
     * it turned off. A settings import calls it before it gives a preset other options.
     *
     * @param list<int> $presetIds
     * @return Result<array<int, string>> trigger id to name
     */
    public function switchOffUsingPresets(array $presetIds): Result
    {
        if ($presetIds === []) {
            return Result::successWithArray([], 'No preset changed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $in = SqlFragment::placeholders($presetIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT s.id, s.name AS name FROM triggers s
              WHERE s.is_enabled = 1
                AND EXISTS (SELECT 1 FROM trigger_task_presets link
                             WHERE link.trigger_id = s.id AND link.preset_id IN (' . $in->sql . '))
              ORDER BY s.name COLLATE NOCASE ASC',
            $in->bindings,
            'switchOffUsingPresets',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $names = [];
        foreach ($rows->getValue() as $row) {
            $id = RowCast::int($row['id'] ?? null);
            $off = $this->setEnabled($id, false);
            if ($off->isFailure()) {
                return $off;
            }
            $names[$id] = RowCast::string($row['name'] ?? null);
        }

        return Result::successWithArray($names, 'Turned off ' . CountFormatter::withNoun(count($names), 'trigger', 'triggers') . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Turns a trigger off with the sentence its row shows until a person turns it on again.
     *
     * @return Result<mixed>
     */
    public function turnOffWithReason(int $id, string $reason): Result
    {
        return $this->sqliteStatementRunner->execute(
            'UPDATE triggers SET is_enabled = 0, off_reason = :reason, updated_at = CURRENT_TIMESTAMP WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER], ':reason' => [$reason, SQLITE3_TEXT]],
            'turnOffWithReason',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Turns a trigger on or off. A trigger whose task a trigger can no longer start, or whose
     * presets set an option its task refuses on a trigger, is refused when it is turned on, with
     * the sentence its row shows.
     *
     * @return Result<null>
     */
    public function setEnabled(int $id, bool $isEnabled): Result
    {
        if ($isEnabled) {
            $stored = $this->getById($id)->log($this->resultHandler, __METHOD__);
            $refusal = $stored->isSuccess() ? TriggerTaskRefusal::forTask($this->taskRegistry, $stored->getValue()->taskKey) : '';
            if ($refusal === '' && $stored->isSuccess()) {
                $refusal = $this->optionRefusal($stored->getValue());
            }
            if ($refusal !== '') {
                return $this->invalid($refusal);
            }
        }
        $written = $this->sqliteStatementRunner->execute(
            'UPDATE triggers SET is_enabled = :is_enabled, off_reason = CASE WHEN :is_enabled = 1 THEN NULL ELSE off_reason END, updated_at = CURRENT_TIMESTAMP WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER], ':is_enabled' => [$isEnabled ? 1 : 0, SQLITE3_INTEGER]],
            'setEnabled',
            LogCategory::forClass(self::class),
        );
        if ($written->isFailure()) {
            return $written;
        }
        if ($written->getValue() === 0) {
            return Result::fileNotFoundFailure('Trigger not found: ' . $id, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $this->endRefusals($id);

        return Result::success($isEnabled ? 'Trigger enabled.' : 'Trigger disabled.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The sentence for a trigger whose presets set an option its task refuses on a trigger, or
     * an empty string when it refuses none. It reads the presets as they are now, so a preset
     * edited after the trigger was saved is still caught. Presets that cannot be read give no
     * sentence, because the launch refuses those on its own.
     */
    private function optionRefusal(Trigger $trigger): string
    {
        $definition = $this->taskRegistry->get($trigger->taskKey);
        if ($definition === null || !TriggerTaskRefusal::guardsOptions($definition)) {
            return '';
        }
        $presets = $this->taskPresetRepository->getByIdsOrdered($trigger->presetIds)->log($this->resultHandler, __METHOD__);

        return $presets->isSuccess() ? TriggerTaskRefusal::ofOptions($definition, $presets->getValue()) : '';
    }

    /**
     * Deletes a trigger, its preset links and its receipts.
     *
     * @return Result<null>
     */
    public function delete(int $id): Result
    {
        $deleted = $this->sqliteStatementRunner->execute(
            'DELETE FROM triggers WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'delete',
            LogCategory::forClass(self::class),
        );
        if ($deleted->isFailure()) {
            return $deleted;
        }
        if ($deleted->getValue() === 0) {
            return Result::fileNotFoundFailure('Trigger not found: ' . $id, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        // The receipts live in runtime.db, where no foreign key reaches the trigger row.
        $receipts = $this->receipts->deleteForTrigger($id)->log($this->resultHandler, __METHOD__);
        if ($receipts->isFailure()) {
            return $receipts;
        }

        return Result::success('Trigger deleted.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Ends the trigger's run of refused calls, so the health list asks about its new settings.
     * A failure is logged and changes nothing else.
     */
    private function endRefusals(int $id): void
    {
        $this->receipts->endRefusals($id)->log($this->resultHandler, __METHOD__);
    }

    /**
     * @param list<int> $presetIds
     * @param bool $turnsOn Whether the write leaves the trigger on, which a task a trigger can no longer start refuses.
     * @return Result<null>
     */
    private function validate(string $name, string $source, string $taskKey, array $presetIds, ?int $tokenId, int $exceptId, bool $turnsOn): Result
    {
        if ($name === '') {
            return $this->invalid('A trigger name is required.');
        }
        $available = $this->checkNameAvailable($name, $exceptId);
        if ($available->isFailure()) {
            return $available;
        }
        if (!in_array($source, $this->sources(), true)) {
            return $this->invalid('Unknown trigger source "' . $source . '". Supported: ' . implode(', ', $this->sources()) . '.');
        }
        $definition = $this->taskRegistry->get($taskKey);
        if ($definition === null) {
            return $this->invalid('The task ' . $taskKey . ' does not exist.');
        }
        // A trigger runs what Run Task can run. A plan-driven file operation refuses every
        // launch without its plan, and unattended upkeep has nothing to do with a path.
        if (!$definition->startsFromAnotherApp()) {
            return $this->invalid($definition->getLabel() . ' cannot be started by a trigger.');
        }
        // A trigger of a task that a trigger can no longer start may be stored only turned
        // off, as a settings import brings one in, and never turned on.
        $refusal = $turnsOn ? $definition->triggerRefusal() : null;
        if ($refusal !== null) {
            return $this->invalid($refusal);
        }
        if (count($presetIds) > 1 && $taskKey !== $this->taskRegistry->keyFor(EditTracks::class)) {
            return $this->invalid($this->taskRegistry->labelFor($taskKey) . ' takes at most one preset.');
        }
        $presets = $this->taskPresetRepository->getByIdsOrdered($presetIds)->log($this->resultHandler, __METHOD__);
        if ($presets->isFailure()) {
            return $this->invalid(ReaderMessage::of($presets));
        }
        foreach ($presets->getValue() as $preset) {
            if ($preset->taskKey !== $taskKey) {
                return $this->invalid('The preset "' . $preset->presetName . '" belongs to another task.');
            }
        }

        $optionRefusal = TaskLaunchOptions::resolve($definition, $presets->getValue())->refusal;
        if ($optionRefusal !== null) {
            return $this->invalid($optionRefusal);
        }
        // A trigger whose preset sets an option its task refuses on a trigger may be stored
        // only turned off, as a settings import brings one in, and an edit of it is refused.
        $triggerOptionRefusal = $turnsOn || $exceptId !== 0 ? TriggerTaskRefusal::ofOptions($definition, $presets->getValue()) : '';
        if ($triggerOptionRefusal !== '') {
            return $this->invalid($triggerOptionRefusal);
        }

        return $tokenId === null ? Result::success() : $this->validateToken($tokenId);
    }

    /** @return Result<null> */
    private function validateToken(int $tokenId): Result
    {
        $found = $this->apiTokenRepository->findById($tokenId)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return $found;
        }
        $token = $found->getValue();
        if ($token === null || $token->isInternal()) {
            return $this->invalid('API token ' . $tokenId . ' does not exist.');
        }
        if (!$token->isUsable()) {
            return $this->invalid('API token "' . $token->label . '" is revoked or expired.');
        }
        if (!$token->hasScope(ApiTokenService::SCOPE_TRIGGERS_FIRE)) {
            return $this->invalid('API token "' . $token->label . '" lacks the ' . ApiTokenService::SCOPE_TRIGGERS_FIRE . ' scope.');
        }

        return Result::success();
    }

    /** @return Result<null> */
    private function checkNameAvailable(string $name, int $exceptId): Result
    {
        $taken = $this->sqliteStatementRunner->exists(
            'SELECT 1 FROM triggers WHERE name = :name COLLATE NOCASE AND id <> :id',
            [':name' => [$name, SQLITE3_TEXT], ':id' => [$exceptId, SQLITE3_INTEGER]],
            'checkNameAvailable',
            LogCategory::forClass(self::class),
        );
        if ($taken->isFailure()) {
            return $taken;
        }

        return $taken->getValue() ? $this->invalid($this->takenNameMessage($name)) : Result::success();
    }

    /**
     * Reports a failed write, naming the trigger whose name was claimed after validation.
     *
     * @return Result<never>
     */
    private function writeFailure(string $error, string $name, int $exceptId): Result
    {
        if (str_starts_with($error, 'Trigger not found: ')) {
            return Result::fileNotFoundFailure($error, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        if (str_starts_with($error, self::UID_TAKEN)) {
            return $this->invalid($error . '.');
        }
        $available = $this->checkNameAvailable($name, $exceptId)->log($this->resultHandler, __METHOD__);
        if ($available->isInvalidArgumentFailure()) {
            return Result::invalidArgumentFailure($available->getMessage(), LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::databaseFailure($error !== '' ? $error : 'The trigger could not be saved.')->withCategory(LogCategory::forClass(self::class));
    }

    private function takenNameMessage(string $name): string
    {
        return 'A trigger named "' . $name . '" already exists.';
    }

    /**
     * A refused field, logged at notice. The wizard shows the refusal, and a warning line
     * would add a second copy to the Events page.
     *
     * @return Result<never>
     */
    private function invalid(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<list<int>> */
    private function loadPresetIds(int $triggerId): Result
    {
        $fetched = $this->sqliteStatementRunner->fetchAll(
            'SELECT preset_id FROM trigger_task_presets WHERE trigger_id = :trigger_id ORDER BY position ASC',
            [':trigger_id' => [$triggerId, SQLITE3_INTEGER]],
            'loadPresetIds',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }

        /** @var Result<list<int>> $result */
        $result = Result::successWithArray(
            array_map(static fn(array $row): int => RowCast::int($row['preset_id'] ?? null), $fetched->getValue()),
            'Trigger presets loaded.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * @param list<int> $presetIds
     * @return Result<null>
     */
    private function replacePresetLinks(int $triggerId, array $presetIds): Result
    {
        $cleared = $this->sqliteStatementRunner->execute(
            'DELETE FROM trigger_task_presets WHERE trigger_id = :trigger_id',
            [':trigger_id' => [$triggerId, SQLITE3_INTEGER]],
            'replacePresetLinks delete',
            LogCategory::forClass(self::class),
        );
        if ($cleared->isFailure()) {
            return $cleared;
        }
        foreach (array_values($presetIds) as $position => $presetId) {
            $inserted = $this->sqliteStatementRunner->execute(
                'INSERT INTO trigger_task_presets (trigger_id, position, preset_id) VALUES (:trigger_id, :position, :preset_id)',
                [
                    ':trigger_id' => [$triggerId, SQLITE3_INTEGER],
                    ':position'   => [$position, SQLITE3_INTEGER],
                    ':preset_id'  => [$presetId, SQLITE3_INTEGER],
                ],
                'replacePresetLinks insert',
                LogCategory::forClass(self::class),
            );
            if ($inserted->isFailure()) {
                return $inserted;
            }
        }

        return Result::success('Trigger presets replaced.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The bindings of a trigger's name: the name the trigger wizard offers for its source and
     * task, which follows the task's label, or a name a person gave, which nothing changes.
     *
     * @return array<string, array{0: mixed, 1: int}>
     */
    private function nameBindings(string $name, string $source, string $taskKey): array
    {
        $label = $this->taskRegistry->get($taskKey)?->getLabel() ?? '';
        $generated = $label === '' ? null : GeneratedName::ofTrigger($name, Trigger::offeredSourceLabels($source), [$label]);

        return [
            ':name_kind'   => $generated === null ? [null, SQLITE3_NULL] : [$generated->kind->value, SQLITE3_TEXT],
            ':name_prefix' => [$generated->prefix ?? '', SQLITE3_TEXT],
            ':name_suffix' => [$generated->suffix ?? '', SQLITE3_TEXT],
        ];
    }
}
