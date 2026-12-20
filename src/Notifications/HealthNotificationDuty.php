<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Config\Config;
use App\Config\Loading\ConfigSettingsHydrator;
use App\Config\SettingsRegistry;
use App\Core\Background\BackgroundDuty;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthIssueParts;
use App\Core\Health\SystemHealthService;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;

/**
 * Raises `health.alert` in the background runner for each visible issue whose key or
 * fingerprint `runtime.notification_seen_health_issues` lacks, once a minute.
 *
 * The seen set becomes the issues present now, so one that clears and returns is raised
 * again, and a dismissed issue raises nothing until a new occurrence brings it back.
 *
 * An issue with {@see \App\Core\Health\HealthIssueParts}, such as the one of every unavailable
 * connection, is announced by its parts: an alert names the parts whose occurrence no alert has
 * named, and no other, and nothing is raised when a part goes away.
 */
final class HealthNotificationDuty implements BackgroundDuty
{
    /** The monotonic time of the last comparison, and null before the first. */
    private ?float $lastTickAt = null;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly SystemHealthService $health,
        private readonly NotificationSeenHealthIssueRepository $seen,
        private readonly NotificationOutbox $outbox,
        private readonly ConfigSettingsHydrator $hydrator,
        private readonly Config $config,
        private readonly ResultHandler $resultHandler,
    ) {}

    public function name(): string
    {
        return 'health-notifications';
    }

    public function secondsUntilNextTick(): int
    {
        if ($this->lastTickAt === null) {
            return 0;
        }

        return (int) ceil(max(0, SettingsRegistry::NOTIFICATIONS_HEALTH_INTERVAL_SECONDS - ($this->monotonicClock->now() - $this->lastTickAt)));
    }

    /** @return Result<null> */
    public function tick(): Result
    {
        if ($this->secondsUntilNextTick() > 0) {
            return Result::success();
        }
        $this->lastTickAt = $this->monotonicClock->now();
        if (!$this->outbox->wants(NotificationEventType::HealthAlert)) {
            return Result::success();
        }

        // The runner is one long process, and the checks read settings a page may have saved
        // since it started, such as whether a password is set.
        $this->hydrator->hydrate($this->config)->log($this->resultHandler, __METHOD__);

        $seen = $this->seen->seen()->log($this->resultHandler, __METHOD__);
        if ($seen->isFailure()) {
            return Result::success();
        }
        $previously = $seen->getValue();

        $present = [];
        foreach ($this->health->issues() as $issue) {
            $before = $previously[$issue->key] ?? null;
            if ($issue->newestNumber && $before !== null && (int) $issue->fingerprint <= (int) $before) {
                $present[$issue->key] = $before;
                continue;
            }
            $present[$issue->key] = $issue->fingerprint;
            if ($issue->parts !== null) {
                $present += $this->announceParts($issue, $issue->parts, $previously);
            } elseif ($before !== $issue->fingerprint) {
                $this->outbox->raise(NotificationEvent::healthAlert($issue));
            }
        }
        $present += self::partsNotChecked($present, $previously);
        ksort($present);
        ksort($previously);
        if ($present !== $previously) {
            $this->seen->replace($present)->log($this->resultHandler, __METHOD__);
        }

        return Result::success();
    }

    /**
     * Raises one alert that names the parts no alert has named in their present occurrence.
     *
     * @param array<string, string> $previously
     * @return array<string, string> The rows of the parts.
     */
    private function announceParts(HealthIssue $issue, HealthIssueParts $parts, array $previously): array
    {
        $prefix = NotificationSeenHealthIssueRepository::partPrefix($issue->key);
        // A version before this one kept the issue alone, and not which parts its alert named. It
        // saw the parts that began by then, so only one that began later is new.
        $announcedUntil = '';
        if (isset($previously[$issue->key]) && array_filter(array_keys($previously), static fn(string $key): bool => str_starts_with($key, $prefix)) === []) {
            $read = $this->seen->seenAt($issue->key)->log($this->resultHandler, __METHOD__);
            $announcedUntil = $read->isSuccess() ? $read->getValue() : '';
        }
        $rows = [];
        $new = [];
        foreach ($parts->occurrences as $part => $occurrence) {
            $part = (string) $part;
            $key = NotificationSeenHealthIssueRepository::partKey($issue->key, $part);
            $rows[$key] = $occurrence;
            if (($previously[$key] ?? null) !== $occurrence && ($announcedUntil === '' || strcmp($occurrence, $announcedUntil) > 0)) {
                $new[] = $part;
            }
        }
        if ($new !== []) {
            $this->outbox->raise(NotificationEvent::healthAlert($parts->issueNaming($new)));
        }

        return $rows;
    }

    /**
     * The rows of the parts of an issue whose check could not read this time, kept as they are, so
     * the parts are not announced again once it can.
     *
     * @param array<string, string> $present
     * @param array<string, string> $previously
     * @return array<string, string>
     */
    private static function partsNotChecked(array $present, array $previously): array
    {
        $kept = [];
        foreach (array_keys($present) as $key) {
            if (!str_ends_with($key, HealthIssue::NOT_CHECKED)) {
                continue;
            }
            $issueKey = substr($key, 0, -strlen(HealthIssue::NOT_CHECKED));
            $prefix = NotificationSeenHealthIssueRepository::partPrefix($issueKey);
            $parts = array_filter($previously, static fn(string $previous): bool => str_starts_with($previous, $prefix), ARRAY_FILTER_USE_KEY);
            if ($parts !== []) {
                $kept += [$issueKey => $previously[$issueKey] ?? '', ...$parts];
            }
        }

        return $kept;
    }

    public function shutdown(): void
    {
        // Nothing is held between passes.
    }
}
