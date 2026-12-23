<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Auth\ApiCallSubject;
use App\Auth\AuthAttemptKind;
use App\Auth\LoginAttemptRepository;
use App\Config\SettingsRegistry;
use App\Core\Database\DatabaseCompaction;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\AddressRedactor;
use App\Core\Net\IpRange;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;

/**
 * Throttles repeated failed authentication from one address, at both doors.
 *
 * The browser sign-in is one bucket and the external API's bearer check is the other. They
 * share this class and the `login_attempts` table and are counted apart by
 * {@see AuthAttemptKind}, so failures at one door never throttle the other, and a
 * successful sign-in clears its own history and not the API's.
 *
 * Both doors count an IPv6 address by its /64, because one host holds the whole prefix. At the
 * sign-in, a browser {@see KnownBrowser} recognizes is counted in a bucket of its own, and
 * every other browser also shares a ceiling across all addresses, so many addresses gain
 * nothing past it and the user's own browser is never locked out by anyone else's guesses.
 *
 * The sign-in is keyed on IP rather than on the credential, because keying it on the username
 * would let anyone lock the user out of their own app with failures on purpose, and would give
 * a spray across many usernames one full allowance each. A refused API token is counted twice,
 * by the {@see ApiTokenFingerprint} of the token, which ten refusals lock at every address, and
 * by its address, which locks only at the higher count of
 * {@see SettingsRegistry::API_TOKEN_ADDRESS_FAILURE_THRESHOLD}. A stale token in an old script
 * then stops only itself, and the good callers at its address go on, while guessing from one
 * address stays slow. The thresholds are developer-curated constants on
 * {@see SettingsRegistry}, so they are safety rails rather than preferences.
 *
 * The counter is a table rather than a static. FrankenPHP runs several worker processes,
 * so an in-memory tally would be per-worker, which multiplies the limit, and it would
 * reset on every deploy.
 */
class LoginRateLimiter
{
    /** What a known browser's bucket starts with, so the ceiling can leave it out. */
    public const string BROWSER_PREFIX = 'browser:';

    /** The first 96 bits of an IPv6 address that holds an IPv4 one: NAT64's `64:ff9b::/96` and the mapped `::ffff:0:0/96`. */
    private const array IPV4_INSIDE_IPV6 = [
        "\x00\x64\xFF\x9B\x00\x00\x00\x00\x00\x00\x00\x00",
        "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xFF\xFF",
    ];

    public function __construct(
        private readonly LoginAttemptRepository $loginAttemptRepository,
        private readonly ResultHandler          $resultHandler,
        private readonly LoggerInterface        $logger,
        private readonly DatabaseCompaction     $compaction = new DatabaseCompaction(),
    ) {}

    /**
     * Whether this address, or the known browser `$browserId` names, may attempt a login now.
     *
     * It is called before the account lookup, so the limiter cannot itself probe which
     * usernames exist. An unknown browser is also held to the ceiling across every address.
     *
     * @return Result<null> A failure means throttled, its message is user-facing, and its
     *                      {@see LoginThrottleReason} says which rail refused it.
     */
    public function check(string $ip, ?string $browserId = null): Result
    {
        $bucket = $this->checkBucket(
            self::bucket($ip, $browserId),
            AuthAttemptKind::Login,
            SettingsRegistry::LOGIN_FAILURE_THRESHOLD,
            SettingsRegistry::LOGIN_FAILURE_WINDOW_MINUTES,
            sprintf('Too many failed sign-ins. Try again in %d minutes.', SettingsRegistry::LOGIN_FAILURE_WINDOW_MINUTES),
        );
        if ($bucket->isFailure() || $browserId !== null) {
            return $bucket;
        }

        return $this->checkCeiling();
    }

