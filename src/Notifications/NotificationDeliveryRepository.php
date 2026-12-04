<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\DueTime;
use App\Core\Utils\RowCast;

/**
 * SQL owner for `runtime.notification_deliveries`, the notifications waiting to be sent and
 * the log of those sent.
 *
 * The rows live in runtime.db, because the app produces them about itself. Losing the file
 * loses the pending deliveries and the log, and no configuration.
 */
class NotificationDeliveryRepository
{
    /**
     * The id of each queue's oldest open delivery. A target's events form one queue, and each
     * test is a queue of its own.
     */
    private const string HEADS_SQL = 'SELECT MIN(id) AS head_id FROM "runtime"."notification_deliveries"
                      WHERE state IN (:pending, :claimed)
                      GROUP BY target_id, CASE WHEN event_kind = :test THEN id ELSE 0 END';

    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface $logger,
    ) {
        $db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($db, $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($db, $logger);
    }

    /**
     * Writes one flush's drafts in one transaction on runtime.db alone.
     *
     * A sendable draft is written pending and due at once while its target holds fewer than
     * {@see SettingsRegistry::NOTIFICATIONS_PENDING_PER_TARGET_LIMIT} pending or claimed rows
     * and every target together fewer than
     * {@see SettingsRegistry::NOTIFICATIONS_PENDING_TOTAL_LIMIT}.
     * Past either it is dropped and counted. A refused draft is written failed with its reason.
     * A second draft for the same event and target is ignored.
     *
     * @param list<NotificationDeliveryDraft> $drafts
     * @return Result<NotificationDeliveryWrite>
     */
    public function insertDrafts(array $drafts): Result
    {
        if ($drafts === []) {
            return Result::successWithObject(new NotificationDeliveryWrite(0, [], 0), 'No notifications to write.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $error = '';
        $written = $this->transactions->runImmediateOn('runtime', 'notification_deliveries', function () use ($drafts, &$error): NotificationDeliveryWrite|false {
            $waiting = $this->pendingByTarget();
            if ($waiting->isFailure()) {
                $error = $waiting->getMessage();
                return false;
            }
            $pending = $waiting->getValue();
            $total = array_sum($pending);
            $now = DbClock::now();
            $count = 0;
            $droppedByTarget = [];
            $droppedOverall = 0;
            foreach ($drafts as $draft) {
                if ($draft->refusal === null) {
                    $held = $pending[$draft->targetId] ?? 0;
                    if ($held >= SettingsRegistry::NOTIFICATIONS_PENDING_PER_TARGET_LIMIT) {
                        $droppedByTarget[$draft->targetId] ??= ['name' => $draft->targetName, 'dropped' => 0];
                        $droppedByTarget[$draft->targetId]['dropped']++;
                        continue;
                    }
                    if ($total >= SettingsRegistry::NOTIFICATIONS_PENDING_TOTAL_LIMIT) {
                        $droppedOverall++;
                        continue;
                    }
                }
                $inserted = $this->insert($draft, $now);
                if ($inserted->isFailure()) {
                    $error = $inserted->getMessage();
                    return false;
                }
                if ($inserted->getValue() === 0) {
                    continue;
                }
                $count++;
                if ($draft->refusal === null) {
                    $pending[$draft->targetId] = ($pending[$draft->targetId] ?? 0) + 1;
                    $total++;
                }
            }

            return new NotificationDeliveryWrite($count, $droppedByTarget, $droppedOverall);
        }, 'NotificationDeliveryRepository insertDrafts');
        if (!$written instanceof NotificationDeliveryWrite) {
            return Result::databaseFailure('Could not write ' . count($drafts) . ' notifications: ' . $error)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject($written, 'Wrote ' . $written->written . ' notifications.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * A target's newest deliveries, newest first.
     *
     * @return Result<list<NotificationDelivery>>
     */
    public function listForTarget(int $targetId, int $limit): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT * FROM "runtime"."notification_deliveries" WHERE target_id = :target_id ORDER BY id DESC LIMIT :limit',
            [
                ':target_id' => [$targetId, SQLITE3_INTEGER],
                ':limit'     => [max(1, $limit), SQLITE3_INTEGER],
            ],
            'listForTarget',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        /** @var Result<list<NotificationDelivery>> $result */
        $result = Result::successWithArray(
            array_map(NotificationDelivery::fromRow(...), $rows->getValue()),
            'Notification deliveries read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Each target's newest delivery, by target id, which the Notifications page lists beside
     * the target.
     *
     * @return Result<array<int, NotificationDelivery>>
     */
    public function latestByTarget(): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT * FROM "runtime"."notification_deliveries"
              WHERE id IN (SELECT MAX(id) FROM "runtime"."notification_deliveries" GROUP BY target_id)',
            [],
            'latestByTarget',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $byTarget = [];
        foreach ($rows->getValue() as $row) {
            $delivery = NotificationDelivery::fromRow($row);
            $byTarget[$delivery->targetId] = $delivery;
        }

        /** @var Result<array<int, NotificationDelivery>> $result */
        $result = Result::successWithArray($byTarget, 'Newest notification deliveries read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Deletes every delivery of a deleted target, its log included.
     *
     * @return Result<int> the rows deleted
     */
    public function deleteForTarget(int $targetId): Result
    {
        return $this->runner->execute(
            'DELETE FROM "runtime"."notification_deliveries" WHERE target_id = :target_id',
            [':target_id' => [$targetId, SQLITE3_INTEGER]],
            'deleteForTarget',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The oldest open delivery of each target's events, and every open test, when it is due by
     * `$now`, oldest first.
     *
     * A target's later events wait behind its oldest open one, so each receiver sees its events
     * in order. A test belongs to no order, so it never waits behind an event that waits to be
     * tried again, nor an event behind it. A claimed head is due once its claim lapses, because
     * a claim moves `next_attempt_at` to the moment it is abandoned.
     *
     * @return Result<list<NotificationDelivery>>
     */
    public function dueHeads(string $now, int $limit): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT d.* FROM "runtime"."notification_deliveries" d
               JOIN (' . self::HEADS_SQL . ') h ON h.head_id = d.id
              WHERE ' . DueTime::condition('d.next_attempt_at', ':now', self::longestWaitSeconds())->sql . '
              ORDER BY d.id
              LIMIT :limit',
            [
                ':pending' => [NotificationDeliveryState::Pending->value, SQLITE3_TEXT],
                ':claimed' => [NotificationDeliveryState::Claimed->value, SQLITE3_TEXT],
                ':test'    => [NotificationEventType::Test->value, SQLITE3_TEXT],
                ':now'     => [$now, SQLITE3_TEXT],
                ':limit'   => [max(1, $limit), SQLITE3_INTEGER],
            ],
            'dueHeads',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        /** @var Result<list<NotificationDelivery>> $result */
        $result = Result::successWithArray(
            array_map(NotificationDelivery::fromRow(...), $rows->getValue()),
            'Due notification deliveries read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * When the earliest head of any target falls due, as a Unix time, or null when no
     * delivery is open. A head due farther ahead than any wait is due at `$now`.
     *
     * @return Result<int|null>
     */
    public function nextHeadDueAt(?int $now = null): Result
    {
        $now ??= time();
        $row = $this->runner->fetchOne(
            'SELECT MIN(d.next_attempt_at) AS due_at FROM "runtime"."notification_deliveries" d
               JOIN (' . self::HEADS_SQL . ') h ON h.head_id = d.id',
            [
                ':pending' => [NotificationDeliveryState::Pending->value, SQLITE3_TEXT],
                ':claimed' => [NotificationDeliveryState::Claimed->value, SQLITE3_TEXT],
                ':test'    => [NotificationEventType::Test->value, SQLITE3_TEXT],
            ],
            'nextHeadDueAt',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $dueAt = RowCast::nullableString(($row->getValue() ?? [])['due_at'] ?? null);

        $at = $dueAt === null ? null : DbClock::parse($dueAt);
        // A due time farther ahead than any wait was set while the clock ran ahead, and it is due now.
        if ($at !== null && $at > $now && DueTime::isDue($at, $now, self::longestWaitSeconds())) {
            $at = $now;
        }

        return Result::successWithNullableInt(
            $at,
            'Next notification due time read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Claims one delivery for this sender, and returns whether the claim won.
     *
     * One guarded UPDATE decides it. A pending row is claimable once it is due, and a claimed
     * row once its claim is older than `$abandonedBefore`, which the caller derives from the
     * row's target's time limit and the margin. The claim moves `next_attempt_at` to
     * `$heldUntil`, the moment it is abandoned, so a lapsed claim reads as due. Two senders
     * that race for one row cannot both see a change, so no lock decides who sends it.
     *
     * @return Result<bool>
     */
    public function claim(int $id, #[\SensitiveParameter] string $token, int $pid, string $now, string $abandonedBefore, string $heldUntil): Result
    {
        $claimed = $this->runner->execute(
            'UPDATE "runtime"."notification_deliveries"
                SET state = :claimed, claim_token = :token, claimed_pid = :pid, claimed_at = :now,
                    next_attempt_at = :held_until
              WHERE id = :id
                AND ((state = :pending AND ' . DueTime::condition('next_attempt_at', ':now', self::longestWaitSeconds())->sql . ')
                  OR (state = :claimed AND (claimed_at <= :abandoned_before OR ' . DueTime::setBack('claimed_at', ':now', self::longestWaitSeconds())->sql . ')))',
            [
                ':claimed'          => [NotificationDeliveryState::Claimed->value, SQLITE3_TEXT],
                ':pending'          => [NotificationDeliveryState::Pending->value, SQLITE3_TEXT],
                ':token'            => [$token, SQLITE3_TEXT],
                ':pid'              => [$pid, SQLITE3_INTEGER],
                ':now'              => [$now, SQLITE3_TEXT],
                ':held_until'       => [$heldUntil, SQLITE3_TEXT],
                ':abandoned_before' => [$abandonedBefore, SQLITE3_TEXT],
                ':id'               => [$id, SQLITE3_INTEGER],
            ],
            'claim',
            LogCategory::forClass(self::class),
        );
        if ($claimed->isFailure()) {
            return $claimed;
        }

        return Result::successWithBool($claimed->getValue() === 1, 'Notification delivery ' . $id . ' claim evaluated.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes how an attempt ended, and returns whether this sender still held the claim.
     *
     * The update matches the claim's token, so a sender whose claim lapsed and was taken by
     * another cannot overwrite the other's result. `$failingAt` dates an attempt the receiver
     * failed, and the row keeps the first such date as `failing_since`.
     *
     * @return Result<bool>
     */
    public function finish(int $id, #[\SensitiveParameter] string $token, NotificationAttempt $attempt, ?string $failingAt = null): Result
    {
        $finished = $this->runner->execute(
            'UPDATE "runtime"."notification_deliveries"
                SET state = :state, attempts = attempts + :counted, next_attempt_at = :next_attempt_at,
                    last_status = :last_status, last_error = :last_error, duration_ms = :duration_ms,
                    finished_at = :finished_at, claim_token = NULL,
                    failing_since = COALESCE(failing_since, :failing_at)
              WHERE id = :id AND state = :claimed AND claim_token = :token',
            [
                ':failing_at'      => $failingAt === null ? [null, SQLITE3_NULL] : [$failingAt, SQLITE3_TEXT],
                ':state'           => [$attempt->state->value, SQLITE3_TEXT],
                ':counted'         => [$attempt->counted ? 1 : 0, SQLITE3_INTEGER],
                ':next_attempt_at' => $attempt->nextAttemptAt === null ? [null, SQLITE3_NULL] : [$attempt->nextAttemptAt, SQLITE3_TEXT],
                ':last_status'     => $attempt->status === null ? [null, SQLITE3_NULL] : [$attempt->status, SQLITE3_INTEGER],
                ':last_error'      => $attempt->error === null ? [null, SQLITE3_NULL] : [$attempt->error, SQLITE3_TEXT],
                ':duration_ms'     => $attempt->durationMs === null ? [null, SQLITE3_NULL] : [$attempt->durationMs, SQLITE3_INTEGER],
                ':finished_at'     => $attempt->finishedAt === null ? [null, SQLITE3_NULL] : [$attempt->finishedAt, SQLITE3_TEXT],
                ':id'              => [$id, SQLITE3_INTEGER],
                ':claimed'         => [NotificationDeliveryState::Claimed->value, SQLITE3_TEXT],
                ':token'           => [$token, SQLITE3_TEXT],
            ],
            'finish',
            LogCategory::forClass(self::class),
        );
        if ($finished->isFailure()) {
            return $finished;
        }

        return Result::successWithBool($finished->getValue() === 1, 'Notification delivery ' . $id . ' attempt written.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Makes a target's waiting deliveries due at `$now` and clears their failing time, once a
     * delivery to it succeeded, so a receiver that came back gets its backlog at once rather
     * than after the longest wait. A delivery in flight is left to its sender.
     *
     * @return Result<int> the rows released
     */
    public function releaseWaiting(int $targetId, string $now): Result
    {
        return $this->runner->execute(
            'UPDATE "runtime"."notification_deliveries"
                SET next_attempt_at = CASE WHEN next_attempt_at > :now THEN :now ELSE next_attempt_at END,
                    failing_since = NULL
              WHERE target_id = :target_id AND state = :pending
                AND (next_attempt_at > :now OR failing_since IS NOT NULL)',
            [
                ':now'       => [$now, SQLITE3_TEXT],
                ':target_id' => [$targetId, SQLITE3_INTEGER],
                ':pending'   => [NotificationDeliveryState::Pending->value, SQLITE3_TEXT],
            ],
            'releaseWaiting',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Hands a target's open deliveries the time its attempts began to fail, when a delivery
     * that was failing since then fails for good, so the next one in line keeps the target's
     * failing time rather than starting its own.
     *
     * @return Result<int> the rows written
     */
    public function carryFailingSince(int $targetId, string $failingSince): Result
    {
        return $this->runner->execute(
            'UPDATE "runtime"."notification_deliveries"
                SET failing_since = :since
              WHERE target_id = :target_id AND state IN (:pending, :claimed)
                AND (failing_since IS NULL OR failing_since > :since)',
            [
                ':since'     => [$failingSince, SQLITE3_TEXT],
                ':target_id' => [$targetId, SQLITE3_INTEGER],
                ':pending'   => [NotificationDeliveryState::Pending->value, SQLITE3_TEXT],
                ':claimed'   => [NotificationDeliveryState::Claimed->value, SQLITE3_TEXT],
            ],
            'carryFailingSince',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Whether any delivery finished before `$cutoff`, so a prune has work.
     *
     * @return Result<bool>
     */
    public function hasFinishedBefore(string $cutoff): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT 1 AS found FROM "runtime"."notification_deliveries"
              WHERE state IN (:delivered, :failed) AND finished_at < :cutoff',
            [
                ':delivered' => [NotificationDeliveryState::Delivered->value, SQLITE3_TEXT],
                ':failed'    => [NotificationDeliveryState::Failed->value, SQLITE3_TEXT],
                ':cutoff'    => [$cutoff, SQLITE3_TEXT],
            ],
            'hasFinishedBefore',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }

        return Result::successWithBool($row->getValue() !== null, 'Old notification deliveries looked for.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes the deliveries that finished before `$cutoff`, and each target's finished
     * deliveries past its newest `$keptPerTarget`. An open delivery is never pruned.
     *
     * @return Result<int> the rows deleted
     */
    public function prune(string $cutoff, int $keptPerTarget): Result
    {
        $finished = [
            ':delivered' => [NotificationDeliveryState::Delivered->value, SQLITE3_TEXT],
            ':failed'    => [NotificationDeliveryState::Failed->value, SQLITE3_TEXT],
        ];
        $old = $this->runner->execute(
            'DELETE FROM "runtime"."notification_deliveries"
              WHERE state IN (:delivered, :failed) AND finished_at < :cutoff',
            $finished + [':cutoff' => [$cutoff, SQLITE3_TEXT]],
            'prune old',
            LogCategory::forClass(self::class),
        );
        if ($old->isFailure()) {
            return $old;
        }
        $surplus = $this->runner->execute(
            'DELETE FROM "runtime"."notification_deliveries" WHERE id IN (
                SELECT id FROM (
                    SELECT id, ROW_NUMBER() OVER (PARTITION BY target_id ORDER BY id DESC) AS newest
                      FROM "runtime"."notification_deliveries"
                     WHERE state IN (:delivered, :failed)
                ) WHERE newest > :kept
             )',
            $finished + [':kept' => [max(1, $keptPerTarget), SQLITE3_INTEGER]],
            'prune surplus',
            LogCategory::forClass(self::class),
        );
        if ($surplus->isFailure()) {
            return $surplus;
        }
        $deleted = $old->getValue() + $surplus->getValue();

        return Result::successWithInt($deleted, 'Pruned ' . $deleted . ' notification deliveries.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The enabled targets that are failing, each with its newest error and the time its open
     * deliveries began to fail, by target name.
     *
     * A target is failing when one of its unsent deliveries has been failing since
     * `$failingBefore` or earlier, or when its newest `$streak` sent deliveries all failed,
     * which catches a receiver whose answers fail at once and leave nothing waiting. A delivery
     * refused at the flush was never sent and says nothing about the receiver, so it is left
     * out of the streak.
     *
     * @return Result<list<array{targetId: int, name: string, error: string, failingSince: ?string}>>
     */
    public function failingTargets(int $streak, string $failingBefore): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT t.id AS target_id, t.name AS name, o.failing_since AS failing_since,
                    (SELECT e.last_error FROM "runtime"."notification_deliveries" e
                      WHERE e.target_id = t.id AND e.attempts > 0 AND e.last_error IS NOT NULL
                      ORDER BY e.id DESC LIMIT 1) AS last_error
               FROM "main"."notification_targets" t
               LEFT JOIN (
                    SELECT target_id, MIN(failing_since) AS failing_since
                      FROM "runtime"."notification_deliveries"
                     WHERE state IN (:pending, :claimed) AND failing_since IS NOT NULL
                     GROUP BY target_id
               ) o ON o.target_id = t.id AND o.failing_since <= :failing_before
               LEFT JOIN (
                    SELECT target_id
                      FROM (
                            SELECT target_id, state,
                                   ROW_NUMBER() OVER (PARTITION BY target_id ORDER BY id DESC) AS newest
                              FROM "runtime"."notification_deliveries"
                             WHERE state IN (:delivered, :failed) AND attempts > 0
                      )
                     WHERE newest <= :streak
                     GROUP BY target_id
                    HAVING COUNT(*) = :streak AND SUM(state = :failed) = :streak
               ) f ON f.target_id = t.id
              WHERE t.is_enabled = 1 AND (o.target_id IS NOT NULL OR f.target_id IS NOT NULL)
              ORDER BY t.name COLLATE NOCASE, t.id',
            [
                ':pending'        => [NotificationDeliveryState::Pending->value, SQLITE3_TEXT],
                ':claimed'        => [NotificationDeliveryState::Claimed->value, SQLITE3_TEXT],
                ':delivered'      => [NotificationDeliveryState::Delivered->value, SQLITE3_TEXT],
                ':failed'         => [NotificationDeliveryState::Failed->value, SQLITE3_TEXT],
                ':streak'         => [max(1, $streak), SQLITE3_INTEGER],
                ':failing_before' => [$failingBefore, SQLITE3_TEXT],
            ],
            'failingTargets',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $failing = [];
        foreach ($rows->getValue() as $row) {
            $failing[] = [
                'targetId' => RowCast::int($row['target_id'] ?? null),
                'name'     => RowCast::string($row['name'] ?? null),
                'error'    => RowCast::nullableString($row['last_error'] ?? null) ?? '',
                'failingSince' => RowCast::nullableString($row['failing_since'] ?? null),
            ];
        }

        /** @var Result<list<array{targetId: int, name: string, error: string, failingSince: ?string}>> $result */
        $result = Result::successWithArray($failing, 'Failing notification targets read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * The open rows of each target that has any, keyed by target id. A claimed row counts,
     * because it waits for its result as a pending row waits for its turn.
     *
     * @return Result<array<int, int>>
     */
    private function pendingByTarget(): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT target_id, COUNT(*) AS waiting FROM "runtime"."notification_deliveries"
              WHERE state IN (:pending, :claimed) GROUP BY target_id',
            [
                ':pending' => [NotificationDeliveryState::Pending->value, SQLITE3_TEXT],
                ':claimed' => [NotificationDeliveryState::Claimed->value, SQLITE3_TEXT],
            ],
            'pendingByTarget',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $pending = [];
        foreach ($rows->getValue() as $row) {
            $pending[RowCast::int($row['target_id'] ?? null)] = RowCast::int($row['waiting'] ?? null);
        }

        /** @var Result<array<int, int>> $result */
        $result = Result::successWithArray($pending, 'Pending notifications counted.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * A new delivery's `webhook-id`: `msg_` and 32 random hex digits, unique without the row id,
     * which starts again when runtime.db is lost.
     */
    public static function mintMessageId(): string
    {
        return 'msg_' . bin2hex(random_bytes(16));
    }

    /** @return Result<int> the rows written, 0 for a draft already stored */
    private function insert(NotificationDeliveryDraft $draft, string $now): Result
    {
        $refused = $draft->refusal !== null;

        return $this->runner->execute(
            'INSERT OR IGNORE INTO "runtime"."notification_deliveries"
                (event_id, event_kind, target_id, body_json, state, attempts, next_attempt_at, last_error, created_at, finished_at, message_id)
             VALUES (:event_id, :event_kind, :target_id, :body_json, :state, 0, :next_attempt_at, :last_error, :created_at, :finished_at, :message_id)',
            [
                ':message_id'      => [self::mintMessageId(), SQLITE3_TEXT],
                ':event_id'        => [$draft->eventId, SQLITE3_TEXT],
                ':event_kind'      => [$draft->type->value, SQLITE3_TEXT],
                ':target_id'       => [$draft->targetId, SQLITE3_INTEGER],
                ':body_json'       => [$draft->body, SQLITE3_TEXT],
                ':state'           => [($refused ? NotificationDeliveryState::Failed : NotificationDeliveryState::Pending)->value, SQLITE3_TEXT],
                ':next_attempt_at' => $refused ? [null, SQLITE3_NULL] : [$now, SQLITE3_TEXT],
                ':last_error'      => $refused ? [$draft->refusal, SQLITE3_TEXT] : [null, SQLITE3_NULL],
                ':created_at'      => [$now, SQLITE3_TEXT],
                ':finished_at'     => $refused ? [$now, SQLITE3_TEXT] : [null, SQLITE3_NULL],
            ],
            'insert',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The longest a delivery waits before its next try, or a claim holds it: the last retry delay,
     * a capped `Retry-After`, or the longest script and its margin. A wait farther ahead was set while
     * the clock ran ahead, and {@see DueTime} takes it as due.
     */
    private static function longestWaitSeconds(): int
    {
        return max(
            max(SettingsRegistry::NOTIFICATIONS_RETRY_DELAYS_SECONDS),
            SettingsRegistry::NOTIFICATIONS_RETRY_AFTER_CAP_SECONDS,
            SettingsRegistry::NOTIFICATIONS_SCRIPT_TIMEOUT_MAX_SECONDS + SettingsRegistry::NOTIFICATIONS_CLAIM_MARGIN_SECONDS,
        );
    }
}
