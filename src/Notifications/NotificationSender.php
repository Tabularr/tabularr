<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Config\SettingsRegistry;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\Events\NotificationDeliveredEvent;
use App\Realtime\Mercure\MercurePublisher;

/**
 * Sends every due delivery, in rounds, until nothing falls due soon or its lifetime ends.
 *
 * A round takes the oldest open event of each target, so each receiver sees its events in
 * order, and any open test, which waits behind nothing. It sends one delivery per target at a
 * time, and claims each before it sends it. A delivery that succeeds makes its target's waiting
 * deliveries due at once. Webhook rounds send up to
 * {@see SettingsRegistry::NOTIFICATIONS_WEBHOOK_CONCURRENCY} targets at once, one delivery
 * each, and a round then runs at most one {@see ProcessNotificationTargetSender}'s program,
 * so webhook rounds run between scripts. Every result is written under the claim's token, so
 * a sender whose claim lapsed never overwrites another's. Logs name the target and never its
 * address. Each written result is published as {@see NotificationDeliveredEvent}, which the
 * Notifications page shows.
 *
 * It holds no lock. `bin/notification-worker.php` takes {@see NotificationSenderLock} first,
 * and two senders that run anyway still send each delivery once.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
class NotificationSender
{
    /** How many heads one round reads, enough for every target to have one. */
    private const int HEADS_PER_ROUND = 200;

    /** @var \Closure(): int */
    private readonly \Closure $wallClock;

    private readonly string $token;

    /** @param (\Closure(): int)|null $wallClock the Unix time, which a test sets */
    public function __construct(
        private readonly NotificationDeliveryRepository $deliveries,
        private readonly NotificationTargetRepository $targets,
        private readonly NotificationTargetTypes $types,
        private readonly HttpClient $http,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly MercurePublisher $publisher,
        ?\Closure $wallClock = null,
    ) {
        $this->wallClock = $wallClock ?? static fn(): int => time();
        $this->token = bin2hex(random_bytes(16));
    }

    /**
     * Sends until no delivery falls due within `$idleSeconds` or `$lifetimeSeconds` pass,
     * then prunes the log. It returns how many attempts it made.
     *
     * @return Result<int>
     */
    public function run(
        int $lifetimeSeconds = SettingsRegistry::NOTIFICATIONS_SENDER_LIFETIME_SECONDS,
        int $idleSeconds = SettingsRegistry::NOTIFICATIONS_SENDER_IDLE_SECONDS,
    ): Result {
        $started = $this->clock->now();
        $attempts = 0;
        while ($this->clock->now() - $started < $lifetimeSeconds) {
            $round = $this->round();
            if ($round->isFailure()) {
                return $round;
            }
            if ($round->getValue() > 0) {
                $attempts += $round->getValue();
                continue;
            }
            $wait = $this->secondsUntilDue();
            if ($wait === null || $wait > $idleSeconds) {
                break;
            }
            usleep(max(1, $wait) * 1_000_000);
        }
        $this->prune()->log($this->resultHandler, __METHOD__);

        return Result::successWithInt($attempts, 'Made ' . $attempts . ' notification attempts.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** Whether a delivery is due now, which the worker asks after it gives up its lock. */
    public function hasDueWork(): bool
    {
        $wait = $this->secondsUntilDue();

        return $wait !== null && $wait <= 0;
    }

    /**
     * Deletes the finished deliveries past {@see SettingsRegistry::NOTIFICATIONS_KEPT_SECONDS}
     * and each target's past its newest {@see SettingsRegistry::NOTIFICATIONS_KEPT_PER_TARGET}.
     *
     * @return Result<int>
     */
    public function prune(): Result
    {
        return $this->deliveries->prune(
            DbClock::fromTimestamp(($this->wallClock)() - SettingsRegistry::NOTIFICATIONS_KEPT_SECONDS),
            SettingsRegistry::NOTIFICATIONS_KEPT_PER_TARGET,
        );
    }

    /**
     * Claims and sends one round, and returns how many deliveries it finished or retried.
     *
     * @return Result<int>
     */
    private function round(): Result
    {
        $now = ($this->wallClock)();
        $heads = $this->deliveries->dueHeads(DbClock::fromTimestamp($now), self::HEADS_PER_ROUND)->log($this->resultHandler, __METHOD__);
        if ($heads->isFailure()) {
            return $heads;
        }
        if ($heads->getValue() === []) {
            return Result::successWithInt(0, 'No notification is due.', LogLevel::Debug);
        }
        $targets = $this->targets->all()->log($this->resultHandler, __METHOD__);
        if ($targets->isFailure()) {
            return $targets;
        }
        $byId = [];
        foreach ($targets->getValue() as $target) {
            $byId[$target->id] = $target;
        }

        // Every claim of the round is taken at `$now`, so one budget for the round's posters
        // ends inside each chat target's hold.
        $posterDeadline = $this->clock->now() + SettingsRegistry::NOTIFICATIONS_POSTER_BUDGET_SECONDS;
        $outOfTime = fn(): bool => $this->clock->now() >= $posterDeadline;
        $handled = 0;
        /** @var array<int, true> $busy the targets this round already sends to */
        $busy = [];
        /** @var array<int, array{delivery: NotificationDelivery, target: NotificationTarget, request: NotificationHttpRequest}> $batch */
        $batch = [];
        /** @var array{delivery: NotificationDelivery, target: NotificationTarget, sender: ProcessNotificationTargetSender}|null $process */
        $process = null;
        foreach ($heads->getValue() as $delivery) {
            if (count($batch) >= SettingsRegistry::NOTIFICATIONS_WEBHOOK_CONCURRENCY && $process !== null) {
                break;
            }
            if (isset($busy[$delivery->targetId])) {
                continue;
            }
            $target = $byId[$delivery->targetId] ?? null;
            $sender = $target === null ? null : $this->types->sender($target->kind);
            $runsProcess = $sender instanceof ProcessNotificationTargetSender;
            if ($runsProcess ? $process !== null : count($batch) >= SettingsRegistry::NOTIFICATIONS_WEBHOOK_CONCURRENCY) {
                continue;
            }
            $limit = $sender === null || $target === null ? SettingsRegistry::NOTIFICATIONS_WEBHOOK_TIMEOUT_SECONDS : $sender->timeLimitSeconds($target);
            if (!$this->claim($delivery, $limit, $now)) {
                continue;
            }
            $handled++;
            $busy[$delivery->targetId] = true;

            $refusal = match (true) {
                $target === null                  => 'Its target no longer exists.',
                !$target->isEnabled               => 'Its target was switched off before it was sent.',
                $sender === null                  => 'No target type named "' . $target->kind . '" is installed.',
                NotificationRetryPolicy::isExpired($delivery, $now) => 'It expired after waiting a day to be sent.',
                !$sender instanceof HttpNotificationTargetSender && !$runsProcess => 'The "' . $target->kind . '" target type cannot be sent yet.',
                default                           => null,
            };
            if ($refusal !== null || $target === null) {
                $this->failUnsent($delivery, $target, $refusal, $now);
                continue;
            }
            if ($sender instanceof ProcessNotificationTargetSender) {
                $process = ['delivery' => $delivery, 'target' => $target, 'sender' => $sender];
                continue;
            }
            if (!$sender instanceof HttpNotificationTargetSender) {
                $this->failUnsent($delivery, $target, 'It cannot be sent.', $now);
                continue;
            }
            $request = $sender->request($target, $delivery, $now, $outOfTime)->log($this->resultHandler, __METHOD__);
            if ($request->isFailure()) {
                $this->failUnsent($delivery, $target, $request->getMessage(), $now);
                continue;
            }
            $batch[$delivery->id] = ['delivery' => $delivery, 'target' => $target, 'request' => $request->getValue()];
        }

        if ($batch !== []) {
            $this->send($batch);
        }
        if ($process !== null) {
            $this->runProcess($process['delivery'], $process['target'], $process['sender']);
        }

        return Result::successWithInt($handled, 'Notification round sent.', LogLevel::Debug);
    }

    /** Claims a delivery for this sender for its target's time limit and the margin. */
    private function claim(NotificationDelivery $delivery, int $limitSeconds, int $now): bool
    {
        $hold = max(1, $limitSeconds) + SettingsRegistry::NOTIFICATIONS_CLAIM_MARGIN_SECONDS;
        $claimed = $this->deliveries->claim(
            $delivery->id,
            $this->token,
            (int) getmypid(),
            DbClock::fromTimestamp($now),
            DbClock::fromTimestamp($now - $hold),
            DbClock::fromTimestamp($now + $hold),
        )->log($this->resultHandler, __METHOD__);

        return $claimed->isSuccess() && $claimed->getValue();
    }

    /**
     * Sends one round's requests at once and writes each answer. A receiver that refused a
     * poster gets the same message without it in a second request, whose answer is the one
     * written, so the attempt counts once.
     *
     * @param array<int, array{delivery: NotificationDelivery, target: NotificationTarget, request: NotificationHttpRequest}> $batch
     */
    private function send(array $batch): void
    {
        $requests = [];
        foreach ($batch as $id => $item) {
            $requests[$id] = ['url' => $item['request']->url, 'headers' => $item['request']->headers, 'body' => $item['request']->body];
        }
        $started = $this->clock->now();
        $responses = $this->http->postEach($requests, [
            'connect_timeout' => SettingsRegistry::NOTIFICATIONS_WEBHOOK_CONNECT_TIMEOUT_SECONDS,
            'timeout'         => SettingsRegistry::NOTIFICATIONS_WEBHOOK_TIMEOUT_SECONDS,
            'max_bytes'       => SettingsRegistry::NOTIFICATION_RESPONSE_MAX_BYTES,
            'log_failure'     => false,
        ]);
        $roundMs = (int) round(($this->clock->now() - $started) * 1000);
        $durations = [];
        foreach ($responses as $id => $response) {
            $durations[$id] = $response['duration_ms'] ?? $roundMs;
        }

        $plain = [];
        foreach ($batch as $id => $item) {
            $request = $item['request'];
            if ($request->withoutPoster !== null && in_array($responses[$id]['status'], $request->refusalStatuses, true)) {
                $plain[$id] = ['url' => $request->withoutPoster->url, 'headers' => $request->withoutPoster->headers, 'body' => $request->withoutPoster->body];
            }
        }
        if ($plain !== []) {
            $started = $this->clock->now();
            $retried = $this->http->postEach($plain, [
                'connect_timeout' => SettingsRegistry::NOTIFICATIONS_WEBHOOK_CONNECT_TIMEOUT_SECONDS,
                'timeout'         => SettingsRegistry::NOTIFICATIONS_WEBHOOK_TIMEOUT_SECONDS,
                'max_bytes'       => SettingsRegistry::NOTIFICATION_RESPONSE_MAX_BYTES,
                'log_failure'     => false,
            ]);
            $retryMs = (int) round(($this->clock->now() - $started) * 1000);
            foreach ($retried as $id => $response) {
                $item = $batch[$id];
                // Only a retry the receiver took says the message went. Otherwise the recorded
                // attempt carries the outcome.
                $sent = $response['status'] >= 200 && $response['status'] < 300;
                $this->logger->notice(
                    'The ' . $item['delivery']->eventKind . ' notification to ' . LogText::name($item['target']->name) . ' was ' . ($sent ? 'sent' : 'sent again') . ' without its poster, because the receiver answered HTTP ' . $responses[$id]['status'] . ' to the poster.',
                    LogCategory::forClass(self::class),
                );
                $responses[$id] = $response;
                $durations[$id] += $response['duration_ms'] ?? $retryMs;
            }
        }

        $now = ($this->wallClock)();
        foreach ($batch as $id => $item) {
            $attempt = NotificationRetryPolicy::outcome($item['delivery'], $responses[$id], $durations[$id], $now);
            $this->record($item['delivery'], $item['target'], $attempt, $now);
        }
    }

    /**
     * Runs one claimed delivery's program and writes its result. A run that never started
     * fails the delivery unsent.
     */
    private function runProcess(NotificationDelivery $delivery, NotificationTarget $target, ProcessNotificationTargetSender $sender): void
    {
        $run = $sender->run($target, $delivery)->log($this->resultHandler, __METHOD__);
        $now = ($this->wallClock)();
        if ($run->isFailure()) {
            $this->failUnsent($delivery, $target, $run->getMessage(), $now);
            return;
        }
        $this->record($delivery, $target, NotificationRetryPolicy::processOutcome($delivery, $run->getValue(), $now), $now);
    }

    /** Fails a claimed delivery that was never sent, without counting an attempt. */
    private function failUnsent(NotificationDelivery $delivery, ?NotificationTarget $target, string $reason, int $now): void
    {
        $this->record($delivery, $target, NotificationAttempt::failed(null, $reason, null, DbClock::fromTimestamp($now), false), $now);
    }

    /**
     * Writes an attempt under the claim and what follows from it: a success releases the
     * target's waiting deliveries, and a delivery that fails for good hands the target's
     * failing time to the next one in line.
     */
    private function record(NotificationDelivery $delivery, ?NotificationTarget $target, NotificationAttempt $attempt, int $now): void
    {
        $at = DbClock::fromTimestamp($now);
        $receiverFailed = $attempt->counted && $attempt->state !== NotificationDeliveryState::Delivered;
        $written = $this->deliveries->finish($delivery->id, $this->token, $attempt, $receiverFailed ? $at : null)->log($this->resultHandler, __METHOD__);
        if ($written->isFailure() || !$written->getValue()) {
            return;
        }
        if ($attempt->state === NotificationDeliveryState::Delivered) {
            $this->deliveries->releaseWaiting($delivery->targetId, $at)->log($this->resultHandler, __METHOD__);
        } elseif ($attempt->state === NotificationDeliveryState::Failed) {
            $since = $delivery->failingSince ?? ($receiverFailed ? $at : null);
            if ($since !== null) {
                $this->deliveries->carryFailingSince($delivery->targetId, $since)->log($this->resultHandler, __METHOD__);
            }
        }
        $this->publisher->publishNotificationDelivered(new NotificationDeliveredEvent(
            $delivery->targetId,
            $delivery->id,
            $delivery->eventId,
            $delivery->eventKind,
            $attempt->state->value,
            $attempt->status,
            $attempt->error,
            $attempt->durationMs,
        ))->log($this->resultHandler, __METHOD__);

        $name = $target->name ?? 'target ' . $delivery->targetId;
        $what = 'The ' . $delivery->eventKind . ' notification to ' . $name;
        if ($attempt->state === NotificationDeliveryState::Pending) {
            $this->logger->notice($what . ' failed and is tried again at ' . $attempt->nextAttemptAt . ' UTC. ' . $attempt->error, LogCategory::forClass(self::class));
        } elseif ($attempt->state === NotificationDeliveryState::Failed) {
            $this->logger->warning($what . ' was not delivered. ' . $attempt->error, LogCategory::forClass(self::class));
        }
    }

    /** Seconds until the earliest head falls due, 0 or less when one is due, or null when none is open. */
    private function secondsUntilDue(): ?int
    {
        $now = ($this->wallClock)();
        $next = $this->deliveries->nextHeadDueAt($now)->log($this->resultHandler, __METHOD__);
        if ($next->isFailure() || $next->getValue() === null) {
            return null;
        }

        return $next->getValue() - $now;
    }
}