    /**
     * The bucket a sign-in is counted in: the known browser, an IPv6 address's /64, or the
     * address itself. An IPv4 address a NAT64 or a mapped spelling writes inside an IPv6 one is
     * itself, because every IPv4 address shares the /64 around it.
     */
    public static function bucket(string $ip, ?string $browserId = null): string
    {
        if ($browserId !== null && $browserId !== '') {
            return self::BROWSER_PREFIX . $browserId;
        }
        $address = IpRange::normalize($ip);
        if ($address === null || !str_contains($address, ':')) {
            return $address ?? $ip;
        }
        $packed = inet_pton($address);
        if ($packed === false || strlen($packed) !== 16) {
            return $address;
        }
        if (in_array(substr($packed, 0, 12), self::IPV4_INSIDE_IPV6, true)) {
            $ipv4 = inet_ntop(substr($packed, 12));

            return $ipv4 === false ? $address : $ipv4;
        }
        $prefix = inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8));

        return ($prefix === false ? $address : $prefix) . '/64';
    }

    /**
     * Whether failed sign-ins by unknown browsers across every address are under the ceiling.
     *
     * @return Result<null>
     */
    private function checkCeiling(): Result
    {
        $countResult = $this->loginAttemptRepository
            ->countRecentFailuresOutside(self::BROWSER_PREFIX, SettingsRegistry::LOGIN_FAILURE_WINDOW_MINUTES, AuthAttemptKind::Login)
            ->log($this->resultHandler, __METHOD__);
        if ($countResult->isFailure() || $countResult->getValue() < SettingsRegistry::LOGIN_GLOBAL_FAILURE_THRESHOLD) {
            return Result::success('Under the ceiling.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $this->logger->warning(sprintf(
            'Sign-in paused for browsers that never signed in here, after %d failed sign-ins in %d minutes.',
            $countResult->getValue(),
            SettingsRegistry::LOGIN_FAILURE_WINDOW_MINUTES,
        ), LogCategory::forClass(self::class));

        return Result::invalidArgumentFailure(
            sprintf(
                'Too many failed sign-ins from many places. Try again in %d minutes, or sign in from a browser that signed in here before.',
                SettingsRegistry::LOGIN_FAILURE_WINDOW_MINUTES,
            ),
            LogLevel::Debug,
            LoginThrottleReason::Ceiling,
        );
    }

    /**
     * Whether the token whose bucket is `$tokenBucket` may be presented from this address, an
     * IPv6 address by its /64, right now.
     *
     * The token is refused once {@see SettingsRegistry::API_TOKEN_FAILURE_THRESHOLD} calls
     * with it were refused, from any address, and the address once
     * {@see SettingsRegistry::API_TOKEN_ADDRESS_FAILURE_THRESHOLD} calls from it were refused,
     * whatever their tokens. A token that verified inside the window is held by its own count
     * only and not by the address's, so a working script goes on while a guesser beside it, such
     * as another caller behind the same reverse proxy, locks the address, and a guess, which has
     * never verified, still meets the address lock. Without a token bucket, which a key that
     * cannot be had leaves, the address is held to the lower count. It is called before the token
     * is looked up, for the same reason the sign-in check runs before the account lookup: a
     * limiter that ran after the lookup would tell by its timing which tokens exist, and whether
     * a token verified lately is known only for the bucket of a token the caller holds.
     *
     * @param string $tokenBucket {@see ApiTokenFingerprint::bucketOf()} of the presented token.
     * @return Result<null> A failure means throttled, and its message is user-facing.
     */
    public function checkApiToken(string $ip, string $tokenBucket = ''): Result
    {
        if ($tokenBucket !== '') {
            $token = $this->checkTokenBucket($tokenBucket, $ip);
            if ($token->isFailure()) {
                return $token;
            }
            if ($this->verifiedWithin($tokenBucket, SettingsRegistry::API_TOKEN_FAILURE_WINDOW_MINUTES)) {
                return Result::success('The token verified inside the window, so the address lock does not hold it.', LogLevel::Debug)
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return $this->checkBucket(
            self::bucket($ip),
            AuthAttemptKind::ApiToken,
            $tokenBucket === '' ? SettingsRegistry::API_TOKEN_FAILURE_THRESHOLD : SettingsRegistry::API_TOKEN_ADDRESS_FAILURE_THRESHOLD,
            SettingsRegistry::API_TOKEN_FAILURE_WINDOW_MINUTES,
            'Too many failed API token attempts. Try again later.',
        );
    }

    /**
     * Whether one token's refusals, from every address, are under the token's count.
     *
     * The lock warning names the address of the call it refuses, but without the phrase a
     * blocklist reads, because the lock holds the token and not the address.
     *
     * @return Result<null>
     */
    private function checkTokenBucket(string $tokenBucket, string $ip): Result
    {
        $windowMinutes = SettingsRegistry::API_TOKEN_FAILURE_WINDOW_MINUTES;
        $countResult = $this->loginAttemptRepository
            ->countRecentFailures($tokenBucket, $windowMinutes, AuthAttemptKind::ApiToken)
            ->log($this->resultHandler, __METHOD__);
        if ($countResult->isFailure() || $countResult->getValue() < SettingsRegistry::API_TOKEN_FAILURE_THRESHOLD) {
            // A counting failure must not become a lockout, because the token check behind it still works.
            return Result::success('Under the token threshold.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $line = sprintf(
            'Tabularr refuses one API token for up to %d minutes, because %d calls with it were refused in %d minutes. '
            . 'The last call came from %s, and calls with any other token are still answered.',
            intdiv(SettingsRegistry::API_TOKEN_LOCKOUT_SECONDS, 60),
            $countResult->getValue(),
            $windowMinutes,
            $ip !== '' ? $ip : 'an unknown address',
        );
        $asked = $this->whatTheRefusedCallsAskedFor($tokenBucket, $windowMinutes);
        $this->logger->warning($asked === '' ? $line : $line . ' ' . $asked, LogCategory::forClass(self::class));

        return Result::invalidArgumentFailure('Too many failed attempts with this API token. Try again later.', LogLevel::Debug, LoginThrottleReason::Bucket);
    }

    /**
     * Count one bucket's recent failures and answer whether the address is over its rail.
     *
     * @return Result<null>
     */
    private function checkBucket(
        string $ip,
        AuthAttemptKind $kind,
        int $threshold,
        int $windowMinutes,
        string $userFacingMessage,
    ): Result {
        if ($ip === '') {
            return Result::success('No client address to throttle.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $countResult = $this->loginAttemptRepository
            ->countRecentFailures($ip, $windowMinutes, $kind)
            ->log($this->resultHandler, __METHOD__);
        if ($countResult->isFailure()) {
            // A counting failure must not become a lockout. The limiter is a backstop,
            // and the credential check behind it is still doing its job.
            return Result::success('Failure count unavailable; allowing.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        if ($countResult->getValue() < $threshold) {
            return Result::success('Under threshold.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // The phrase keeps the address whole in the log, so a blocklist can read it.
        $line = sprintf(
            AddressRedactor::SIGN_IN_LOCKED_FOR . '%s after %d failed %s attempts in %d minutes.',
            $ip,
            $countResult->getValue(),
            $kind->describe(),
            $windowMinutes,
        );
        $asked = $kind === AuthAttemptKind::ApiToken ? $this->whatTheRefusedCallsAskedFor($ip, $windowMinutes) : '';
        $this->logger->warning($asked === '' ? $line : $line . ' ' . $asked, LogCategory::forClass(self::class));

        return Result::invalidArgumentFailure($userFacingMessage, LogLevel::Debug, LoginThrottleReason::Bucket);
    }

    /**
     * What the refused API calls of one address or one token asked for, and what a person does
     * about them, as sentences for the lock warning, or an empty string when nothing was recorded.
     *
     * It names the kind of address each call asked for and never the address or the token,
     * and it gives the advice of the kind that most calls asked for.
     */
    private function whatTheRefusedCallsAskedFor(string $bucket, int $windowMinutes): string
    {
        $counts = $this->loginAttemptRepository
            ->countRecentFailuresBySubject($bucket, $windowMinutes, AuthAttemptKind::ApiToken)
            ->log($this->resultHandler, __METHOD__);
        if ($counts->isFailure()) {
            return '';
        }
        $subjects = [];
        foreach ($counts->getValue() as $value => $count) {
            $subject = ApiCallSubject::tryFrom((string) $value);
            if ($subject !== null) {
                $subjects[] = [$subject, $count];
            }
        }
        if ($subjects === []) {
            return '';
        }
        $advice = $subjects[0][0]->advice();
        if (count($subjects) === 1) {
            return 'The refused calls asked for ' . $subjects[0][0]->phrase() . '. ' . $advice;
        }
        $parts = array_map(
            static fn(array $pair): string => CountFormatter::format($pair[1]) . ' asked for ' . $pair[0]->phrase(),
            $subjects,
        );
        $last = array_pop($parts);

        return 'Of the refused calls, ' . implode(', ', $parts) . (count($parts) > 1 ? ',' : '') . ' and ' . $last . '. ' . $advice;
    }

    /** Seconds a throttled caller should wait, for the `Retry-After` header. */
    public function retryAfterSeconds(): int
    {
        return SettingsRegistry::LOGIN_LOCKOUT_SECONDS;
    }

    /** Seconds a throttled API caller should wait, for the `Retry-After` header. */
    public function apiTokenRetryAfterSeconds(): int
    {
        return SettingsRegistry::API_TOKEN_LOCKOUT_SECONDS;
    }

    /** Record a failed sign-in in the bucket {@see check()} counted it in. */
    public function recordFailure(string $ip, string $username, ?string $browserId = null): void
    {
        $this->loginAttemptRepository
            ->record(self::bucket($ip, $browserId), $username, false, AuthAttemptKind::Login)
            ->log($this->resultHandler, __METHOD__);
    }

    /**
     * Record a rejected bearer token in its address's bucket and in the token's own, with the
     * kind of address the call asked for.
     *
     * The username column holds that kind and nothing of the call itself, and the token's bucket
     * is its keyed {@see ApiTokenFingerprint}, because the token is the whole credential and the
     * presented value is never written anywhere: a rejected token is still a secret somewhere,
     * and a log or a table holding it would be the leak this guards. The lock warning reads the
     * kinds back to say what the calls asked for.
     */
    public function recordApiTokenFailure(string $ip, ApiCallSubject $subject, string $tokenBucket = ''): void
    {
        $this->loginAttemptRepository
            ->record(self::bucket($ip), $subject->value, false, AuthAttemptKind::ApiToken)
            ->log($this->resultHandler, __METHOD__);
        if ($tokenBucket !== '') {
            $this->loginAttemptRepository
                ->record($tokenBucket, $subject->value, false, AuthAttemptKind::ApiToken)
                ->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Record the success and clear this address's failure history, so a user who
     * mistyped their password four times is not still throttled afterwards.
     */
    public function recordSuccess(string $ip, string $username, ?string $browserId = null): void
    {
        $bucket = self::bucket($ip, $browserId);
        $this->loginAttemptRepository
            ->record($bucket, $username, true, AuthAttemptKind::Login)
            ->log($this->resultHandler, __METHOD__);
        $this->loginAttemptRepository
            ->clearFor($bucket, AuthAttemptKind::Login)
            ->log($this->resultHandler, __METHOD__);
    }

    /**
     * Clear the refusals a token's own fingerprint earned after that token verifies, and mark that
     * it verified, which lets it past the address lock for the window.
     *
     * The address's count is left to age out of the window, because a working script and a
     * guesser can share an address, and clearing it on every good call would keep the guesser
     * under the address lock for as long as the script runs. The mark is a success row under the
     * token's fingerprint, written at most once a minute for each token in place of the one before
     * it, so a token keeps one row however often and however long it calls. The row names no
     * address and no part of the token, and a valid token's audit trail stays
     * `api_tokens.last_used_at`, which names which token it was.
     *
     * While Optimize Databases compacts the database, nothing is recorded, because a read of the
     * API would otherwise wait for the database and hold a web worker. The next good call after it
     * records the same.
     */
    public function recordApiTokenSuccess(string $tokenBucket): void
    {
        if ($tokenBucket === '' || $this->compaction->isUnderWay()) {
            return;
        }
        $this->loginAttemptRepository
            ->clearFor($tokenBucket, AuthAttemptKind::ApiToken)
            ->log($this->resultHandler, __METHOD__);
        if (!$this->verifiedWithin($tokenBucket, 1)) {
            // The newest mark is the only one the lock reads, so the older ones go first.
            $this->loginAttemptRepository
                ->clearSuccessesFor($tokenBucket, AuthAttemptKind::ApiToken)
                ->log($this->resultHandler, __METHOD__);
            $this->loginAttemptRepository
                ->record($tokenBucket, '', true, AuthAttemptKind::ApiToken)
                ->log($this->resultHandler, __METHOD__);
        }
    }

    /** Whether the token whose fingerprint is `$tokenBucket` verified in the last `$minutes` minutes; a read that failed says no. */
    private function verifiedWithin(string $tokenBucket, int $minutes): bool
    {
        $found = $this->loginAttemptRepository
            ->hasRecentSuccess($tokenBucket, $minutes, AuthAttemptKind::ApiToken)
            ->log($this->resultHandler, __METHOD__);

        return $found->isSuccess() && $found->getValue() === true;
    }
}
