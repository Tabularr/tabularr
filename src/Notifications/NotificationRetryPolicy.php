<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Config\SettingsRegistry;
use App\Core\Utils\DbClock;

/**
 * Reads one HTTP answer or one program run as delivered, retried later, or failed for good.
 *
 * A 2xx is delivered. A 4xx other than 408, 425 and 429 fails at once, because sending the
 * same request again does not change the answer. Anything else, a transport failure
 * included, retries after the next wait in
 * {@see SettingsRegistry::NOTIFICATIONS_RETRY_DELAYS_SECONDS}, or after a 429's or 503's
 * `Retry-After` capped at {@see SettingsRegistry::NOTIFICATIONS_RETRY_AFTER_CAP_SECONDS},
 * and fails once every wait is spent. A program's run is delivered on exit code 0 and
 * retries under the same waits otherwise.
 *
 * @phpstan-import-type HttpResponse from \App\Core\Http\HttpClient
 */
final class NotificationRetryPolicy
{
    /** The client errors a later attempt can still get past. */
    private const array RETRYABLE_CLIENT_ERRORS = [408, 425, 429];

    /** The answers whose `Retry-After` sets the wait. */
    private const array RETRY_AFTER_STATUSES = [429, 503];

    /** @param HttpResponse $response */
    public static function outcome(NotificationDelivery $delivery, array $response, int $durationMs, int $now): NotificationAttempt
    {
        $status = $response['status'];
        $answered = $response['error'] === null && $status > 0;
        if ($answered && $status >= 200 && $status < 300) {
            return NotificationAttempt::delivered($status, $durationMs, DbClock::fromTimestamp($now));
        }

        $error = $answered
            ? 'The receiver answered HTTP ' . $status . '.'
            : 'The receiver did not answer: ' . rtrim((string) ($response['error'] ?? 'no response'), '.') . '.';
        if ($answered && $status >= 400 && $status < 500 && !in_array($status, self::RETRYABLE_CLIENT_ERRORS, true)) {
            return NotificationAttempt::failed($status, $error, $durationMs, DbClock::fromTimestamp($now));
        }

        $wait = null;
        if ($answered && in_array($status, self::RETRY_AFTER_STATUSES, true)) {
            $retryAfter = self::retryAfterSeconds($response['headers']['retry-after'] ?? '', $now);
            if ($retryAfter !== null) {
                $wait = min($retryAfter, SettingsRegistry::NOTIFICATIONS_RETRY_AFTER_CAP_SECONDS);
            }
        }

        return self::afterFailure($delivery, $answered ? $status : null, $error, $durationMs, $now, $wait);
    }

    /**
     * Reads one run of a program as delivered on exit code 0, and as a failed attempt that
     * retries under the same waits otherwise. The exit code is stored as the status.
     */
    public static function processOutcome(NotificationDelivery $delivery, NotificationProcessRun $run, int $now): NotificationAttempt
    {
        if ($run->delivered()) {
            return NotificationAttempt::delivered(0, $run->durationMs, DbClock::fromTimestamp($now));
        }

        return self::afterFailure($delivery, $run->exitCode, $run->error, $run->durationMs, $now);
    }

    /**
     * Whether a delivery is past {@see SettingsRegistry::NOTIFICATIONS_EXPIRY_SECONDS} at
     * `$now`, so its next attempt fails it as expired rather than sending it.
     */
    public static function isExpired(NotificationDelivery $delivery, int $now): bool
    {
        $created = DbClock::parse($delivery->createdAt);

        return $created !== null && $now - $created > SettingsRegistry::NOTIFICATIONS_EXPIRY_SECONDS;
    }

    /**
     * A `Retry-After` value as seconds from `$now`, from a count of seconds or an HTTP date.
     * A fraction, which a rate limiter such as Discord's may send, rounds up, because
     * `strtotime()` reads `1.5` as a time of day and the wait would be lost. A count runs from
     * the moment of the answer, and `$now` is the whole second before it, so a count gains one
     * second and the retry never lands inside the wait. A date is absolute and needs none.
     */
    private static function retryAfterSeconds(string $value, int $now): ?int
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (preg_match('/^\d+(\.\d+)?$/', $value) === 1) {
            return (int) ceil((float) $value) + 1;
        }
        $at = strtotime($value);

        return $at === false ? null : max(0, $at - $now);
    }

    /**
     * A failed attempt that retries after the next wait, or after `$wait` when the receiver
     * set one, and fails once every wait is spent.
     */
    private static function afterFailure(NotificationDelivery $delivery, ?int $status, string $error, int $durationMs, int $now, ?int $wait = null): NotificationAttempt
    {
        $attempt = $delivery->attempts + 1;
        $delays = SettingsRegistry::NOTIFICATIONS_RETRY_DELAYS_SECONDS;
        if ($attempt > count($delays)) {
            return NotificationAttempt::failed($status, $error . ' It failed ' . $attempt . ' times.', $durationMs, DbClock::fromTimestamp($now));
        }

        return NotificationAttempt::retry(DbClock::fromTimestamp($now + ($wait ?? $delays[$attempt - 1])), $status, $error, $durationMs);
    }
}
